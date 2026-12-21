<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Sync;

/**
 * What a registrar says about the registrant's ICANN email verification
 * (THREAT-MODEL-PROVISIONING.md PV-331): confirmed or not, and when. Never
 * the address itself or any registrar text.
 */
final readonly class RegistrantVerification
{
    public function __construct(
        public bool $verified,
        public ?\DateTimeImmutable $verifiedAt,
    ) {
    }
}
