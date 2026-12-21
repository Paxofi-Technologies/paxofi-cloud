<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Verification;

/**
 * A domain whose registrant may still have to confirm their email address
 * with the registrar (THREAT-MODEL-PROVISIONING.md PV-330): registered or
 * transferred in at `startedAt`, or given a new registrant address by a
 * contact change that completed then, with its account owner if active
 * and the registrant address and name from its newest contact change.
 */
final readonly class UnverifiedDomain
{
    public function __construct(
        public string $domainId,
        public string $name,
        public string $registrar,
        public \DateTimeImmutable $startedAt,
        public ?string $ownerEmail,
        public string $ownerName,
        public ?string $registrantEmail = null,
        public string $registrantName = '',
    ) {
    }
}
