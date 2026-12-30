<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns\Outside;

/** Domains registered elsewhere whose DNS is kept with us (THREAT-MODEL-PROVISIONING.md §4.51). A removed one is never returned, except by leftovers(). */
interface OutsideDomainStore
{
    public const string ADDED = 'added';
    public const string EXISTS = 'outside_exists';
    public const string FULL = 'outside_limit';
    /** It is registered with us in this account already. */
    public const string OWN = 'outside_own_domain';

    /** `accountId` null only for staff and the worker. */
    public function find(?string $accountId, string $id): ?OutsideDomain;

    /**
     * For staff: the verified holder of exactly this name.
     *
     * @phpstan-impure
     */
    public function named(string $name): ?OutsideDomain;

    /** @return list<OutsideDomain> by name */
    public function all(string $accountId): array;

    /** Adds one unless the account has it, holds the name with us or has `$max` already; checked under the account's lock. */
    public function add(OutsideDomain $domain, int $max): string;

    /** Asks for a new reading: of the proof, or of the name servers once it is proven. */
    public function requestCheck(string $id, \DateTimeImmutable $now): void;

    /** @return list<OutsideDomain> waiting for a proof reading, oldest first */
    public function proofsDue(int $limit): array;

    /** A proof reading that did not succeed. */
    public function proofRead(string $id, string $code, \DateTimeImmutable $now): void;

    /**
     * PV-404: the proof was seen. False when the name is registered with us or
     * suspended for abuse; an earlier holder of the name is removed.
     */
    public function verify(string $id, \DateTimeImmutable $now): bool;

    /** @return list<OutsideDomain> whose name servers are due to be read (PV-408), least recently read first */
    public function nameServersDue(\DateTimeImmutable $now, int $limit): array;

    /** Null when no clear answer came: the last one is kept. */
    public function nameServersRead(string $id, ?bool $ours, \DateTimeImmutable $now): void;

    /** Removes it with its records and waiting changes; its zone is left for leftovers(). False when it is gone already. */
    public function remove(string $id, string $reason, \DateTimeImmutable $now): bool;

    /**
     * Zones that may still be on our DNS servers and should not be: of removed
     * and suspended domains. With a name, every outside zone of that name but `$exceptId`'s.
     *
     * @return list<OutsideDomain>
     */
    public function leftovers(int $limit, ?string $name = null, bool $simulated = false, ?string $exceptId = null): array;

    public function zoneGone(string $id, \DateTimeImmutable $now): void;

    /**
     * PV-410: registered domains that the same account keeps an outside zone of and that have no records yet.
     *
     * @return list<string>
     */
    public function arrivals(int $limit): array;

    /** PV-410: moves the records to the same account's live registered domain of the same name when that has none; the outside domain's id, or null. */
    public function moveTo(string $domainId, \DateTimeImmutable $now): ?string;

    /** PV-411: false when it is not there or is suspended already. */
    public function suspend(string $id, string $staffId, string $reason, \DateTimeImmutable $now): bool;

    /** PV-411: sends every record again. False when it is not suspended, or was suspended by the same member. */
    public function restore(string $id, string $staffId, \DateTimeImmutable $now): bool;
}
