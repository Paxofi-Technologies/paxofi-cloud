<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Sync;

/**
 * A registrar whose API reports the registrant's ICANN email verification
 * (THREAT-MODEL-PROVISIONING.md PV-331, R-54). A read only, like DomainReader:
 * never behind the write guard or a switch. The handle is the one the
 * domain's own read gave (DomainReading::$registrantHandle); it is used for
 * this call only and never kept.
 */
interface VerificationReader extends DomainReader
{
    /** Null when the answer is unknown: the last known status is then kept. */
    public function readVerification(string $domain, string $registrantHandle): ?RegistrantVerification;
}
