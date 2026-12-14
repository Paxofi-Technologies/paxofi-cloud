<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;

/**
 * Changes the WHOIS privacy of a domain we already hold at one registrar
 * (THREAT-MODEL-PROVISIONING.md PV-118 to PV-120). Setting a level twice gives
 * the same result and costs nothing, so a call may simply be sent again. The
 * outcome is already classified (PV-119); registrar text never leaves the
 * adapter.
 */
interface DomainPrivacyChanger
{
    /** The registrar name as stored on domains, e.g. "spaceship". */
    public function provider(): string;

    /** True only for the staging simulator (PV-126). */
    public function simulated(): bool;

    /**
     * @param ?string $contactEmail the account owner's email, read when the
     *                              change was claimed; only Namecheap uses it,
     *                              as the privacy forwarding address (PV-134)
     */
    public function changePrivacy(string $domain, WhoisPrivacy $privacy, ?string $contactEmail = null): JobOutcome;
}
