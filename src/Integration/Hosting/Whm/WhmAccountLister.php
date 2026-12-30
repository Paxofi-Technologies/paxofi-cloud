<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Whm;

use PaxofiCloud\Application\Reconciliation\HostingAccountLister;
use PaxofiCloud\Application\Reconciliation\ListedHostingAccount;
use PaxofiCloud\Domain\Hosting\HostingServer;

/** Every account on a real WHM server, for the nightly comparison (THREAT-MODEL-RECONCILIATION.md RC-7): user name, domain and whether it is stopped, and nothing about its owner. */
final readonly class WhmAccountLister implements HostingAccountLister
{
    public function __construct(private WhmClient $client)
    {
    }

    public function accounts(HostingServer $server): array
    {
        return array_map(
            static fn (array $row): ListedHostingAccount => new ListedHostingAccount(WhmValue::text($row, 'user'), strtolower(WhmValue::text($row, 'domain')), WhmValue::flag($row, 'suspended')),
            WhmValue::rows($this->client->call($server, 'listaccts', ['want' => 'user,domain,suspended']), 'acct'),
        );
    }
}
