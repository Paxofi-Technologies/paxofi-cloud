<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Application\Domains\Dns\Cleanup\LeftoverZones;
use PaxofiCloud\Application\Domains\Dns\OurNameServers;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;

/**
 * Runs queued name server changes (THREAT-MODEL-PROVISIONING.md PV-170 to
 * PV-172). Reclaims lost leases, then claims due changes one at a time
 * under a lease and calls the domain's registrar outside any transaction.
 * The same list twice is harmless, so an attempt that may have reached the
 * registrar is simply sent again. Simulated domains go only to a
 * simulator, real ones only to a real registrar. When the new list has our
 * own name servers, the domain's zone is made on our DNS servers first
 * (PV-398), or the domain would stop resolving.
 */
final readonly class DomainNameServerWorker
{
    public const int LEASE_SECONDS = 600;
    public const int MAX_ATTEMPTS = 5;
    /** PV-170: the wait after each failed attempt. */
    public const array WAITS = [1 => 120, 2 => 600, 3 => 3600, 4 => 21600];
    private const int BATCH = 5;

    /** @var array<string, DomainNameServerChanger> "registrar:simulated" => changer */
    private array $changers;
    /** @var array<string, DnsZones> "simulated" or "real" => our DNS servers */
    private array $zones;

    /**
     * @param list<DomainNameServerChanger> $changers
     * @param list<DnsZones> $zones the simulator for simulated domains, PowerDNS for real ones
     */
    public function __construct(
        private DomainNameServerStore $store,
        private Clock $clock,
        array $changers,
        private AuditTrail $audit,
        private ?ProvisioningStaffAlerts $alerts = null,
        private ?Logger $logger = null,
        array $zones = [],
        /** PV-400: removes the zone an earlier holder of the name left behind. */
        private ?LeftoverZones $leftovers = null,
    ) {
        $byKey = [];
        foreach ($changers as $changer) {
            $byKey[self::key($changer->provider(), $changer->simulated())] = $changer;
        }
        $this->changers = $byKey;
        $byKind = [];
        foreach ($zones as $zone) {
            $byKind[$zone->simulated() ? 'simulated' : 'real'] = $zone;
        }
        $this->zones = $byKind;
    }

    /** @return int changes run in this pass */
    public function runOnce(): int
    {
        foreach ($this->store->reclaimExpired($this->clock->now(), self::MAX_ATTEMPTS) as $reclaimed) {
            if ($reclaimed->needsStaff) {
                $this->needsStaff($reclaimed->id, $reclaimed->accountId, $reclaimed->orderId, 'worker_lost');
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

    private function run(ClaimedNameServerChange $change): void
    {
        // PV-171: a real domain never reaches the simulator, a simulated one never a real registrar.
        $changer = $this->changers[self::key($change->registrar, $change->simulated)] ?? null;
        try {
            $outcome = $changer === null
                ? JobOutcome::needsStaff('registrar_unsupported')
                : ($this->zoneNotReady($change) ?? $changer->changeNameServers($change->domain, $change->hosts));
        } catch (\Throwable $e) {
            $outcome = JobOutcome::retry('handler_error');
            $this->logger?->error('domain_nameservers.change_error', ['change' => $change->id, 'error' => $e::class, 'at' => basename($e->getFile()) . ':' . $e->getLine()]);
        }
        $now = $this->clock->now();
        $wait = self::WAITS[$change->attempt] ?? null;
        [$state, $next] = match ($outcome->result) {
            JobOutcome::SUCCEEDED => [JobState::Succeeded, null],
            // PV-172: a registry refusal of the hosts is the customer's to fix; PV-396: of ours at registration, staff's.
            JobOutcome::FAILED => [$change->bySystem ? JobState::NeedsStaff : JobState::Failed, null],
            JobOutcome::RETRY, JobOutcome::DEFERRED => $wait === null || $change->attempt >= self::MAX_ATTEMPTS
                ? [JobState::NeedsStaff, null]
                : [JobState::RetryWait, $now->modify('+' . $wait . ' seconds')],
            default => [JobState::NeedsStaff, null],
        };
        $code = $outcome->code;
        if (!$this->store->finish($change, $state, $code, $next, $now)) {
            return;
        }
        $details = ['change' => $change->id, 'domain' => $change->domainId, 'attempt' => $change->attempt];
        if ($state === JobState::Succeeded) {
            $this->audit->record(AuditEventType::DOMAIN_NAMESERVERS_CHANGE_SUCCEEDED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $change->accountId, details: $details);
        } elseif ($state === JobState::Failed) {
            $this->audit->record(AuditEventType::DOMAIN_NAMESERVERS_CHANGE_FAILED, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $change->accountId, details: $details + ['code' => $code ?? 'failed']);
        } elseif ($state === JobState::NeedsStaff) {
            $this->needsStaff($change->id, $change->accountId, $change->orderId, $code ?? 'needs_staff', $change->domainId);
        }
    }

    /** PV-398: null when the list is not ours or the zone is on our DNS servers; otherwise why the domain must not be sent there yet. */
    private function zoneNotReady(ClaimedNameServerChange $change): ?JobOutcome
    {
        if (!OurNameServers::anyIn($change->hosts)) {
            return null;
        }
        $zones = $this->zones[$change->simulated ? 'simulated' : 'real'] ?? null;
        if ($zones === null) {
            return JobOutcome::needsStaff('dns_unavailable');
        }

        $zone = $this->leftovers?->beforeUse($zones, $change->domain, $change->domainId) ?? $zones->createZone($change->domain);

        return match ($zone->result) {
            JobOutcome::SUCCEEDED => null,
            JobOutcome::RETRY, JobOutcome::DEFERRED => JobOutcome::retry('dns_zone_pending'),
            default => JobOutcome::needsStaff('dns_zone_failed'),
        };
    }

    private function needsStaff(string $changeId, string $accountId, string $orderId, string $code, ?string $domainId = null): void
    {
        $details = ['change' => $changeId, 'code' => $code];
        if ($domainId !== null) {
            $details['domain'] = $domainId;
        }
        $this->audit->record(AuditEventType::DOMAIN_NAMESERVERS_CHANGE_NEEDS_STAFF, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $accountId, details: $details);
        $this->alerts?->nameServerChangeNeedsStaff($orderId, $code);
    }

    private static function key(string $registrar, bool $simulated): string
    {
        return $registrar . ':' . ($simulated ? 'simulated' : 'real');
    }
}
