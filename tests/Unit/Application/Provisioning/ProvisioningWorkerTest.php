<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning;

use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\ProvisioningHandler;
use PaxofiCloud\Application\Provisioning\ProvisioningWorker;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Tests\Support\InMemoryProvisioningJobStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-5 to PV-11 / PV-T1, PV-T2, PV-T5, PV-T7, PV-T8. */
final class ProvisioningWorkerTest extends TestCase
{
    private InMemoryProvisioningJobStore $store;
    private MutableClock $clock;
    /** @var list<ClaimedJob> jobs the handler was given, in order */
    private array $seen = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryProvisioningJobStore();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-10T12:00:00Z'));
    }

    /** @param list<JobOutcome|\Throwable> $script */
    private function worker(array $script): ProvisioningWorker
    {
        $this->seen = [];
        $record = function (ClaimedJob $job): void {
            $this->seen[] = $job;
        };
        $handler = new class ($script, $record) implements ProvisioningHandler {
            /**
             * @param list<JobOutcome|\Throwable> $script
             * @param \Closure(ClaimedJob): void $record
             */
            public function __construct(private array $script, private \Closure $record)
            {
            }

            public function kind(): JobKind
            {
                return JobKind::DomainRegister;
            }

            public function run(ClaimedJob $job): JobOutcome
            {
                ($this->record)($job);
                $next = array_shift($this->script) ?? throw new \LogicException('Unexpected run.');
                if ($next instanceof \Throwable) {
                    throw $next;
                }

                return $next;
            }
        };

        return new ProvisioningWorker($this->store, $this->clock, [$handler], static fn (int $min, int $max): int => 0);
    }

    /** @param array<int, string> $lines */
    private function started(string $order = 'o1', array $lines = [1 => 'domain_register']): void
    {
        $this->store->paid($order, $lines);
        $this->store->start($order, $this->clock->now());
    }

    public function testASucceededJobFinishesTheOrderWithItsProviderReference(): void
    {
        $this->started();

        self::assertSame(1, $this->worker([JobOutcome::succeeded('ref-123')])->runOnce());

        self::assertSame(JobState::Succeeded, $this->store->jobs['o1-1']['state']);
        self::assertSame('ref-123', $this->store->jobs['o1-1']['ref']);
        self::assertSame(OrderStatus::Fulfilled, $this->store->orders['o1']['status']);
        self::assertSame(['created', 'claimed', 'succeeded'], array_column($this->store->events, 'event'));
    }

    public function testTransientErrorsRetryWithBackoffAndFailAfterTheLastAttempt(): void
    {
        $this->started();
        $worker = $this->worker(array_fill(0, 6, JobOutcome::retry('rate_limited')));
        $waits = [];
        for ($attempt = 1; $attempt <= 6; $attempt++) {
            self::assertSame(1, $worker->runOnce(), 'attempt ' . $attempt);
            self::assertSame(0, $worker->runOnce(), 'not due yet');
            $next = $this->store->jobs['o1-1']['next'];
            if ($next !== null) {
                $waits[] = $next->getTimestamp() - $this->clock->now()->getTimestamp();
                $this->clock->setTo($next);
            }
        }

        self::assertSame([60, 300, 900, 3600, 14400], $waits);
        self::assertSame(JobState::Failed, $this->store->jobs['o1-1']['state']);
        self::assertSame('rate_limited', $this->store->jobs['o1-1']['code']);
        self::assertSame(OrderStatus::Failed, $this->store->orders['o1']['status']);
    }

    public function testAPermanentFailureFailsAtOnceAndNeedsStaffStaysOpen(): void
    {
        $this->started('o1', [1 => 'domain_register', 2 => 'domain_register']);

        $this->worker([JobOutcome::failed('name_taken'), JobOutcome::needsStaff('balance_low')])->runOnce();

        self::assertSame(JobState::Failed, $this->store->jobs['o1-1']['state']);
        self::assertSame(JobState::NeedsStaff, $this->store->jobs['o1-2']['state']);
        self::assertSame(OrderStatus::Fulfilling, $this->store->orders['o1']['status'], 'needs_staff keeps the order open (PV-11)');
    }

    public function testMixedResultsArePartiallyFulfilled(): void
    {
        $this->started('o1', [1 => 'domain_register', 2 => 'domain_register']);

        $this->worker([JobOutcome::succeeded(), JobOutcome::failed('name_taken')])->runOnce();

        self::assertSame(OrderStatus::PartiallyFulfilled, $this->store->orders['o1']['status']);
    }

    public function testAHandlerExceptionRetriesAsUncertainAndCanNeverBecomeFailed(): void
    {
        $this->started();
        $worker = $this->worker([new \RuntimeException('provider said: secret body'), JobOutcome::failed('name_taken')]);

        $worker->runOnce();
        self::assertSame(JobState::RetryWait, $this->store->jobs['o1-1']['state']);
        self::assertTrue($this->store->jobs['o1-1']['uncertain']);
        self::assertSame('handler_error', $this->store->jobs['o1-1']['code'], 'no exception text is kept (PV-T7)');

        $this->clock->advance('+2 minutes');
        $worker->runOnce();
        self::assertTrue(($this->seen[1] ?? null)?->uncertain, 'the handler is told to check the provider first (PV-7)');
        self::assertSame(JobState::NeedsStaff, $this->store->jobs['o1-1']['state'], 'PV-T8: money may have been spent');
    }

    public function testAnUncertainRetryFromTheHandlerIsKeptAndEndsWithStaff(): void
    {
        // PV-22: a timeout after sending is uncertain without an exception.
        $this->started();
        $worker = $this->worker(array_fill(0, 6, JobOutcome::retryUncertain('transport')));
        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $worker->runOnce();
            self::assertTrue($this->store->jobs['o1-1']['uncertain'], 'attempt ' . $attempt);
            $next = $this->store->jobs['o1-1']['next'];
            if ($next !== null) {
                $this->clock->setTo($next);
            }
        }

        self::assertTrue($this->seen[1]->uncertain, 'the next attempt is told to check first');
        self::assertSame(JobState::NeedsStaff, $this->store->jobs['o1-1']['state'], 'never failed: money may have been spent');
    }

    public function testAKilledWorkersJobIsReclaimedAsUncertainAndRunAgain(): void
    {
        $this->started();
        $claimed = $this->store->claim([JobKind::DomainRegister], $this->clock->now(), ProvisioningWorker::LEASE_SECONDS);
        self::assertNotNull($claimed);
        // The worker dies here. Before the lease runs out nothing else may run the job (PV-T1).
        self::assertSame(0, $this->worker([])->runOnce());

        $this->clock->advance('+11 minutes');
        $this->worker([JobOutcome::succeeded()])->runOnce();

        self::assertTrue(($this->seen[0] ?? null)?->uncertain);
        self::assertSame(2, $this->seen[0]->attempt);
        self::assertSame(JobState::Succeeded, $this->store->jobs['o1-1']['state']);
        self::assertContains('lease_expired', array_column($this->store->events, 'event'));
        self::assertFalse($this->store->finish($claimed, JobState::Failed, 'late', null, false, null, $this->clock->now()), 'the dead worker cannot overwrite the result (PV-T3)');
    }

    public function testOnlyKindsWithAHandlerAreClaimed(): void
    {
        $this->started();

        self::assertSame(0, (new ProvisioningWorker($this->store, $this->clock, []))->runOnce());
        self::assertSame(JobState::Queued, $this->store->jobs['o1-1']['state'], 'PV-10: waits, never failed for lack of code');
    }

    public function testOutcomeCodesAndReferencesAreFixedShapesOnly(): void
    {
        self::assertSame('invalid_code', JobOutcome::retry('Error: <html>')->code);
        self::assertNull(JobOutcome::succeeded('ref with spaces')->providerRef);
        self::assertSame('abc-123.X:9', JobOutcome::succeeded('abc-123.X:9')->providerRef);
    }
}
