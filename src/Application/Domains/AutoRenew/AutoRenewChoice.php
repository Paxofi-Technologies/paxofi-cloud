<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\AutoRenew;

/** The newest auto-renew choice for a domain (PV-235): who made it, under which terms, and when. */
final readonly class AutoRenewChoice
{
    public function __construct(
        public bool $enabled,
        public string $actorId,
        public string $termsVersion,
        public \DateTimeImmutable $changedAt,
    ) {
    }
}
