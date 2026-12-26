<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/**
 * Lists the domains in our account at one registrar and reads one owner's
 * email (THREAT-MODEL-EXISTING-DOMAINS.md ED-1, ED-6). Reads only. The email
 * is personal data: callers mask it at once and never store or log it (ED-3).
 */
interface RegistrarDomainLister
{
    /** The registrar name as stored on domains, e.g. "domainnameapi". */
    public function provider(): string;

    public function simulated(): bool;

    /** @throws RegistrarListFailed also when the list may be incomplete */
    public function listDomains(): RegistrarDomainList;

    /**
     * The registrant's email, or null when the registrar holds none that is usable.
     *
     * @throws RegistrarListFailed
     */
    public function ownerEmail(string $domain): ?string;
}
