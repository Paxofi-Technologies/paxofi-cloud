<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Sync;

/**
 * Reads one domain at the registrar that holds it (THREAT-MODEL-PROVISIONING.md
 * PV-302). A read only: it is never behind the write guard or a switch, and
 * it spends nothing.
 */
interface DomainReader
{
    /** The registrar name as stored on domains, e.g. "domainnameapi". */
    public function provider(): string;

    public function simulated(): bool;

    /**
     * @param \DateTimeImmutable $recordedExpiry the expiry we hold; only the
     *        simulator answers from it (PV-309), a real registrar from its own records
     */
    public function readDomain(string $domain, \DateTimeImmutable $recordedExpiry): DomainReading;
}
