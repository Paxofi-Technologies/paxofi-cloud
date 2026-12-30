<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomain;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainStore;

/** Domains registered elsewhere in memory; MysqlOutsideDomainStore is checked against MySQL in OutsideDomainsIntegrationTest. */
final class InMemoryOutsideDomainStore implements OutsideDomainStore
{
    /** @var array<string, OutsideDomain> */
    public array $domains = [];
    /** @var array<string, string> id => why it was removed */
    public array $removed = [];
    /** @var array<string, true> */
    public array $zonesGone = [];
    /** @var array<string, \DateTimeImmutable> */
    public array $nameServersReadAt = [];
    /** @var array<string, string> registered domain => the outside domain that moves to it */
    public array $moves = [];
    /** @var list<string> names registered with us in the account that adds them */
    public array $ownNames = [];

    /** @param array<string, mixed> $changes */
    public function put(string $id, string $accountId, string $name, array $changes = []): OutsideDomain
    {
        return $this->domains[$id] = self::with(
            new OutsideDomain($id, $accountId, $name, true, str_repeat('7', 32), 'd1000000000000000000000000000001', new \DateTimeImmutable('2027-02-01T09:00:00Z')),
            $changes,
        );
    }

    /** @param array<string, mixed> $changes */
    public function set(string $id, array $changes): void
    {
        $this->domains[$id] = self::with($this->domains[$id], $changes);
    }

    public function find(?string $accountId, string $id): ?OutsideDomain
    {
        $domain = $this->domains[$id] ?? null;

        return $domain === null || isset($this->removed[$id]) || ($accountId !== null && $accountId !== $domain->accountId) ? null : $domain;
    }

    public function named(string $name): ?OutsideDomain
    {
        return $this->only(static fn (OutsideDomain $d): bool => $d->name === $name && $d->verifiedAt !== null)[0] ?? null;
    }

    public function all(string $accountId): array
    {
        return $this->only(static fn (OutsideDomain $d): bool => $d->accountId === $accountId);
    }

    public function add(OutsideDomain $domain, int $max): string
    {
        $open = $this->all($domain->accountId);
        if (in_array($domain->name, array_column($open, 'name'), true)) {
            return self::EXISTS;
        }
        if (count($open) >= $max) {
            return self::FULL;
        }
        if (in_array($domain->name, $this->ownNames, true)) {
            return self::OWN;
        }
        $this->domains[$domain->id] = $domain;

        return self::ADDED;
    }

    public function requestCheck(string $id, \DateTimeImmutable $now): void
    {
        unset($this->nameServersReadAt[$id]);
        $this->set($id, ['checkRequestedAt' => $this->domains[$id]->verifiedAt === null ? $now : null]);
    }

    public function proofsDue(int $limit): array
    {
        return array_slice($this->only(static fn (OutsideDomain $d): bool => $d->checkRequestedAt !== null), 0, $limit);
    }

    public function proofRead(string $id, string $code, \DateTimeImmutable $now): void
    {
        $this->set($id, ['checkRequestedAt' => null, 'lastCode' => $code]);
    }

    public function verify(string $id, \DateTimeImmutable $now): bool
    {
        $domain = $this->domains[$id];
        $holder = $this->named($domain->name);
        if ($domain->registeredHere || $holder?->suspendedAt !== null) {
            $this->proofRead($id, OutsideDomain::HELD, $now);

            return false;
        }
        if ($holder !== null) {
            $this->remove($holder->id, 'proved_again', $now);
        }
        $this->set($id, ['checkRequestedAt' => null, 'lastCode' => OutsideDomain::VERIFIED, 'verifiedAt' => $now]);

        return true;
    }

    public function nameServersDue(\DateTimeImmutable $now, int $limit): array
    {
        return array_slice($this->only(fn (OutsideDomain $d): bool => $d->verifiedAt !== null && $d->suspendedAt === null
            && (!isset($this->nameServersReadAt[$d->id]) || $this->nameServersReadAt[$d->id] < $now->modify('-1 day'))), 0, $limit);
    }

    public function nameServersRead(string $id, ?bool $ours, \DateTimeImmutable $now): void
    {
        $this->nameServersReadAt[$id] = $now;
        $this->set($id, ($ours === null ? [] : ['usesOurs' => $ours]) + ($ours === true ? ['usedOursAt' => $now] : []));
    }

    public function remove(string $id, string $reason, \DateTimeImmutable $now): bool
    {
        if ($this->find(null, $id) === null) {
            return false;
        }
        $this->removed[$id] = $reason;

        return true;
    }

    public function leftovers(int $limit, ?string $name = null, bool $simulated = false, ?string $exceptId = null): array
    {
        return array_slice(array_values(array_filter($this->domains, fn (OutsideDomain $d): bool => $d->verifiedAt !== null && !isset($this->zonesGone[$d->id])
            && ($name === null ? isset($this->removed[$d->id]) || $d->suspendedAt !== null : $d->name === $name && $d->simulated === $simulated && $d->id !== $exceptId))), 0, $limit);
    }

    public function zoneGone(string $id, \DateTimeImmutable $now): void
    {
        $this->zonesGone[$id] = true;
    }

    public function arrivals(int $limit): array
    {
        return array_slice(array_keys($this->moves), 0, $limit);
    }

    public function moveTo(string $domainId, \DateTimeImmutable $now): ?string
    {
        $id = $this->moves[$domainId] ?? null;
        unset($this->moves[$domainId]);
        if ($id !== null) {
            $this->remove($id, 'moved_here', $now);
            $this->zoneGone($id, $now);
        }

        return $id;
    }

    public function suspend(string $id, string $staffId, string $reason, \DateTimeImmutable $now): bool
    {
        $domain = $this->find(null, $id);
        if ($domain?->verifiedAt === null || $domain->suspendedAt !== null) {
            return false;
        }
        $this->set($id, ['suspendedAt' => $now, 'suspendedBy' => $staffId]);

        return true;
    }

    public function restore(string $id, string $staffId, \DateTimeImmutable $now): bool
    {
        $domain = $this->find(null, $id);
        if ($domain?->suspendedAt === null || $domain->suspendedBy === $staffId) {
            return false;
        }
        unset($this->zonesGone[$id]);
        $this->set($id, ['suspendedAt' => null, 'suspendedBy' => null, 'usesOurs' => null, 'usedOursAt' => $now]);

        return true;
    }

    /**
     * @param \Closure(OutsideDomain): bool $keep
     * @return list<OutsideDomain>
     */
    private function only(\Closure $keep): array
    {
        return array_values(array_filter($this->domains, fn (OutsideDomain $d): bool => !isset($this->removed[$d->id]) && $keep($d)));
    }

    /** @param array<string, mixed> $changes */
    private static function with(OutsideDomain $domain, array $changes): OutsideDomain
    {
        /** @var array{id: string, accountId: string, name: string, simulated: bool, token: string, addedBy: string, addedAt: \DateTimeImmutable, checkRequestedAt?: ?\DateTimeImmutable, lastCode?: ?string, verifiedAt?: ?\DateTimeImmutable, usesOurs?: ?bool, usedOursAt?: ?\DateTimeImmutable, suspendedAt?: ?\DateTimeImmutable, suspendedBy?: ?string, registeredHere?: bool} $all */
        $all = array_merge(get_object_vars($domain), $changes);

        return new OutsideDomain(...$all);
    }
}
