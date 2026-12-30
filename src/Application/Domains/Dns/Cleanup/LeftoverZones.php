<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Cleanup;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainStore;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * PV-400 (THREAT-MODEL-PROVISIONING §4.50): a zone an earlier holder of a name left on our DNS
 * servers is removed before the next holder's zone is made, because a zone that exists counts as
 * made and the old records would go on answering. Both methods return null when the zone may be
 * made now, or why not yet.
 */
final readonly class LeftoverZones
{
    public function __construct(private ZoneCleanupStore $store, private AuditTrail $audit, private Clock $clock, private ?OutsideDomainStore $outside = null)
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

        return $this->remove($zones, $name, $earlier, null);
    }

    /** Before a domain whose DNS we keep first uses our DNS servers. Its own records are never removed. */
    public function beforeUse(DnsZones $zones, string $name, string $domainId): ?JobOutcome
    {
        // PV-410: the same customer moved the domain to us, so its records come along and its zone stays.
        $moved = $this->outside?->moveTo($domainId, $this->clock->now());
        if ($moved !== null) {
            $this->audit->record(AuditEventType::OUTSIDE_DOMAIN_REMOVED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), details: ['domain' => $moved, 'reason' => 'moved_here', 'moved_to' => $domainId]);
        }
        $earlier = array_values(array_filter($this->earlier($zones, $name, $domainId), static fn (DepartedZone $z): bool => $z->stillLeft && !$z->nameInUse));

        return $this->remove($zones, $name, $earlier, $domainId);
    }

    /** @return list<DepartedZone> */
    private function earlier(DnsZones $zones, string $name, ?string $domainId): array
    {
        $now = $this->clock->now();
        $this->store->recordDepartures($now);

        return $this->store->earlierHolders($name, $zones->simulated(), $domainId, $now);
    }

    /** @param list<DepartedZone> $earlier */
    private function remove(DnsZones $zones, string $name, array $earlier, ?string $domainId): ?JobOutcome
    {
        // PV-410: zones of the same name kept for a domain registered elsewhere.
        $outside = $this->outside?->leftovers(20, $name, $zones->simulated(), $domainId) ?? [];
        if ($earlier === [] && $outside === []) {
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
        foreach ($outside as $domain) {
            $this->outside->remove($domain->id, 'registered_here', $this->clock->now());
            $this->outside->zoneGone($domain->id, $this->clock->now());
            $this->audit->record(AuditEventType::DOMAIN_DNS_ZONE_REMOVED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), accountId: $domain->accountId, details: [
                'domain_id' => $domain->id,
                'provider' => $zones->provider(),
                'reason' => 'name_taken_again',
            ]);
        }

        return null;
    }
}
