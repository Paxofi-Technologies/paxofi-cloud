<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Points a domain we already hold at one registrar at other name servers
 * (THREAT-MODEL-PROVISIONING.md PV-170 to PV-172). Setting the same list
 * twice is harmless, so a call may simply be sent again. The outcome is
 * already classified; registrar text never leaves the adapter.
 */
interface DomainNameServerChanger
{
    /** The registrar name as stored on domains, e.g. "domainnameapi". */
    public function provider(): string;

    /** True only for the staging simulator (PV-171). */
    public function simulated(): bool;

    /** @param list<string> $hosts 2 to 4 checked, lower-case host names (PV-167) */
    public function changeNameServers(string $domain, array $hosts): JobOutcome;
}
