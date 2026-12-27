<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning;

use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\ProvisioningNoticeStore;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\ProvisioningCustomerNotices;
use PaxofiCloud\Application\Provisioning\ProvisioningHandler;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Application\Provisioning\ProvisioningWorker;
use PaxofiCloud\Application\Provisioning\WaitingJobs;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\FixedProvisioningAlertStore;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryProvisioningJobStore;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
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
    private function worker(array $script, ?ProvisioningStaffAlerts $alerts = null, ?RecordingLogger $logger = null): ProvisioningWorker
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

        return new ProvisioningWorker($this->store, $this->clock, [$handler], static fn (int $min, int $max): int => 0, $alerts, $logger);
    }

    private function alerts(RecordingOutbox $outbox, ?FixedProvisioningAlertStore $numbers = null): ProvisioningStaffAlerts
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(str_repeat('op', 16), 'active', StaffRole::ProvisioningOperator);
        $directory->profiles[str_repeat('op', 16)] = ['email' => 'operator@example.test', 'full_name' => 'Olu Operator'];
        if ($numbers === null) {
            $numbers = new FixedProvisioningAlertStore();
            $numbers->numbers['o1'] = 'PXO-2026-000001';
        }
        $logger = new RecordingLogger();

        return new ProvisioningStaffAlerts($numbers, $directory, $outbox, new InMemoryRedis(), new ScriptedRateLimiter(), new AuditTrail(new InMemoryAuditLog(), $this->clock, $logger), $this->clock, $logger);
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

    /** E-19, M-40: the customer hears once, only about a job that succeeded, even when the email fails. */
    public function testOnlyASucceededJobTellsTheCustomer(): void
    {
        $outcomes = [JobOutcome::retry('rate_limited'), JobOutcome::succeeded('ref-123')];
        $handler = $this->createStub(ProvisioningHandler::class);
        $handler->method('kind')->willReturn(JobKind::DomainRegister);
        $handler->method('run')->willReturnOnConsecutiveCalls(...$outcomes);
        $reads = 0;
        $notices = $this->createStub(ProvisioningNoticeStore::class);
        $notices->method('domain')->willReturnCallback(static function () use (&$reads): never {
            $reads++;
            throw new \RuntimeException('database gone');
        });
        $logger = new RecordingLogger();
        $worker = new ProvisioningWorker($this->store, $this->clock, [$handler], static fn (int $min, int $max): int => 0, customers: new ProvisioningCustomerNotices($notices, new RecordingOutbox(), $logger));
        $this->started();
        $worker->runOnce();
        self::assertSame(0, $reads);
        $this->clock->advance('+1 day');
        $worker->runOnce();
        $worker->runOnce();
        self::assertSame(1, $reads);
        self::assertSame(JobState::Succeeded, $this->store->jobs['o1-1']['state']);
        self::assertSame(['provisioning.customer_notice_failed'], array_column($logger->records, 'message'));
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

    public function testAHandlerExceptionIsLoggedByClassCodeAndPlaceNeverByMessage(): void
    {
        // PV-8, PV-T43: staff can find the cause; the message may hold provider or customer data.
        $this->started();
        $denied = new \PDOException("SQLSTATE[42000]: UPDATE command denied to user 'app' for table 'domains' secret-name.com");
        $denied->errorInfo = ['42000', 1142, 'UPDATE command denied'];
        $logger = new RecordingLogger();
        $this->worker([new \RuntimeException('Query failed for secret-name.com', 0, $denied)], logger: $logger)->runOnce();

        self::assertCount(1, $logger->records);
        $record = $logger->records[0];
        self::assertSame(['error', 'provisioning.handler_error'], [$record['level'], $record['message']]);
        self::assertSame(['o1-1', 'domain_register', 1, \RuntimeException::class, '0', \PDOException::class, '42000', 1142], [
            $record['context']['job'], $record['context']['kind'], $record['context']['attempt'], $record['context']['error'],
            $record['context']['code'], $record['context']['cause'], $record['context']['sqlstate'], $record['context']['driver_code'],
        ]);
        $at = $record['context']['at'];
        self::assertIsString($at);
        self::assertMatchesRegularExpression('/^ProvisioningWorkerTest\.php:\d+$/', $at);
        self::assertStringNotContainsString('secret-name', (string) json_encode($record));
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

    /** PV-41 a, PV-T26: staff hear about a job as soon as it needs them, and only then. */
    public function testAJobThatNeedsStaffAlertsTheOperators(): void
    {
        $this->started('o1', [1 => 'domain_register', 2 => 'domain_register', 3 => 'domain_register']);
        $outbox = new RecordingOutbox();

        $this->worker([JobOutcome::succeeded(), JobOutcome::failed('name_taken'), JobOutcome::needsStaff('loss_hold')], $this->alerts($outbox))->runOnce();

        self::assertCount(1, $outbox->queued, 'succeeded and failed jobs send nothing');
        self::assertSame('operator@example.test', $outbox->queued[0]['to']);
        self::assertSame(['job', 'PXO-2026-000001', 'loss_hold', '0'], [
            $outbox->queued[0]['parameters']['alert'],
            $outbox->queued[0]['parameters']['order'],
            $outbox->queued[0]['parameters']['code'],
            $outbox->queued[0]['parameters']['uncertain'],
        ]);
    }

    public function testAnUncertainJobAtItsLastAttemptAlertsAsUncertain(): void
    {
        $this->started();
        $outbox = new RecordingOutbox();
        $worker = $this->worker([new \RuntimeException('boom'), JobOutcome::failed('name_taken')], $this->alerts($outbox));

        $worker->runOnce();
        self::assertCount(0, $outbox->queued, 'a retry is not an alert');
        $this->clock->advance('+2 minutes');
        $worker->runOnce();

        self::assertSame(JobState::NeedsStaff, $this->store->jobs['o1-1']['state']);
        self::assertSame(['name_taken', '1'], [$outbox->queued[0]['parameters']['code'] ?? null, $outbox->queued[0]['parameters']['uncertain'] ?? null]);
    }

    /** PV-41: a worker whose lease ran out wrote nothing, so it alerts nothing. */
    public function testAWorkerThatLostItsLeaseSendsNoAlert(): void
    {
        $this->started();
        $outbox = new RecordingOutbox();
        $store = $this->store;
        $clock = $this->clock;
        $handler = new class ($store, $clock) implements ProvisioningHandler {
            public function __construct(private InMemoryProvisioningJobStore $store, private MutableClock $clock)
            {
            }

            public function kind(): JobKind
            {
                return JobKind::DomainRegister;
            }

            public function run(ClaimedJob $job): JobOutcome
            {
                $this->clock->advance('+11 minutes');
                $this->store->reclaimExpired($this->clock->now());

                return JobOutcome::needsStaff('loss_hold');
            }
        };

        (new ProvisioningWorker($this->store, $this->clock, [$handler], static fn (int $min, int $max): int => 0, $this->alerts($outbox)))->runOnce();

        self::assertSame(JobState::RetryWait, $this->store->jobs['o1-1']['state']);
        self::assertSame([], $outbox->queued);
    }

    /** PV-7 and PV-41: a lease that runs out on the last attempt sends the job to staff, and staff hear about it. */
    public function testALostLeaseOnTheLastAttemptAlertsAsUncertain(): void
    {
        $this->started();
        $outbox = new RecordingOutbox();
        $this->store->jobs['o1-1']['attempts'] = 5;
        self::assertNotNull($this->store->claim([JobKind::DomainRegister], $this->clock->now(), ProvisioningWorker::LEASE_SECONDS));

        $this->clock->advance('+11 minutes');
        $this->worker([], $this->alerts($outbox))->runOnce();

        self::assertSame(JobState::NeedsStaff, $this->store->jobs['o1-1']['state']);
        self::assertSame(['worker_lost', '1'], [$outbox->queued[0]['parameters']['code'] ?? null, $outbox->queued[0]['parameters']['uncertain'] ?? null]);
    }

    /** PV-46, PV-T29: an alert that cannot be sent changes nothing. */
    public function testAFailingAlertNeverChangesTheJob(): void
    {
        $this->started();
        $outbox = new RecordingOutbox();

        $this->worker([JobOutcome::needsStaff('loss_hold')], $this->alerts($outbox, new FixedProvisioningAlertStore()))->runOnce();

        self::assertSame(JobState::NeedsStaff, $this->store->jobs['o1-1']['state']);
        self::assertSame([], $outbox->queued, 'unknown order number: logged, not sent');
    }

    /** PV-45: each loop asks for the daily summary, even with no handlers. */
    public function testEachPassAsksForTheDailySummary(): void
    {
        $numbers = new FixedProvisioningAlertStore();
        $numbers->waiting = new WaitingJobs(1, 0, new \DateTimeImmutable('2026-12-10T08:00:00Z'));
        $outbox = new RecordingOutbox();

        (new ProvisioningWorker($this->store, $this->clock, [], null, $this->alerts($outbox, $numbers)))->runOnce();

        self::assertSame(1, $numbers->summaryReads);
        self::assertSame(EmailTemplates::ORDER_JOBS_WAITING, $outbox->queued[0]['template'] ?? null);
    }

    /** PV-52, PV-T31, PV-T34: a deferred job keeps its attempt and its uncertain flag, and is due when the breaker may close. */
    public function testADeferredJobKeepsItsAttemptAndItsUncertainFlag(): void
    {
        $this->started();
        $outbox = new RecordingOutbox();
        $worker = $this->worker([new \RuntimeException('reset'), JobOutcome::deferred('circuit_open', 300), JobOutcome::deferred('circuit_open', 300), JobOutcome::succeeded()], $this->alerts($outbox));

        $worker->runOnce();
        self::assertSame([1, true], [$this->store->jobs['o1-1']['attempts'], $this->store->jobs['o1-1']['uncertain']]);

        for ($i = 0; $i < 2; ++$i) {
            $this->clock->setTo($this->store->jobs['o1-1']['next'] ?? throw new \LogicException('not due'));
            $worker->runOnce();
            self::assertSame(JobState::RetryWait, $this->store->jobs['o1-1']['state']);
            self::assertSame(1, $this->store->jobs['o1-1']['attempts'], 'the deferral gave its attempt back');
            self::assertTrue($this->store->jobs['o1-1']['uncertain'], 'still uncertain: it will only look the domain up');
            self::assertEquals($this->clock->now()->modify('+300 seconds'), $this->store->jobs['o1-1']['next']);
            self::assertSame('circuit_open', $this->store->jobs['o1-1']['code']);
        }

        $this->clock->setTo($this->store->jobs['o1-1']['next'] ?? throw new \LogicException('not due'));
        $worker->runOnce();
        self::assertSame(JobState::Succeeded, $this->store->jobs['o1-1']['state']);
        self::assertSame(2, $this->seen[3]->attempt, 'the real call is the second attempt');
        self::assertSame([], $outbox->queued, 'a deferral is not an alert');
    }

    public function testAJobOnItsLastAttemptIsNeverPushedToStaffByADeferral(): void
    {
        $this->started();
        $this->store->jobs['o1-1'] = ['attempts' => 5] + $this->store->jobs['o1-1'];

        $this->worker([JobOutcome::deferred('circuit_open', 60)])->runOnce();

        self::assertSame([JobState::RetryWait, 5], [$this->store->jobs['o1-1']['state'], $this->store->jobs['o1-1']['attempts']]);
    }

    public function testAWaitingJobGivesItsAttemptBackClearsUncertaintyAndWakesLater(): void
    {
        $this->started();
        $outbox = new RecordingOutbox();
        $waits = array_fill(0, 10, JobOutcome::waiting('transfer_pending', 21600));
        $worker = $this->worker([new \RuntimeException('reset'), ...$waits, JobOutcome::failed('transfer_rejected')], $this->alerts($outbox));

        $worker->runOnce();
        self::assertSame([1, true], [$this->store->jobs['o1-1']['attempts'], $this->store->jobs['o1-1']['uncertain']]);

        // PV-266, PV-T133: ten waits use no attempt, so a 7-day transfer never runs out of attempts.
        for ($i = 0; $i < 10; ++$i) {
            $this->clock->setTo($this->store->jobs['o1-1']['next'] ?? throw new \LogicException('not due'));
            $worker->runOnce();
            self::assertSame([JobState::RetryWait, 1, false], [$this->store->jobs['o1-1']['state'], $this->store->jobs['o1-1']['attempts'], $this->store->jobs['o1-1']['uncertain']]);
            self::assertEquals($this->clock->now()->modify('+21600 seconds'), $this->store->jobs['o1-1']['next']);
            self::assertSame('transfer_pending', $this->store->jobs['o1-1']['code']);
        }

        // The registrar confirmed the transfer, so a later rejection is certain and refunded, not sent to staff.
        $this->clock->setTo($this->store->jobs['o1-1']['next'] ?? throw new \LogicException('not due'));
        $worker->runOnce();
        self::assertSame(JobState::Failed, $this->store->jobs['o1-1']['state']);
        self::assertSame([], $outbox->queued);
    }

    public function testAWaitIsBetweenAMinuteAndSixHours(): void
    {
        self::assertSame(60, JobOutcome::waiting('transfer_pending', 1)->deferSeconds);
        self::assertSame(21600, JobOutcome::waiting('transfer_pending', 999_999)->deferSeconds);
        self::assertFalse(JobOutcome::waiting('transfer_pending', 600)->uncertain);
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

    public function testEachPassAlsoRunsDuePrivacyChanges(): void
    {
        $domains = new \PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore();
        $domains->domain('f1000000000000000000000000000001', 'a1000000000000000000000000000001', 'example.com');
        $domains->add(new \PaxofiCloud\Application\Domains\Privacy\NewPrivacyChange('f1000000000000000000000000000001', null, \PaxofiCloud\Domain\Provisioning\WhoisPrivacy::Public, 'customer', 'd1000000000000000000000000000001', null, $this->clock->now(), $this->clock->now()), 5, 86400);
        $changer = new \PaxofiCloud\Tests\Support\ScriptedPrivacyChanger('spaceship', false, [JobOutcome::succeeded()]);
        $privacy = new \PaxofiCloud\Application\Domains\Privacy\DomainPrivacyWorker($domains, $this->clock, [$changer], \PaxofiCloud\Tests\Support\AuditFixtures::trail());

        $ran = (new ProvisioningWorker($this->store, $this->clock, [], privacy: $privacy))->runOnce();

        self::assertSame(1, $ran, 'even with no job handler');
        self::assertCount(1, $changer->calls);
    }
}
