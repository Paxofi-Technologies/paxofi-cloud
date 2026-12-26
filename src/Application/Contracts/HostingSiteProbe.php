<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Domain\Hosting\SiteCertificate;

/** Looks at a customer's domain from outside, as a visitor would (THREAT-MODEL-HOSTING.md HO-20, HO-21). Called by the provider worker only. */
interface HostingSiteProbe
{
    /** @return list<string>|null every A and AAAA address; null when no resolver answered */
    public function addresses(string $domain): ?array;

    /** Connects to our own server's address, never to one the domain's owner chose (HO-37). */
    public function certificate(string $domain, string $address): SiteCertificate;
}
