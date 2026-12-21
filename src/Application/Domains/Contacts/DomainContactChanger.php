<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Sets the registrant, admin, tech and billing contacts of a domain we hold
 * at one registrar (THREAT-MODEL-PROVISIONING.md PV-325, PV-328). Setting
 * the same contact twice leaves the domain as it was. The outcome is
 * already classified; registrar text and the contact never leave the adapter.
 */
interface DomainContactChanger
{
    /** The registrar name as stored on domains, e.g. "domainnameapi". */
    public function provider(): string;

    /** True only for the staging simulator. */
    public function simulated(): bool;

    public function changeContacts(string $domain, Registrant $registrant): JobOutcome;
}
