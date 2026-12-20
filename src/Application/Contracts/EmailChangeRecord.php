<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** A completed email change as ConfirmEmailChange writes it (threat model §6.34). */
final readonly class EmailChangeRecord
{
    public function __construct(
        public string $changeId,
        public string $identityId,
        public string $oldEmail,
        public string $oldEmailLookup,
        public string $newEmail,
        public string $newEmailLookup,
        public string $undoTokenHash,
        public \DateTimeImmutable $changedAt,
        public \DateTimeImmutable $undoExpiresAt,
    ) {
    }
}
