<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\RefundPayoutStore;
use PaxofiCloud\Application\Payments\GatewayRefund;
use PaxofiCloud\Application\Payments\GatewayRefundRefused;
use PaxofiCloud\Application\Payments\GatewayRefundStatus;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\RefundOutcome;
use PaxofiCloud\Application\Payments\RefundPayout;
use PaxofiCloud\Application\Payments\RefundPayouts;
use PaxofiCloud\Application\Payments\RefundStaffNotices;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Payments\RefundDestination;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Domain\Payments\RefundState;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedPaymentGateways;
use PaxofiCloud\Tests\Support\StubRefundStore;
use PHPUnit\Framework\TestCase;

/** Gateway refund payouts (THREAT-MODEL-PAYMENTS.md PY-27 to PY-29, PT-48 to PT-53). Locking and the ledger are in RefundPayoutsIntegrationTest. */
final class RefundPayoutsTest extends TestCase
{
    private const string REFUND = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string TX = '4099260516';

    private InMemoryRefundPayoutStore $store;
    private ScriptedPaymentGateways $gateways;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private MutableClock $clock;
    private RefundPayouts $payouts;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(str_repeat('b', 32), 'active', StaffRole::Billing);
        $directory->profiles[str_repeat('b', 32)] = ['email' => 'billing@paxofi.example', 'full_name' => 'Bola Ade'];
        $notices = new StubRefundStore();
        $this->store = new InMemoryRefundPayoutStore();
        $this->gateways = new ScriptedPaymentGateways();
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-09T10:00:00Z'));
        $logger = new RecordingLogger();
        $this->payouts = new RefundPayouts($this->store, $this->gateways, AuditFixtures::trail($this->audit), $this->clock, $logger, new RefundStaffNotices($notices, $directory, $this->outbox, $logger));
    }

    private static function gatewayRefund(GatewayRefundStatus $status, int $minor = 500_000, ?string $note = null, string $tx = self::TX): GatewayRefund
    {
        return new GatewayRefund('3018284', $status, $tx, new Money($minor, Currency::NGN), $note);
    }

    public function testApprovedRefundsAreSubmittedOnceAndThenFollowed(): void
    {
        $this->store->approved = [self::REFUND];
        $this->gateways->refundAnswer = static fn (): GatewayRefund => self::gatewayRefund(GatewayRefundStatus::Pending);

        self::assertSame(1, $this->payouts->runOnce());

        self::assertCount(1, $this->gateways->refunds);
        self::assertSame(self::TX, $this->gateways->refunds[0]->gatewayTransactionId);
        self::assertSame('3018284', $this->store->payout()->gatewayRefundId);
        self::assertSame('2026-12-09T10:02:00+00:00', $this->store->nextCheckAt?->format(\DATE_ATOM), 'the claim scheduled the first check');
        self::assertSame([AuditEventType::REFUND_SUBMITTED], $this->audit->types());

        // Not yet due: nothing happens, and the refund call is never repeated.
        self::assertSame(0, $this->payouts->runOnce());
        $this->clock->advance('+120 seconds');
        $this->gateways->refundStatusAnswer = static fn (): GatewayRefund => self::gatewayRefund(GatewayRefundStatus::Completed);
        $this->payouts->runOnce();

        self::assertCount(1, $this->gateways->refunds, 'PT-48: one refund call');
        self::assertSame(['3018284'], $this->gateways->statusChecks);
        self::assertSame('completed', $this->store->state);
        self::assertSame([AuditEventType::REFUND_SUBMITTED, AuditEventType::REFUND_COMPLETED], $this->audit->types());
        self::assertSame([], $this->outbox->queued, 'a completed payout emails nobody');
    }

    public function testARefundTheGatewayProcessesAtOnceCompletesAtOnce(): void
    {
        $this->store->approved = [self::REFUND];
        $this->gateways->refundAnswer = static fn (): GatewayRefund => self::gatewayRefund(GatewayRefundStatus::Completed);

        $this->payouts->runOnce();

        self::assertSame('completed', $this->store->state);
    }

    public function testADefiniteNoFailsTheRefundAndBillingIsTold(): void
    {
        $this->store->approved = [self::REFUND];
        $this->gateways->refundAnswer = static fn (): \Throwable => new GatewayRefundRefused();

        $this->payouts->runOnce();

        self::assertSame(['failed', 'gateway_refused'], [$this->store->state, $this->store->failureReason]);
        self::assertSame([AuditEventType::REFUND_SUBMITTED, AuditEventType::REFUND_FAILED], $this->audit->types());
        self::assertSame('payout_failed', $this->outbox->queued[0]['parameters']['event']);
    }

    public function testARefusalKeepsItsFixedReasonAndStatus(): void
    {
        $this->store->approved = [self::REFUND];
        $this->gateways->refundAnswer = static fn (): \Throwable => new GatewayRefundRefused('refused_low_balance', 400);

        $this->payouts->runOnce();

        self::assertSame(['failed', 'refused_low_balance'], [$this->store->state, $this->store->failureReason]);
        $failed = $this->audit->events[1]->details;
        self::assertSame(['refused_low_balance', 400], [$failed['reason'] ?? null, $failed['http_status'] ?? null]);
    }

    public function testAnUnlistedRefusalReasonBecomesTheGeneralOne(): void
    {
        self::assertSame('gateway_refused', (new GatewayRefundRefused('Transaction has been fully reversed'))->reason);
    }

    public function testACredentialProblemMeansNothingWasSent(): void
    {
        $this->store->approved = [self::REFUND];
        $this->gateways->refundAnswer = static fn (): \Throwable => new GatewayUnavailable('unauthorised');

        $this->payouts->runOnce();

        self::assertSame(['failed', 'credential'], [$this->store->state, $this->store->failureReason]);
    }

    public function testAKeyWithoutTheRefundPermissionStopsForStaffWithItsOwnReason(): void
    {
        $this->store->approved = [self::REFUND];
        $this->gateways->refundAnswer = static fn (): \Throwable => new GatewayUnavailable('permission_missing');

        $this->payouts->runOnce();

        self::assertSame(['failed', 'key_permission'], [$this->store->state, $this->store->failureReason], 'RK-9: nothing was sent');
    }

    public function testAnUnknownAnswerIsLookedUpNeverSentAgain(): void
    {
        $this->store->approved = [self::REFUND];
        $this->gateways->refundAnswer = static fn (): \Throwable => new GatewayUnavailable('transport');

        $this->payouts->runOnce();
        self::assertSame('submitted', $this->store->state, 'PT-48: the refund may exist');
        self::assertNull($this->store->payout()->gatewayRefundId);

        $note = 'PaxofiCloud refund ' . self::REFUND;
        $this->gateways->refundsForAnswer = static fn (): array => [
            self::gatewayRefund(GatewayRefundStatus::Pending, 500_000, 'manual refund'),
            new GatewayRefund('3018285', GatewayRefundStatus::Pending, self::TX, new Money(500_000, Currency::NGN), $note),
        ];
        $this->clock->advance('+120 seconds');
        $this->payouts->runOnce();

        self::assertCount(1, $this->gateways->refunds, 'never sent again');
        self::assertSame('3018285', $this->store->payout()->gatewayRefundId, 'found by our note');
        self::assertSame(1, $this->store->payout()->checks);
    }

    public function testALookupThatIsUnsureFindsNothing(): void
    {
        $this->store->submit();
        $note = 'PaxofiCloud refund ' . self::REFUND;
        foreach ([
            null,
            [],
            [self::gatewayRefund(GatewayRefundStatus::Completed, 400_000, $note)],
            [self::gatewayRefund(GatewayRefundStatus::Completed, 500_000, $note), new GatewayRefund('3018285', GatewayRefundStatus::Completed, self::TX, new Money(500_000, Currency::NGN), $note)],
        ] as $answer) {
            $this->gateways->refundsForAnswer = static fn (): ?array => $answer;
            $this->clock->advance('+8 days');
            $this->store->state = 'submitted';
            $this->store->checks = 0;
            $this->payouts->runOnce();
            self::assertNull($this->store->payout()->gatewayRefundId);
            self::assertSame('submitted', $this->store->state);
        }
        self::assertSame([], $this->gateways->refunds);
    }

    public function testAMismatchedAnswerIsNeverPosted(): void
    {
        $this->store->approved = [self::REFUND];
        $this->gateways->refundAnswer = static fn (): GatewayRefund => self::gatewayRefund(GatewayRefundStatus::Completed, 400_000);

        $this->payouts->runOnce();

        self::assertSame(['failed', 'gateway_mismatch'], [$this->store->state, $this->store->failureReason]);
        self::assertSame(0, $this->store->completions);

        $this->setUp();
        $this->store->approved = [self::REFUND];
        $this->gateways->refundAnswer = static fn (): GatewayRefund => self::gatewayRefund(GatewayRefundStatus::Completed, 500_000, null, '1');
        $this->payouts->runOnce();
        self::assertSame('gateway_mismatch', $this->store->failureReason, 'another transaction');
    }

    /** PS-2. */
    public function testARefundWithNoFinalAnswerIsHeldForThirtyDaysThenWaitsForStaff(): void
    {
        $this->store->submit('3018284');
        $this->gateways->refundStatusAnswer = static fn (): GatewayRefund => self::gatewayRefund(GatewayRefundStatus::Pending);
        $submitted = new \DateTimeImmutable('2026-12-09T10:00:00Z');
        $expected = [600, 3600, 21_600, 86_400, 259_200, 604_800];
        for ($day = 8; $day <= 30; ++$day) {
            $expected[] = $day * 86_400;
        }

        $seen = [];
        foreach ($expected as $i => $seconds) {
            $this->clock->setTo($this->store->nextCheckAt ?? throw new \LogicException());
            $this->payouts->runOnce();
            $seen[] = ($this->store->nextCheckAt ?? throw new \LogicException())->getTimestamp() - $submitted->getTimestamp();
            if ($i === 5) {
                self::assertSame([], $this->outbox->queued, 'nobody is told before day 7');
            }
        }
        self::assertSame($expected, $seen);
        self::assertSame(['payout_unanswered'], array_column(array_column($this->outbox->queued, 'parameters'), 'event'), 'once, at day 7');

        $this->clock->setTo($this->store->nextCheckAt ?? throw new \LogicException());
        $this->payouts->runOnce();

        self::assertSame(['submitted', null, null], [$this->store->state, $this->store->failureReason, $this->store->nextCheckAt], 'still held back');
        self::assertCount(30, $this->gateways->statusChecks, 'bounded');
        self::assertSame(['payout_unanswered', 'payout_needs_decision'], array_column(array_column($this->outbox->queued, 'parameters'), 'event'));
        self::assertSame([AuditEventType::REFUND_UNANSWERED, AuditEventType::REFUND_CHECKS_ENDED], $this->audit->types());

        // A webhook brings one more check; no answer changes nothing and tells nobody again.
        $this->store->nextCheckAt = $this->clock->now();
        $this->payouts->runOnce();
        self::assertNull($this->store->nextCheckAt);
        self::assertCount(2, $this->outbox->queued);
        $this->store->nextCheckAt = $this->clock->now();
        $this->gateways->refundStatusAnswer = static fn (): GatewayRefund => self::gatewayRefund(GatewayRefundStatus::Completed);
        $this->payouts->runOnce();
        self::assertSame('completed', $this->store->state, 'a late answer is still booked');
    }

    /** PS-2: a reopened refund was submitted long ago; a gateway that does not answer is not asked in a loop. */
    public function testAnOldSubmissionIsNotCheckedInALoop(): void
    {
        $this->store->submit('3018284');
        $this->gateways->refundStatusAnswer = static fn (): \Throwable => new GatewayUnavailable('transport');
        $this->clock->setTo(new \DateTimeImmutable('2027-03-01T10:00:00Z'));

        self::assertSame(1, $this->payouts->runOnce());
        self::assertSame(0, $this->payouts->runOnce());
        self::assertSame('2027-03-01T10:02:00+00:00', $this->store->nextCheckAt?->format(\DATE_ATOM));
    }

    public function testAGatewayFailureFailsTheRefund(): void
    {
        $this->store->submit('3018284');
        $this->gateways->refundStatusAnswer = static fn (): GatewayRefund => self::gatewayRefund(GatewayRefundStatus::Failed);
        $this->clock->advance('+120 seconds');

        $this->payouts->runOnce();

        self::assertSame(['failed', 'gateway_failed'], [$this->store->state, $this->store->failureReason]);
    }

    public function testAnUnavailableGatewayWaitsForTheNextCheck(): void
    {
        $this->store->submit('3018284');
        $this->gateways->refundStatusAnswer = static fn (): \Throwable => new GatewayUnavailable('provider_error');
        $this->clock->advance('+120 seconds');

        $this->payouts->runOnce();

        self::assertSame('submitted', $this->store->state);
        self::assertSame(1, $this->store->checks);
    }

    public function testARefundAnotherWorkerTookIsLeftAlone(): void
    {
        $this->store->approved = [self::REFUND];
        $this->store->claimable = false;

        $this->payouts->runOnce();

        self::assertSame([], $this->gateways->refunds);
        self::assertSame([], $this->audit->types());
    }
}

