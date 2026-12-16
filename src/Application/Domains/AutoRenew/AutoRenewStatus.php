<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\AutoRenew;

/** PV-243: what My domains shows about auto-renew for one domain. */
final readonly class AutoRenewStatus
{
    public function __construct(
        public bool $enabled,
        /** The outcome of the newest finished run for the current term, if any. */
        public ?string $lastOutcome,
        public ?string $lastOrderNumber,
        public ?\DateTimeImmutable $lastRunAt,
    ) {
    }
}
