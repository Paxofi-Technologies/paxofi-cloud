<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\HostingSalesStore;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDnsAccess;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomains;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainStore;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;

/** The customer's service for domains registered elsewhere, with nothing sold online. */
final class OutsideDomainFixtures
{
    public static function domains(OutsideDomainStore $store, HostingSalesStore $switch, Clock $clock, InMemoryAuditLog $audit, bool $transfersOpen = true): OutsideDomains
    {
        return new OutsideDomains(
            $store,
            new OutsideDnsAccess($switch),
            new ExtensionQuotes([], new InMemoryDomainCostStore(), new InMemoryExtensionSettingsStore(), new InMemoryFxRateStore(), $clock, new FixedOrderLevels()),
            new ScriptedRateLimiter(),
            $clock,
            AuditFixtures::trail($audit),
            ['paxoficloud.com', 'paxofi.cloud'],
            true,
            $transfersOpen,
        );
    }
}
