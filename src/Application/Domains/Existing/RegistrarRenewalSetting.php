<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/**
 * Turns off a registrar's own automatic renewal for one domain
 * (THREAT-MODEL-EXISTING-DOMAINS.md ED-25). There is no way to turn it on.
 */
interface RegistrarRenewalSetting
{
    /** The registrar name as stored on domains, e.g. "domainnameapi". */
    public function provider(): string;

    public function simulated(): bool;

    /**
     * @return bool true when the registrar, asked again afterwards, says it is off (E-15)
     * @throws RegistrarListFailed|\PaxofiCloud\Application\Registrar\RegistrarWritesDisabled
     */
    public function turnOff(string $domain): bool;
}
