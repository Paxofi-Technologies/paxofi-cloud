<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

/**
 * Everything a server is told about a new account (THREAT-MODEL-HOSTING.md
 * HO-13, HO-15). There is no password: none is made here, so none can leak.
 */
final readonly class NewHostingAccount
{
    public function __construct(public string $userName, public string $domain, public string $package, public string $contactEmail)
    {
    }
}
