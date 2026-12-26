<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Hosting\HostingDomainProof;

/** What our database knows about a domain a hosting plan is wanted for (THREAT-MODEL-HOSTING.md HO-7 to HO-9). */
interface HostingDomainStore
{
    /**
     * The account's domains that are registered with us now: not expired, left, gone or on an abuse hold.
     *
     * @return list<string> by name
     */
    public function owned(string $accountId, \DateTimeImmutable $now): array;

    /**
     * HO-9: a paid hosting line of any account, or an unpaid one of this
     * account. Another account's unpaid order does not count, so nobody can
     * block a name without paying.
     *
     * @phpstan-impure
     */
    public function hosted(string $domain, string $accountId): bool;

    public function proof(string $accountId, string $domain): ?HostingDomainProof;

    public function countProofs(string $accountId): int;

    /** Keeps the first value when the account already has one for the domain. */
    public function addProof(HostingDomainProof $proof, \DateTimeImmutable $at): void;

    public function requestCheck(string $proofId, \DateTimeImmutable $at): void;

    /** @return list<HostingDomainProof> waiting for a reading, oldest first */
    public function dueProofs(int $limit): array;

    /** Verified sets the time; a missing record clears it; no answer leaves it as it was. */
    public function recordCheck(string $proofId, string $code, \DateTimeImmutable $at): void;
}
