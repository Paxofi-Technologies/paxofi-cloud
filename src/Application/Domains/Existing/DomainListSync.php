<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/** Where one registrar's sync stands (THREAT-MODEL-EXISTING-DOMAINS.md ED-2, ED-17). */
final readonly class DomainListSync
{
    public function __construct(
        public string $registrar,
        public ?\DateTimeImmutable $requestedAt = null,
        public ?\DateTimeImmutable $triedAt = null,
        public ?\DateTimeImmutable $completedAt = null,
        public ?string $lastCode = null,
        public int $found = 0,
        public int $unreadable = 0,
    ) {
    }

    /** Asked for by staff, never tried, a day old, or an hour after a failure. */
    public function isDue(\DateTimeImmutable $now): bool
    {
        return $this->requestedAt !== null || $this->triedAt === null
            || $this->triedAt <= $now->modify($this->lastCode === null ? '-24 hours' : '-1 hour');
    }
}
