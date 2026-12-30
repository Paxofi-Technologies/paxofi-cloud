<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Outside;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Domains\Dns\OurNameServers;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;

/**
 * A customer keeps the DNS of a domain registered elsewhere with us
 * (THREAT-MODEL-PROVISIONING.md §4.51, PV-402 to PV-409): they add the name,
 * show they control it with a TXT record, enter its records on the DNS page
 * and then change its name servers. The caller has checked the session and
 * `domains.manage`. Nothing here asks the internet; the provider worker does.
 */
final readonly class OutsideDomains
{
    public const int MAX = 10;
    public const int REQUESTS_PER_HOUR = 30;
    private const string ID = '/^[a-f0-9]{32}$/D';
    private const string NAME = '/^(?=.{4,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/D';
    /** PV-403: second levels that countries sell names under, as in example.co.uk. */
    private const array SECOND_LEVELS = ['ac', 'co', 'com', 'edu', 'gen', 'go', 'gov', 'id', 'info', 'ltd', 'me', 'mil', 'mobi', 'name', 'ne', 'net', 'nom', 'or', 'org', 'plc', 'sch', 'web'];

    /** @param list<string> $reserved our own names; they and everything under them are refused */
    public function __construct(
        private OutsideDomainStore $store,
        private OutsideDnsAccess $access,
        private ExtensionQuotes $extensions,
        private RateLimiter $limiter,
        private Clock $clock,
        private AuditTrail $audit,
        private array $reserved,
        private bool $simulated,
        /** Whether a transfer to us can be ordered now, so the page offers it only then. */
        private bool $transfersOpen,
    ) {
    }

    /** @return array{can_add: bool, can_transfer: bool, limit: int, nameservers: list<string>, domains: list<array<string, mixed>>} */
    public function view(string $accountId): array
    {
        $now = $this->clock->now();

        return [
            'can_add' => $this->access->openTo($accountId),
            'can_transfer' => $this->transfersOpen,
            'limit' => self::MAX,
            'nameservers' => OurNameServers::HOSTS,
            'domains' => array_map(static fn (OutsideDomain $d): array => $d->toArray($now), $this->store->all($accountId)),
        ];
    }

    /** @throws OutsideDomainRefused */
    public function add(string $identityId, string $accountId, ClientContext $client, mixed $domain): void
    {
        $actor = ['actor' => $identityId];
        if (!$this->access->openTo($accountId)) {
            throw $this->refused($client, $accountId, $actor, OutsideDomainRefused::CLOSED);
        }
        $this->limit($accountId);
        $name = is_string($domain) ? rtrim(strtolower(trim($domain)), '.') : '';
        $problem = $this->problem($name);
        if ($problem !== null) {
            throw $this->refused($client, $accountId, $actor, $problem);
        }
        $new = new OutsideDomain(bin2hex(random_bytes(16)), $accountId, $name, $this->simulated, bin2hex(random_bytes(16)), $identityId, $this->clock->now());
        $result = $this->store->add($new, self::MAX);
        if ($result !== OutsideDomainStore::ADDED) {
            throw $this->refused($client, $accountId, $actor, $result);
        }
        $this->audit->record(AuditEventType::OUTSIDE_DOMAIN_ADDED, AuditEvent::SUCCESS, $client, $identityId, $accountId, $actor + ['domain' => $new->id]);
    }

    /**
     * "Check now": reads the proof, or the name servers of a proven domain.
     *
     * @throws OutsideDomainRefused
     */
    public function check(string $accountId, mixed $id): void
    {
        $domain = $this->own($accountId, $id);
        $this->limit($accountId);
        if ($domain->suspendedAt !== null) {
            throw new OutsideDomainRefused(OutsideDomainRefused::SUSPENDED);
        }
        if ($domain->verifiedAt === null && !$this->access->openTo($accountId)) {
            throw new OutsideDomainRefused(OutsideDomainRefused::CLOSED);
        }
        if ($domain->checkRequestedAt === null) {
            $this->store->requestCheck($domain->id, $this->clock->now());
        }
    }

    /** @throws OutsideDomainRefused */
    public function remove(string $identityId, string $accountId, ClientContext $client, mixed $id): void
    {
        $domain = $this->own($accountId, $id);
        $actor = ['actor' => $identityId, 'domain' => $domain->id];
        if ($domain->suspendedAt !== null) {
            // PV-411: removing it would lift the block on the name.
            throw $this->refused($client, $accountId, $actor, OutsideDomainRefused::SUSPENDED);
        }
        if (!$this->store->remove($domain->id, 'customer', $this->clock->now())) {
            throw new OutsideDomainRefused(OutsideDomainRefused::NOT_FOUND);
        }
        $this->audit->record(AuditEventType::OUTSIDE_DOMAIN_REMOVED, AuditEvent::SUCCESS, $client, $identityId, $accountId, $actor + ['reason' => 'customer']);
    }

    /** PV-403: why the name cannot be added by anyone. */
    private function problem(string $name): ?string
    {
        if (preg_match(self::NAME, $name) !== 1) {
            return OutsideDomainRefused::INVALID;
        }
        foreach ($this->reserved as $ours) {
            if ($name === $ours || str_ends_with($name, '.' . $ours)) {
                return OutsideDomainRefused::NOT_ALLOWED;
            }
        }
        if ($this->publicSuffix($name)) {
            return OutsideDomainRefused::NOT_ALLOWED;
        }
        $parent = explode('.', $name, 2)[1];

        // A zone for part of a domain would answer instead of the records its owner keeps with us.
        return !str_contains($parent, '.') || $this->publicSuffix($parent) ? null : OutsideDomainRefused::SUBDOMAIN;
    }

    private function publicSuffix(string $name): bool
    {
        $labels = explode('.', $name);

        return $this->extensions->quote($name) !== null
            || (count($labels) === 2 && strlen($labels[1]) === 2 && in_array($labels[0], self::SECOND_LEVELS, true));
    }

    private function own(string $accountId, mixed $id): OutsideDomain
    {
        return (is_string($id) && preg_match(self::ID, $id) === 1 ? $this->store->find($accountId, $id) : null)
            ?? throw new OutsideDomainRefused(OutsideDomainRefused::NOT_FOUND);
    }

    private function limit(string $accountId): void
    {
        $retry = $this->limiter->hit('outside-dns:' . hash('sha256', $accountId), self::REQUESTS_PER_HOUR, 3600);
        if ($retry > 0) {
            throw new OutsideDomainRefused(OutsideDomainRefused::TOO_MANY, $retry);
        }
    }

    /** @param array<string, string> $actor */
    private function refused(ClientContext $client, string $accountId, array $actor, string $reason): OutsideDomainRefused
    {
        $this->audit->record(AuditEventType::OUTSIDE_DOMAIN_REFUSED, AuditEvent::FAILURE, $client, $actor['actor'] ?? null, $accountId, $actor + ['reason' => $reason]);

        return new OutsideDomainRefused($reason);
    }
}
