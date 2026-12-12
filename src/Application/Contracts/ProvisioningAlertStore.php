<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Provisioning\WaitingJobs;

/** What staff alerts read (THREAT-MODEL-PROVISIONING.md PV-43, PV-45): references and counts only. */
interface ProvisioningAlertStore
{
    /** The order's number (PXO-…), or null when there is no such order. */
    public function orderNumber(string $orderId): ?string;

    /** Jobs that wait for staff now. */
    public function waitingJobs(): WaitingJobs;
}
