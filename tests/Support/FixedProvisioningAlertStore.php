<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\ProvisioningAlertStore;
use PaxofiCloud\Application\Provisioning\WaitingJobs;

/** Order numbers and waiting-job counts set by the test. */
final class FixedProvisioningAlertStore implements ProvisioningAlertStore
{
    /** @var array<string, string> order id => number */
    public array $numbers = [];
    public WaitingJobs $waiting;
    public int $summaryReads = 0;

    public function __construct()
    {
        $this->waiting = new WaitingJobs(0, 0, null);
    }

    public function orderNumber(string $orderId): ?string
    {
        return $this->numbers[$orderId] ?? null;
    }

    public function waitingJobs(): WaitingJobs
    {
        ++$this->summaryReads;

        return $this->waiting;
    }
}
