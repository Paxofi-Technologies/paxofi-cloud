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
        /**
         * PV-395: our own name servers when the domain is to use them; null when it uses others.
         *
         * @var list<string>|null
         */
        public ?array $ourNameServers = null,
        /** PV-396: whether the registration itself is known to have set them; if not, they are set right after. */
        public bool $nameServersSet = false,
    ) {
    }
}
