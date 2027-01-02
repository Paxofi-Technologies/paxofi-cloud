<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Hosting\HostedSite;

/** One hosting service and the domain bought with it, as far as they are connected (THREAT-MODEL-HOSTING.md HO-99). */
final readonly class HostingLink
{
    /**
     * @param HostedSite $site what our own server said, never what a customer typed
     * @param bool $here visitors' DNS was seen sending the domain to that server after it was connected
     */
    public function __construct(
        public string $serviceId,
        public string $accountId,
        public string $orderId,
        public int $lineNo,
        public string $domainId,
        public \DateTimeImmutable $activatedAt,
        public HostedSite $site,
        public bool $here = false,
        public ?\DateTimeImmutable $connectedAt = null,
        public bool $senderDone = false,
        public bool $keyDone = false,
        public bool $told = false,
    ) {
    }
}
