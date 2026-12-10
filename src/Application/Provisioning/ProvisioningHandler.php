<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;

/**
 * Delivers one kind of job at a provider (THREAT-MODEL-PROVISIONING.md PV-8).
 * It must be safe to run again: when the job is uncertain it checks the
 * provider's state before acting. It reads what it needs from the order line
 * itself and returns only a fixed outcome code.
 */
interface ProvisioningHandler
{
    public function kind(): JobKind;

    public function run(ClaimedJob $job): JobOutcome;
}
