<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Monitoring;

use PaxofiCloud\Application\Contracts\ServiceReachability;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Application\Monitoring\ReachResult;
use PaxofiCloud\Application\Monitoring\ServiceCheckWorker;
use PaxofiCloud\Application\Monitoring\ServiceStatus;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PHPUnit\Framework\TestCase;

/** The provider worker's side of Check now (THREAT-MODEL-SERVICE-STATUS.md SS-7; SS-T3, SS-T4). */
final class ServiceCheckWorkerTest extends TestCase
{
    private const int NOW = 1_797_084_000;

    private InMemoryRedis $redis;
    /** @var \ArrayObject<int, string> */
    private \ArrayObject $reached;

    protected function setUp(): void
    {
        $this->redis = new InMemoryRedis();
        $this->reached = new \ArrayObject();
    }

    /** @param list<string> $pending */
    private function startRun(array $pending, int $started = self::NOW): void
    {
        $this->redis->set(ServiceStatus::RUN, json_encode(['id' => 'aaaaaaaaaaaaaaaa', 'started' => $started, 'pending' => $pending, 'results' => []], JSON_THROW_ON_ERROR));
    }

    /** @param array<string, string> $hosts */
    private function worker(array $hosts): ServiceCheckWorker
    {
        $reachability = new class ($this->reached) implements ServiceReachability {
            /** @param \ArrayObject<int, string> $reached */
            public function __construct(private \ArrayObject $reached)
            {
            }

            public function reach(string $host): ReachResult
            {
                $this->reached[] = $host;

                return $host === 'down.example.com' ? new ReachResult(false, 'connect', 3000) : new ReachResult(true, null, 42);
            }
        };

        return new ServiceCheckWorker($this->redis, $reachability, new FixedClock(new \DateTimeImmutable('@' . (self::NOW + 5))), $hosts);
    }

    public function testThreeServicesALoopOnlyTheirFixedHostsAndNotSetUpWithoutOne(): void
    {
        $this->startRun(['paystack', 'brevo', 'go54', 'resend']);
        $worker = $this->worker(['paystack' => 'api.paystack.example', 'brevo' => 'down.example.com']);

        self::assertSame(3, $worker->runOnce());

        self::assertSame(['api.paystack.example', 'down.example.com'], $this->reached->getArrayCopy());
        $run = ServiceStatus::run($this->redis);
        self::assertNotNull($run);
        self::assertSame(['resend'], $run['pending']);
        self::assertSame(['reachable' => true, 'reason' => null, 'ms' => 42, 'at' => self::NOW + 5], $run['results']['paystack']);
        self::assertSame('connect', $run['results']['brevo']['reason']);
        self::assertSame('not_set_up', $run['results']['go54']['reason']);

        self::assertSame(1, $worker->runOnce());
        self::assertSame(0, $worker->runOnce());
        $run = ServiceStatus::run($this->redis);
        self::assertNotNull($run);
        self::assertSame([], $run['pending']);
        self::assertCount(4, $run['results']);
    }

    public function testNothingRunsWithoutARunOrForAnAbandonedOne(): void
    {
        self::assertSame(0, $this->worker([])->runOnce());

        $this->startRun([MonitoredService::Paystack->value], self::NOW - ServiceStatus::STALE_SECONDS);
        self::assertSame(0, $this->worker(['paystack' => 'api.paystack.example'])->runOnce());
        self::assertSame([], $this->reached->getArrayCopy());
    }
}
