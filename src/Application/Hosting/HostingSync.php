<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** A service whose server may not match why it should be off (THREAT-MODEL-HOSTING.md HO-64). */
final readonly class HostingSync
{
    /** @param list<string> $reasons why it is off now: billing, abuse, staff; none brings it back */
    public function __construct(
        public HostingService $service,
        public array $reasons,
        /** What the server is told; null when no reason is open. */
        public ?string $serverReason,
        public int $tries,
        /** Staff stopped it and the customer was not told yet (HO-71). */
        public bool $newStop,
    ) {
    }
}
