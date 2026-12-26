<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/** An account to read, with what was read before (THREAT-MODEL-HOSTING.md HO-36). */
final readonly class DueHostingReading
{
    public function __construct(
        public string $serviceId,
        public string $serverId,
        public string $userName,
        public string $domain,
        public \DateTimeImmutable $activatedAt,
        public ?HostingReading $last,
    ) {
    }
}
