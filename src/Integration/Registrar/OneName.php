<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar;

use PaxofiCloud\Application\Provisioning\Registration\DomainNames;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;

/** What a registrar's own name check has in common (THREAT-MODEL-PROVISIONING.md PV-378 to PV-380): one name, fixed codes. */
final class OneName
{
    /** @param list<string> $domains */
    public static function of(array $domains): string
    {
        if (count($domains) !== 1 || !DomainNames::isValid($domains[0])) {
            throw new \InvalidArgumentException('Ask about exactly one domain name.');
        }

        return $domains[0];
    }

    /**
     * True for a 2xx reply, false when the name or its extension was refused.
     *
     * @throws RegistrarUnavailable unauthorised, rate_limited or provider_error
     */
    public static function answered(int $status): bool
    {
        return match (true) {
            $status >= 200 && $status <= 299 => true,
            in_array($status, [400, 404, 422], true) => false,
            in_array($status, [301, 302, 401, 403], true) => throw new RegistrarUnavailable('unauthorised'),
            $status === 429 => throw new RegistrarUnavailable('rate_limited'),
            default => throw new RegistrarUnavailable('provider_error'),
        };
    }
}
