<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

/** One account in a hosting server's own list (THREAT-MODEL-RECONCILIATION.md RC-7). */
final readonly class ListedHostingAccount
{
    public function __construct(public string $userName, public string $domain, public bool $stopped)
    {
    }
}
