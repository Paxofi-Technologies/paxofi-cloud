<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** Where a domain's visitors go, against the address of its hosting (THREAT-MODEL-HOSTING.md HO-21). */
enum SiteDns: string
{
    case Here = 'here';
    case Elsewhere = 'elsewhere';
    case None = 'none';

    /** @param list<string> $found every A and AAAA address of the domain */
    public static function compare(array $found, string $address): self
    {
        if ($found === []) {
            return self::None;
        }

        // One foreign address is enough to send some visitors away.
        return array_diff($found, [$address]) === [] ? self::Here : self::Elsewhere;
    }
}
