<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\TransferIn;

use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/**
 * Transfers a domain in to the registrar that took the order
 * (THREAT-MODEL-PROVISIONING.md PV-265 to PV-268). Both calls return an
 * already classified answer; provider text never leaves the adapter, and the
 * transfer code is never logged or returned.
 */
interface DomainTransferrer
{
    /** The registrar name as stored on domains and order lines. */
    public function provider(): string;

    /** True only for the staging simulator: its transfers are recorded as simulated (PV-269). */
    public function simulated(): bool;

    /**
     * Ask the registrar to start the transfer: succeeded (the registrar
     * accepted it), failed (refused before it started; refunded), retry,
     * uncertain retry or needs_staff.
     */
    public function transfer(TransferInRequest $request): JobOutcome;

    /** The transfer's state at the registrar; never sends a transfer (PV-265, PV-266). */
    public function transferStatus(string $domain): TransferInStatus;

    /**
     * PV-301: set the privacy the customer ordered on a domain whose transfer
     * has completed. Null when the transfer call already carried it (PV-264);
     * otherwise the outcome of the privacy call (succeeded, retry, deferred,
     * failed or needs_staff). Setting it again is harmless.
     */
    public function applyPrivacy(string $domain, WhoisPrivacy $privacy): ?JobOutcome;
}
