<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Application\Domains\Dns\Cleanup\LeftoverZones;
use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;

/**
 * Carries queued DNS changes to the DNS servers, in the provider worker only
 * (domain management threat model DM-1). Reclaims lost leases, then claims
 * due changes one at a time under a lease. Each run makes sure the zone
 * exists, reads the record set as it stands now and sends the whole set, so
 * running a change twice, or late, is harmless and the newest records always
 * win. Simulated domains go only to the simulator, real ones only to a real
 * DNS provider; with none built for that kind, a person decides.
 */
final readonly class DnsChangeWorker
{
    public const int LEASE_SECONDS = 600;
    public const int MAX_ATTEMPTS = 5;
    /** The wait after each failed attempt, as for name server changes. */
    public const array WAITS = [1 => 120, 2 => 600, 3 => 3600, 4 => 21600];
    private const int BATCH = 5;

    /** @var array<string, DnsZones> "simulated" or "real" => provider */
    private array $providers;

    /** @param list<DnsZones> $providers */
    public function __construct(
        private DnsZoneStore $store,
        private Clock $clock,
        array $providers,
        private AuditTrail $audit,
        private ?ProvisioningStaffAlerts $alerts = null,
        private ?Logger $logger = null,
        /** PV-400: removes the zone an earlier holder of the name left behind. */
        private ?LeftoverZones $leftovers = null,
    ) {
        $byKind = [];
        foreach ($providers as $provider) {
            $byKind[self::kind($provider->simulated())] = $provider;
        }
        $this->providers = $byKind;
    }

    /** @return int changes run in this pass */
    public function runOnce(): int
    {
        foreach ($this->store->reclaimExpired($this->clock->now(), self::MAX_ATTEMPTS) as $reclaimed) {
            if ($reclaimed->needsStaff) {
                $this->needsStaff($reclaimed->id, $reclaimed->accountId, $reclaimed->orderId, 'worker_lost', $reclaimed->domainId);
            }
        }
        $ran = 0;
        while ($ran < self::BATCH) {
            $change = $this->store->claim($this->clock->now(), self::LEASE_SECONDS);
            if ($change === null) {
                break;
            }
            $this->run($change);
            $ran++;
        }

        return $ran;
    }

    private function run(ClaimedDnsChange $change): void
    {
        $provider = $this->providers[self::kind($change->simulated)] ?? null;
        try {
            $outcome = $provider === null ? JobOutcome::needsStaff('dns_provider_unsupported') : $this->send($provider, $change);
        } catch (\Throwable $e) {
            $outcome = JobOutcome::retry('handler_error');
            $this->logger?->error('domain_dns.change_error', ['change' => $change->id, 'error' => $e::class, 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
        }
        $now = $this->clock->now();
        $wait = self::WAITS[$change->attempt] ?? null;
        [$state, $next] = match ($outcome->result) {
            JobOutcome::SUCCEEDED => [JobState::Succeeded, null],
            // The DNS servers refused the records: the customer's to change.
            JobOutcome::FAILED => [JobState::Failed, null],
            JobOutcome::RETRY, JobOutcome::DEFERRED => $wait === null || $change->attempt >= self::MAX_ATTEMPTS
                ? [JobState::NeedsStaff, null]
                : [JobState::RetryWait, $now->modify('+' . $wait . ' seconds')],
            default => [JobState::NeedsStaff, null],
        };
        $code = $outcome->code;
        if (!$this->store->finish($change, $state, $code, $next, $now)) {
            return;
        }
        $details = ['change' => $change->id, 'domain' => $change->domainId, 'type' => $change->type->code(), 'attempt' => $change->attempt];
        if ($state === JobState::Succeeded) {
            $this->audit->record(AuditEventType::DOMAIN_DNS_CHANGE_SUCCEEDED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $change->accountId, details: $details);
        } elseif ($state === JobState::Failed) {
            $this->audit->record(AuditEventType::DOMAIN_DNS_CHANGE_FAILED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $change->accountId, details: $details + ['code' => $code ?? 'failed']);
        } elseif ($state === JobState::NeedsStaff) {
            $this->needsStaff($change->id, $change->accountId, $change->orderId, $code ?? 'needs_staff', $change->domainId);
        }
    }

    private function send(DnsZones $provider, ClaimedDnsChange $change): JobOutcome
    {
        $zone = $this->leftovers?->beforeUse($provider, $change->zone, $change->domainId) ?? $provider->createZone($change->zone);
        if ($zone->result !== JobOutcome::SUCCEEDED) {
            return $zone;
        }

        return $provider->replaceRecordSet($change->zone, $change->name, $change->type, $this->store->recordSet($change->domainId, $change->name, $change->type));
    }

    private function needsStaff(string $changeId, string $accountId, string $orderId, string $code, string $domainId): void
    {
        $this->audit->record(AuditEventType::DOMAIN_DNS_CHANGE_NEEDS_STAFF, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $accountId, details: [
            'change' => $changeId,
            'domain' => $domainId,
            'code' => $code,
        ]);
        $this->alerts?->dnsChangeNeedsStaff($orderId, $code);
    }

    private static function kind(bool $simulated): string
    {
        return $simulated ? 'simulated' : 'real';
    }
}
