<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * A registrar's lock, transfer code and transfer-out status calls for the
 * domains we hold there (THREAT-MODEL-PROVISIONING.md PV-277, PV-278, PV-281,
 * PV-284). Setting a lock to the state it has is harmless, and reading the
 * code or the status changes nothing, so every call may be sent again.
 * Outcomes are already classified; registrar text never leaves the adapter.
 */
interface DomainLocker
{
    /** The registrar name as stored on domains, e.g. "domainnameapi". */
    public function provider(): string;

    /** True only for the staging simulator (PV-171). */
    public function simulated(): bool;

    public function setLock(string $domain, bool $locked): JobOutcome;

    /** PV-278: the code is held only in the returned value; never logged or stored. */
    public function authCode(string $domain): TransferCodeRead;

    public function transferOutStatus(string $domain): TransferOutStatus;
}
