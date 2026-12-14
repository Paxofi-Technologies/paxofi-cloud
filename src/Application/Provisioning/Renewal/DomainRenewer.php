<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Renewal;

use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Renews a domain at the registrar holding it (THREAT-MODEL-PROVISIONING.md
 * PV-144, PV-145). Both calls return an already classified outcome; provider
 * text never leaves the adapter.
 */
interface DomainRenewer
{
    /** The registrar name as stored on domains and order lines. */
    public function provider(): string;

    /** True only for the staging simulator: its renewals are recorded as simulated (PV-150). */
    public function simulated(): bool;

    /** Renew: succeeded, failed (nothing was renewed), retry, uncertain retry or needs_staff. */
    public function renew(RenewalRequest $request): JobOutcome;

    /**
     * Has this renewal happened? Reads the expiry the registrar holds and
     * applies RenewalRequest::confirmedBy(): succeeded when it has; otherwise
     * an uncertain retry with `renewal_unconfirmed`, or needs_staff (PV-145).
     */
    public function confirm(RenewalRequest $request): JobOutcome;
}
