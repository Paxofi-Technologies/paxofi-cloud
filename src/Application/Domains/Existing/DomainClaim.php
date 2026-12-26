<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** A customer's "I already have this domain with Paxofi", for the worker (ED-10). `entryId` is null when we hold no such domain for them. */
final readonly class DomainClaim
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $name,
        /** True once the customer typed the right code. */
        public bool $confirmed,
        public int $attempts,
        public ?string $ownerHash,
        public ?string $entryId,
        public ?string $registrar,
        public ?\DateTimeImmutable $expiresAt,
    ) {
    }
}
