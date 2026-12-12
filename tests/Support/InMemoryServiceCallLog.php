<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Contracts\ServiceCallLog;
use PaxofiCloud\Application\Monitoring\CallOutcome;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Application\Monitoring\ServiceCallSummary;

/** Records calls in memory; summaries are set by the test. */
final class InMemoryServiceCallLog implements ServiceCallLog
{
    /** @var list<array{service: MonitoredService, outcome: CallOutcome, code: int, ms: int}> */
    public array $records = [];
    /** @var array<string, ServiceCallSummary> */
    public array $summaries = [];
    public bool $fail = false;

    public function record(MonitoredService $service, CallOutcome $outcome, int $httpCode, int $milliseconds, \DateTimeImmutable $at): void
    {
        if ($this->fail) {
            throw new \RuntimeException('redis gone');
        }
        $this->records[] = ['service' => $service, 'outcome' => $outcome, 'code' => $httpCode, 'ms' => $milliseconds];
    }

    public function summary(MonitoredService $service, \DateTimeImmutable $now): ServiceCallSummary
    {
        return $this->summaries[$service->value] ?? new ServiceCallSummary();
    }
}
