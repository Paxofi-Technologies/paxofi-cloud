<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Expiry;

/** A domain whose expiry reminder may be due (PV-219), with its account owner if active (PV-222). */
final readonly class ExpiringDomain
{
    public function __construct(
        public string $domainId,
        public string $name,
        public \DateTimeImmutable $expiresAt,
        public int $graceDays,
        public ?string $ownerEmail,
        public string $ownerName,
    ) {
    }
}
