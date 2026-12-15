<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

use PaxofiCloud\Application\Provisioning\Registration\DomainNames;

/**
 * The host list a customer may ask for (THREAT-MODEL-PROVISIONING.md PV-165,
 * PV-167): 2 to 4 distinct, lower-case LDH or punycode host names, none of
 * them the domain itself or under it (that needs glue records, not offered).
 */
final class NameServerHosts
{
    public const int MIN = 2;
    public const int MAX = 4;
    /** PV-165, PV-203, PV-211: registrars whose name server call is built (every production registrar); their simulated domains go to the staging simulator. */
    public const array REGISTRARS = ['domainnameapi', 'dynadot', 'spaceship', 'namecheap', 'go54'];
    public const string UNAVAILABLE = 'nameservers_unavailable';

    /**
     * @return list<string> the checked hosts, in the order given
     * @throws DomainNameServersRefused
     */
    public static function parse(mixed $value, string $domain): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) < self::MIN || count($value) > self::MAX) {
            throw new DomainNameServersRefused(DomainNameServersRefused::INVALID);
        }
        $hosts = [];
        foreach ($value as $host) {
            if (!is_string($host)) {
                throw new DomainNameServersRefused(DomainNameServersRefused::INVALID);
            }
            $host = strtolower(trim($host));
            // DomainNames::isValid also refuses IP addresses: an all-digit last label is never a host name here.
            if (!DomainNames::isValid($host) || str_contains($host, "\n") || in_array($host, $hosts, true)) {
                throw new DomainNameServersRefused(DomainNameServersRefused::INVALID);
            }
            if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                throw new DomainNameServersRefused(DomainNameServersRefused::NEEDS_GLUE);
            }
            $hosts[] = $host;
        }

        return $hosts;
    }

    /** Null when a change is offered for this registrar (PV-165). */
    public static function unchangeableReason(string $registrar): ?string
    {
        return in_array($registrar, self::REGISTRARS, true) ? null : self::UNAVAILABLE;
    }

    /** @param list<string> $hosts */
    public static function join(array $hosts): string
    {
        return implode(',', $hosts);
    }

    /** @return list<string> */
    public static function split(string $stored): array
    {
        return $stored === '' ? [] : explode(',', $stored);
    }

    /**
     * PV-167: the same hosts in any order are the same list.
     *
     * @param list<string> $a
     * @param list<string> $b
     */
    public static function same(array $a, array $b): bool
    {
        sort($a);
        sort($b);

        return $a === $b;
    }
}
