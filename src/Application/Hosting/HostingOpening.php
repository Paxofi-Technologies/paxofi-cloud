<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Hosting\HostingApp;

/** One press of "Open cPanel" (THREAT-MODEL-HOSTING.md HO-16). The key is public; its secret half is only in the browser. */
final readonly class HostingOpening
{
    public const string READY = 'ready';

    public function __construct(
        public string $id,
        public string $serviceId,
        public string $accountId,
        public string $identityId,
        public HostingApp $app,
        public string $publicKey,
        public \DateTimeImmutable $requestedAt,
        public ?\DateTimeImmutable $answeredAt = null,
        public ?string $code = null,
        #[\SensitiveParameter]
        public ?string $sealedLink = null,
    ) {
    }
}
