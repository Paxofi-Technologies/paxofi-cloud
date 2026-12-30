<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Cleanup;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DnsZones;
use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\RegistryNameServers;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Dangling DNS (THREAT-MODEL-PROVISIONING §4.41, PV-348 to PV-354; domain
 * management G-2, DM-16, DM-T10). Runs in the provider worker. Every 15 minutes
 * it records domains that have left us, then checks up to 20 of them, each at
 * most once a day: the zone is removed from our DNS servers once the registry no
 * longer sends the domain to them, or 30 days after it left. The flag scan runs
 * once a day. Never throws; a failure is logged by class and tried next time.
 */
final class DnsZoneCleanup
{
    public const int INTERVAL_SECONDS = 900;
    public const int BATCH = 20;
    public const int RECHECK_SECONDS = 86_400;
    public const int DEADLINE_DAYS = 30;
    public const int SCAN_LIMIT = 5_000;

    private ?\DateTimeImmutable $lastRun = null;
    private ?\DateTimeImmutable $lastScan = null;

    /** @var array<string, DnsZones> */
    private readonly array $zones;

    /**
     * @param list<DnsZones> $zones the DNS servers, as the DNS change worker has them: at most one real and one simulated
     * @param RegistryNameServers|null $registry RDAP, for real domains; null where no real DNS servers are wired
     * @param RegistryNameServers|null $simulatedRegistry the simulator's answer, for simulated domains (PV-353)
     */
    public function __construct(
        private readonly ZoneCleanupStore $store,
        array $zones,
        private readonly ?RegistryNameServers $registry,
        private readonly ?RegistryNameServers $simulatedRegistry,
        private readonly PaxofiHosts $hosts,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
        private readonly ?Logger $logger = null,
    ) {
        $byKind = [];
        foreach ($zones as $provider) {
            $byKind[$provider->simulated() ? 'simulated' : 'real'] = $provider;
        }
        $this->zones = $byKind;
    }

    /** @return int zones removed in this pass */
    public function runOnce(): int
    {
        $now = $this->clock->now();
        if ($this->lastRun !== null && $now < $this->lastRun->modify('+' . self::INTERVAL_SECONDS . ' seconds')) {
            return 0;
        }
        $this->lastRun = $now;
        $removed = 0;
        try {
            $this->store->recordDepartures($now);
            foreach ($this->store->due($now, $now->modify('-' . self::RECHECK_SECONDS . ' seconds'), self::BATCH) as $zone) {
                $removed += $this->check($zone, $now) ? 1 : 0;
            }
        } catch (\Throwable $e) {
            $this->logger?->error('domain_dns.zone_cleanup_failed', ['exception' => $e::class]);
        }
        if ($this->lastScan === null || $now >= $this->lastScan->modify('+' . self::RECHECK_SECONDS . ' seconds')) {
            $this->lastScan = $now;
            try {
                $this->scan($now);
            } catch (\Throwable $e) {
                $this->logger?->error('domain_dns.record_scan_failed', ['exception' => $e::class]);
            }
        }

        return $removed;
    }

    /** PV-349 to PV-351: true when the zone was removed. */
    private function check(DepartedZone $zone, \DateTimeImmutable $now): bool
    {
        if (!$zone->stillLeft || $zone->nameInUse) {
            // PV-350: the domain is ours again, or the same name's holder with us now has records there: that zone is in use.
            $this->store->finish($zone->domainId, $now, 'in_use');

            return false;
        }
        $kind = $zone->simulated ? 'simulated' : 'real';
        $zones = $this->zones[$kind] ?? null;
        if ($zones === null) {
            $this->store->checked($zone->domainId, $now, 'dns_unavailable');

            return false;
        }
        $outcome = null;
        // PV-401: another customer's domain may still be sent to this zone, so it goes by the registry alone, never by the deadline.
        if (!$zone->nameHeld && $now >= $zone->leftAt->modify('+' . self::DEADLINE_DAYS . ' days')) {
            $outcome = 'deadline';
        } else {
            $registry = $zone->simulated ? $this->simulatedRegistry : $this->registry;
            $delegation = $registry?->delegation($zone->name) ?? RegistryDelegation::unknown();
            if ($delegation->kind === RegistryDelegation::NOT_REGISTERED) {
                $outcome = 'not_registered';
            } elseif ($delegation->kind === RegistryDelegation::DELEGATED && !$delegation->usesOurNameServers()) {
                $outcome = 'released';
            } else {
                $this->store->checked($zone->domainId, $now, $delegation->kind === RegistryDelegation::UNKNOWN ? 'registry_unknown' : 'still_delegated');

                return false;
            }
        }
        $result = $zones->deleteZone($zone->name);
        if ($result->result !== JobOutcome::SUCCEEDED) {
            $code = $result->code ?? $result->result;
            $this->store->checked($zone->domainId, $now, $code);
            $this->audit->record(AuditEventType::DOMAIN_DNS_ZONE_LEFT, AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $zone->accountId, details: [
                'domain_id' => $zone->domainId,
                'provider' => $zones->provider(),
                'code' => $code,
            ]);

            return false;
        }
        $this->store->finish($zone->domainId, $now, $outcome);
        $this->audit->record(AuditEventType::DOMAIN_DNS_ZONE_REMOVED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $zone->accountId, details: [
            'domain_id' => $zone->domainId,
            'provider' => $zones->provider(),
            'reason' => $outcome,
        ]);

        return true;
    }

    /** PV-352: records of live domains that send traffic to one of our host names that is not a live service. */
    private function scan(\DateTimeImmutable $now): void
    {
        $flags = [];
        foreach ($this->store->recordsNamingUs(self::SCAN_LIMIT) as $row) {
            $target = $row['record']->targetHost();
            if ($target !== null && $this->hosts->unused($target)) {
                $flags[$row['id']] = ['domain_id' => $row['domain_id'], 'account_id' => $row['account_id']];
            }
        }
        foreach ($this->store->replaceFlags($flags, $now) as $recordId) {
            $flag = $flags[$recordId];
            $this->audit->record(AuditEventType::DOMAIN_DNS_RECORD_FLAGGED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $flag['account_id'], details: [
                'domain_id' => $flag['domain_id'],
                'record_id' => $recordId,
                'reason' => 'unused_paxofi_host',
            ]);
        }
    }
}
