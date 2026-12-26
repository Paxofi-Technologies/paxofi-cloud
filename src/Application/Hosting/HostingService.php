<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Hosting;

use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\ServiceState;

/** One hosting account of a customer (THREAT-MODEL-HOSTING.md HO-9, HO-31). */
final readonly class HostingService
{
    public function __construct(
        public string $id,
        public string $accountId,
        public string $orderId,
        public int $lineNo,
        public string $domain,
        public string $planId,
        public string $package,
        public BillingCycle $cycle,
        public string $serverId,
        public string $userName,
        public ServiceState $state,
        public bool $simulated,
    ) {
    }
}
