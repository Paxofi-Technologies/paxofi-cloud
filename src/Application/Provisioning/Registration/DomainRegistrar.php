<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Registers a domain at one registrar (THREAT-MODEL-PROVISIONING.md PV-15).
 * Both calls return an already classified outcome (PV-21); provider text
 * never leaves the adapter.
 */
interface DomainRegistrar
{
    /** The registrar name as stored on order lines, e.g. "domainnameapi". */
    public function provider(): string;

    /** True only for the staging simulator: its domains are recorded as simulated (PV-16). */
    public function simulated(): bool;

    /** Buy the domain: succeeded (with a reference), failed, retry, uncertain retry or needs_staff. */
    public function register(RegistrationRequest $request): JobOutcome;

    /**
     * Is the domain in our account? succeeded (with a reference) when it is;
     * otherwise an uncertain retry with `registration_unconfirmed`, or needs_staff (PV-20).
     */
    public function find(string $domain): JobOutcome;
}
