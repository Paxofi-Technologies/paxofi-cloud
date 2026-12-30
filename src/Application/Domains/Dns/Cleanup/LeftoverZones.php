<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Cleanup;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * PV-400 (THREAT-MODEL-PROVISIONING §4.50): a zone an earlier holder of a name left on our DNS
 * servers is removed before the next holder's zone is made, because a zone that exists counts as
 * made and the old records would go on answering. Both methods return null when the zone may be
 * made now, or why not yet.
 */
final readonly class LeftoverZones
{
    public function __construct(private ZoneCleanupStore $store, private AuditTrail $audit, private Clock $clock)
    {
    }

    /** Before a registration. The registry has just said the name is free, so whoever had it here has lost it. */
    public function beforeRegistration(DnsZones $zones, string $name): ?JobOutcome
    {
        $earlier = $this->earlier($zones, $name, null);
        foreach ($earlier as $zone) {
            if (!$zone->stillLeft) {
                // Our own list says a customer still holds the name: a member of staff looks before anything is removed or bought.
                return JobOutcome::needsStaff('dns_zone_in_use');
            }
        }

        return $this->remove($zones, $name, $earlier);
    }

    /** Before a domain held with us first uses our DNS servers. Its own records are never removed. */
    public function beforeUse(DnsZones $zones, string $name, string $domainId): ?JobOutcome
    {
        $earlier = array_values(array_filter($this->earlier($zones, $name, $domainId), static fn (DepartedZone $z): bool => $z->stillLeft && !$z->nameInUse));

        return $this->remove($zones, $name, $earlier);
    }

    /** @return list<DepartedZone> */
    private function earlier(DnsZones $zones, string $name, ?string $domainId): array
    {
        $now = $this->clock->now();
        $this->store->recordDepartures($now);

        return $this->store->earlierHolders($name, $zones->simulated(), $domainId, $now);
    }

    /** @param list<DepartedZone> $earlier */
    private function remove(DnsZones $zones, string $name, array $earlier): ?JobOutcome
    {
        if ($earlier === []) {
            return null;
        }
        $removed = $zones->deleteZone($name);
        if ($removed->result !== JobOutcome::SUCCEEDED) {
            return $removed;
        }
        foreach ($earlier as $zone) {
            $this->store->finish($zone->domainId, $this->clock->now(), 'in_use');
            $this->audit->record(AuditEventType::DOMAIN_DNS_ZONE_REMOVED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $zone->accountId, details: [
                'domain_id' => $zone->domainId,
                'provider' => $zones->provider(),
                'reason' => 'name_taken_again',
            ]);
        }

        return null;
    }
}
