<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

/**
 * Our branded name servers (ADR-003 rule 2), the same for every customer
 * zone. A domain delegated to any of them must have its zone on our DNS
 * servers first (domain management DM-16), or it would not resolve.
 */
final class OurNameServers
{
    /** Host names without the final dot, as DOMAIN_DEFAULT_NAMESERVERS lists them. */
    public const array HOSTS = ['ns1.paxoficloud.com', 'ns2.paxoficloud.com', 'ns3.paxoficloud.com'];

    /** @param list<string> $hosts lower-case host names, as NameServers::fromSetting() returns them */
    public static function anyIn(array $hosts): bool
    {
        return array_intersect($hosts, self::HOSTS) !== [];
    }
}
