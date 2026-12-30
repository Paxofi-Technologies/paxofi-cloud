<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Reconciliation;

use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Domain\Hosting\HostingServer;

/** Every account on one hosting server. Reads only (THREAT-MODEL-RECONCILIATION.md RC-1, RC-7). */
interface HostingAccountLister
{
    /**
     * @return list<ListedHostingAccount>
     * @throws HostingServerUnreadable
     */
    public function accounts(HostingServer $server): array;
}
