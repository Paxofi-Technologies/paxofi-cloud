<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

/** A registered domain as recorded in `domains` (PV-23). */
final readonly class RegisteredDomain
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $orderId,
        public int $lineNo,
        public string $name,
        public string $registrar,
        public ?string $providerRef,
        public bool $simulated,
        public \DateTimeImmutable $registeredAt,
        public \DateTimeImmutable $expiresAt,
    ) {
    }
}