/** One refund, in memory, with the same state rules as the MySQL store. */
final class InMemoryRefundPayoutStore implements RefundPayoutStore
{
    /** @var list<string> */
    public array $approved = [];
    public bool $claimable = true;
    public string $state = 'approved';
    public ?string $gatewayRefundId = null;
    public int $checks = 0;
    public ?\DateTimeImmutable $nextCheckAt = null;
    public ?string $failureReason = null;
    public int $completions = 0;
    private bool $checksEnded = false;
    private \DateTimeImmutable $submittedAt;

    public function __construct()
    {
        $this->submittedAt = new \DateTimeImmutable('2026-12-09T10:00:00Z');
    }

    public function submit(?string $gatewayRefundId = null): void
    {
        $this->state = 'submitted';
        $this->gatewayRefundId = $gatewayRefundId;
        $this->nextCheckAt = $this->submittedAt->modify('+120 seconds');
    }

    public function payout(): RefundPayout
    {
        return new RefundPayout('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', str_repeat('b', 32), str_repeat('c', 32), Gateway::Paystack, PaymentReference::fromString('PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6W'), '4099260516', new Money(500_000, Currency::NGN), $this->gatewayRefundId, $this->checks, $this->submittedAt);
    }

    public function dueForSubmission(int $limit): array
    {
        $due = $this->state === 'approved' ? $this->approved : [];
        $this->approved = [];

        return $due;
    }

