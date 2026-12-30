<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Outside;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\DnsZones;
use PaxofiCloud\Application\Contracts\HostingDomainProofReader;
use PaxofiCloud\Application\Contracts\PublicNameServers;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Domains registered elsewhere, in the provider worker (THREAT-MODEL-PROVISIONING.md
 * PV-404, PV-408, PV-411): reads proofs customers asked for, reads which name
 * servers each proven domain uses, moves the records of one that was transferred to
 * us to the registered domain, removes one that has not used ours for 30
 * days, and takes the zones of removed and suspended ones off our DNS servers.
 */
final class OutsideDomainWorker
{
    private const int PROOFS = 3;
    private const int NAME_SERVERS = 5;
    private const int ARRIVALS = 5;
    private const int ZONES = 10;
    private const int RETRY_SECONDS = 300;

    /** @var array<string, DnsZones> */
    private readonly array $zones;
    /** @var array<string, \DateTimeImmutable> when a zone that could not be removed is tried again */
    private array $retryAt = [];

    /** @param list<DnsZones> $zones as the DNS change worker has them */
    public function __construct(
        private readonly OutsideDomainStore $store,
        private readonly HostingDomainProofReader $proofs,
        private readonly PublicNameServers $nameServers,
        array $zones,
        private readonly AuditTrail $audit,
        private readonly Clock $clock,
    ) {
        $byKind = [];
        foreach ($zones as $provider) {
            $byKind[$provider->simulated() ? 'simulated' : 'real'] = $provider;
        }
        $this->zones = $byKind;
    }

    /** @return int proofs read, which a customer may be waiting for */
    public function runOnce(): int
    {
        $this->receive();
        $this->removeZones();
        $due = $this->store->proofsDue(self::PROOFS);
        foreach ($due as $domain) {
            $this->prove($domain);
        }
        foreach ($this->store->nameServersDue($this->clock->now(), self::NAME_SERVERS) as $domain) {
            $this->readNameServers($domain);
        }

        return count($due);
    }

    private function prove(OutsideDomain $domain): void
    {
        $shown = $this->proofs->shows(OutsideDomain::recordName($domain->name), OutsideDomain::recordValue($domain->token));
        $now = $this->clock->now();
        if ($shown !== true) {
            $this->store->proofRead($domain->id, $shown === null ? OutsideDomain::NO_ANSWER : OutsideDomain::MISSING, $now);

            return;
        }
        $verified = $this->store->verify($domain->id, $now);
        $this->record(
            $verified ? AuditEventType::OUTSIDE_DOMAIN_VERIFIED : AuditEventType::OUTSIDE_DOMAIN_REFUSED,
            $domain,
            $verified ? [] : ['reason' => OutsideDomain::HELD],
            $verified,
        );
    }

    private function readNameServers(OutsideDomain $domain): void
    {
        $this->store->nameServersRead($domain->id, $this->nameServers->usesOurs($domain->name), $this->clock->now());
        $end = $this->store->find(null, $domain->id)?->removedAfter();
        if ($end !== null && $this->clock->now() >= $end && $this->store->remove($domain->id, 'not_used', $this->clock->now())) {
            $this->record(AuditEventType::OUTSIDE_DOMAIN_REMOVED, $domain, ['reason' => 'not_used']);
        }
    }

    /** PV-410: before its first change is sent, which would clear the outside zone. */
    private function receive(): void
    {
        foreach ($this->store->arrivals(self::ARRIVALS) as $domainId) {
            $moved = $this->store->moveTo($domainId, $this->clock->now());
            if ($moved !== null) {
                $this->audit->record(AuditEventType::OUTSIDE_DOMAIN_REMOVED, AuditEvent::SUCCESS, ClientContext::ip('0.0.0.0'), details: ['domain' => $moved, 'reason' => 'moved_here', 'moved_to' => $domainId]);
            }
        }
    }

    private function removeZones(): void
    {
        $now = $this->clock->now();
        foreach ($this->store->leftovers(self::ZONES * 5) as $domain) {
            $zones = $this->zones[$domain->simulated ? 'simulated' : 'real'] ?? null;
            if ($zones === null || (isset($this->retryAt[$domain->id]) && $now < $this->retryAt[$domain->id])) {
                continue;
            }
            $result = $zones->deleteZone($domain->name);
            if ($result->result === JobOutcome::SUCCEEDED) {
                $this->store->zoneGone($domain->id, $now);
                unset($this->retryAt[$domain->id]);
                $this->record(AuditEventType::DOMAIN_DNS_ZONE_REMOVED, $domain, ['provider' => $zones->provider(), 'reason' => $domain->suspendedAt === null ? 'outside_removed' : 'outside_suspended']);
            } else {
                $this->retryAt[$domain->id] = $now->modify('+' . self::RETRY_SECONDS . ' seconds');
                $this->record(AuditEventType::DOMAIN_DNS_ZONE_LEFT, $domain, ['provider' => $zones->provider(), 'code' => $result->code ?? $result->result], false);
            }
        }
    }

    /** @param array<string, string> $details */
    private function record(string $type, OutsideDomain $domain, array $details, bool $success = true): void
    {
        $this->audit->record($type, $success ? AuditEvent::SUCCESS : AuditEvent::FAILURE, ClientContext::ip('0.0.0.0'), accountId: $domain->accountId, details: ['domain' => $domain->id] + $details);
    }
}
