<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** Customers' claims to domains we may hold (THREAT-MODEL-EXISTING-DOMAINS.md ED-10). */
interface DomainClaimStore
{
    public function add(string $id, string $accountId, string $name, \DateTimeImmutable $now): void;

    /**
     * Counts a try, and confirms the claim when the code is right, in time and
     * within the tries. `$verify` gets null when there is nothing to compare
     * with, and must take as long then.
     *
     * @param \Closure(?string): bool $verify the stored code hash
     */
    public function confirm(string $accountId, string $claimId, \Closure $verify, int $maxTries, \DateTimeImmutable $sentAfter, \DateTimeImmutable $now): bool;

    /** @param list<string> $resting registrars that must not be asked now */
    public function due(array $resting, \DateTimeImmutable $now): ?DomainClaim;

    public function codesSent(string $entryId, \DateTimeImmutable $since): int;

    /** @param \Closure(): void $email queued in the same transaction */
    public function codeSent(DomainClaim $claim, string $ownerHash, #[\SensitiveParameter] string $codeHash, \DateTimeImmutable $now, \Closure $email): void;

    /** @param \DateTimeImmutable|null $again null ends the claim */
    public function notDone(DomainClaim $claim, string $code, ?\DateTimeImmutable $again, \DateTimeImmutable $now): void;

    /** @param \Closure(AssignmentResult): void $emails queued in the same transaction (ED-12) */
    public function link(DomainClaim $claim, \DateTimeImmutable $expiry, bool $simulated, \DateTimeImmutable $now, \Closure $emails): AssignmentResult;

    /** The confirmed email of the account's owner. */
    public function ownerEmail(string $accountId): ?string;

    public function forget(\DateTimeImmutable $before): void;
}
