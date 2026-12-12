<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Monitoring\CallOutcome;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Application\Monitoring\ServiceCallSummary;

/**
 * Outcomes of real calls to outside services (THREAT-MODEL-SERVICE-STATUS.md
 * SS-2 to SS-4): service, outcome class, HTTP code and time taken only.
 */
interface ServiceCallLog
{
    /** Never throws: a failure to record must not touch the call itself (SS-3). */
    public function record(MonitoredService $service, CallOutcome $outcome, int $httpCode, int $milliseconds, \DateTimeImmutable $at): void;

    public function summary(MonitoredService $service, \DateTimeImmutable $now): ServiceCallSummary;
}
