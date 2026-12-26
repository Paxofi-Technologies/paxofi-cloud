<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** A link two staff members agreed on, for the worker to carry out (ED-11). */
final readonly class ApprovedLink
{
    public function __construct(
        public string $id,
        public string $registrar,
        public string $name,
        public string $accountId,
        public ?string $ownerHint,
        public int $attempts,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
