<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

/** DOMAIN_DEFAULT_NAMESERVERS (PV-18): empty, or 2 to 4 distinct host names. */
final class NameServers
{
    /** @return list<string>|null the host names, [] for the registrar's default, null when the setting is invalid */
    public static function fromSetting(string $setting): ?array
    {
        $setting = trim($setting);
        if ($setting === '') {
            return [];
        }
        $hosts = array_map(static fn (string $h): string => strtolower(trim($h)), explode(',', $setting));
        if (count($hosts) < 2 || count($hosts) > 4 || count(array_unique($hosts)) !== count($hosts)) {
            return null;
        }
        foreach ($hosts as $host) {
            if (!DomainNames::isValid($host)) {
                return null;
            }
        }

        return $hosts;
    }
}