    public function claim(string $refundId, \DateTimeImmutable $now, \DateTimeImmutable $firstCheckAt): ?RefundPayout
    {
        if (!$this->claimable || $this->state !== 'approved') {
            return null;
        }
        $this->state = 'submitted';
        $this->submittedAt = $now;
        $this->nextCheckAt = $firstCheckAt;

        return $this->payout();
    }

    public function recordGatewayId(string $refundId, string $gatewayRefundId): void
    {
        $this->gatewayRefundId ??= $gatewayRefundId;
    }

    public function dueForCheck(\DateTimeImmutable $now, int $limit): array
    {
        return $this->state === 'submitted' && $this->nextCheckAt !== null && $this->nextCheckAt <= $now ? [$this->payout()] : [];
    }

    public function reschedule(string $refundId, int $checksDone, \DateTimeImmutable $nextCheckAt): ?RefundOutcome
    {
        if ($this->state !== 'submitted') {
            return null;
        }
        $this->checks = $checksDone;
        $this->nextCheckAt = $nextCheckAt;

        return $this->outcome(RefundState::Submitted);
    }

    public function endChecks(string $refundId, \DateTimeImmutable $now): ?RefundOutcome
    {
        $first = !$this->checksEnded;
        $this->checksEnded = true;
        $this->checks = 30;
        $this->nextCheckAt = null;

        return $first ? $this->outcome(RefundState::Submitted) : null;
    }

    public function complete(string $refundId, \DateTimeImmutable $now): ?RefundOutcome
    {
        if ($this->state !== 'submitted') {
            return null;
        }
        $this->state = 'completed';
        ++$this->completions;

        return $this->outcome(RefundState::Completed);
    }

    public function fail(string $refundId, string $reason, \DateTimeImmutable $now): ?RefundOutcome
    {
        if (!in_array($this->state, ['approved', 'submitted'], true)) {
            return null;
        }
        $this->state = 'failed';
        $this->failureReason = $reason;
        $this->nextCheckAt = null;

        return $this->outcome(RefundState::Failed);
    }

    private function outcome(RefundState $state): RefundOutcome
    {
        return new RefundOutcome('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', str_repeat('b', 32), $state, false, new Money(500_000, Currency::NGN), RefundDestination::Gateway, RefundReason::CustomerRequest, str_repeat('b', 32), null, null, false, false);
    }
}
