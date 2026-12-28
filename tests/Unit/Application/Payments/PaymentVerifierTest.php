<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Payments\PayableInvoice;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Payments\PaymentNotices;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\PaymentVerifier;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Orders\InvoiceStatus;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryPaymentAttemptStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedPaymentGateways;
use PHPUnit\Framework\TestCase;

/**
 * THREAT-MODEL-PAYMENTS.md PY-8, PY-9, PY-11, PY-12; PT-03, PT-04, PT-06,
 * PT-07, PT-21; SRS PAY-006, PAY-007. Test amounts only.
 */
final class PaymentVerifierTest extends TestCase
{
    private const string ACCOUNT = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string IDENTITY = '11111111111111111111111111111111';
    private const string ORDER = 'cccccccccccccccccccccccccccccccc';
    private const string INVOICE = 'dddddddddddddddddddddddddddddddd';
    private const string ATTEMPT = 'ffffffffffffffffffffffffffffffff';
    private const string SECOND = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

    private InMemoryPaymentAttemptStore $attempts;
    private ScriptedPaymentGateways $gateways;
    private InMemoryAuditLog $audit;
    private RecordingLogger $logger;
    private MutableClock $clock;
    private \DateTimeImmutable $created;
    private RecordingOutbox $outbox;
    private InMemoryStaffDirectory $staff;

    protected function setUp(): void
    {
        $this->attempts = new InMemoryPaymentAttemptStore();
        $this->attempts->addInvoice(self::ACCOUNT, self::ORDER, new PayableInvoice(self::INVOICE, 'PXC-2026-000042', InvoiceStatus::Unpaid, Money::of(1_234_500, 'NGN'), new \DateTimeImmutable('2026-11-03T10:00:00Z')));
        $this->gateways = new ScriptedPaymentGateways();
        $this->audit = new InMemoryAuditLog();
        $this->logger = new RecordingLogger();
        $this->created = new \DateTimeImmutable('2026-10-31T10:00:00Z');
        $this->clock = new MutableClock($this->created);
        $this->outbox = new RecordingOutbox();
        $this->staff = new InMemoryStaffDirectory();
        $this->staff->add('b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0', 'active', StaffRole::Billing);
        $this->staff->profiles['b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0'] = ['email' => 'billing@paxofi.com', 'full_name' => 'Bola Billing'];
        $this->pending(self::ATTEMPT);
        $this->clock->advance('+2 minutes');
    }

    private function pending(string $id, Gateway $gateway = Gateway::Paystack): void
    {
        $this->attempts->create(new NewPaymentAttempt(
            $id, PaymentReference::generate($this->created), self::ACCOUNT, self::INVOICE, self::IDENTITY, $gateway,
            Money::of(1_234_500, 'NGN'), 'pay-key-' . substr($id, 0, 12), str_repeat('0', 64), $this->created,
        ));
        $this->attempts->markCheckoutReady($id, 'https://checkout.paystack.com/x', $this->created, $this->created->modify('+120 seconds'));
        $this->attempts->notices[$id] = ['invoice_number' => 'PXC-2026-000042', 'fee_minor' => 0, 'owner_email' => 'ada@example.ng', 'owner_name' => 'Ada Obi'];
    }

    private function verifier(): PaymentVerifier
    {
        return new PaymentVerifier(
            $this->attempts,
            $this->gateways,
            AuditFixtures::trail($this->audit),
            $this->clock,
            $this->logger,
            new PaymentNotices($this->attempts, $this->staff, $this->outbox, $this->logger),
        );
    }

    private function answer(PaymentOutcome $outcome, ?Money $amount = null, ?Money $fee = null): void
    {
        $this->gateways->verifyAnswer = static fn (PaymentReference $r): GatewayVerification => new GatewayVerification(
            $r,
            $outcome,
            $amount,
            $outcome === PaymentOutcome::Succeeded ? '4099260516' : null,
            new \DateTimeImmutable('2026-10-31T10:01:30Z'),
            $fee,
        );
    }

    private function state(string $id = self::ATTEMPT): string
    {
        return $this->attempts->attempts[$id]['state'];
    }

    private function invoiceStatus(): InvoiceStatus
    {
        return $this->attempts->invoices[self::ORDER]['invoice']->status;
    }

    public function testAConfirmedPaymentOfTheExactAmountMarksTheInvoicePaid(): void
    {
        $this->answer(PaymentOutcome::Succeeded, Money::of(1_234_500, 'NGN'), Money::of(18_518, 'NGN'));

        self::assertSame(1, $this->verifier()->runOnce());

        self::assertSame('succeeded', $this->state());
        self::assertSame(InvoiceStatus::Paid, $this->invoiceStatus());
        self::assertSame([
            ['kind' => 'payment', 'payment' => self::ATTEMPT, 'minor' => 1_234_500, 'currency' => 'NGN'],
            ['kind' => 'gateway_fee', 'payment' => self::ATTEMPT, 'minor' => 18_518, 'currency' => 'NGN'],
        ], $this->attempts->postings);
        self::assertSame([AuditEventType::PAYMENT_SUCCEEDED], $this->audit->types());
        self::assertSame([['ada@example.ng', EmailTemplates::PAYMENT_RECEIVED]], array_map(static fn (array $q): array => [$q['to'], $q['template']], $this->outbox->queued), 'E-19: one receipt, and nothing for Billing');
        self::assertSame(0, $this->verifier()->runOnce());
        self::assertCount(1, $this->outbox->queued);
    }

    public function testASettledAttemptIsNeitherCheckedNorPostedAgain(): void
    {
        $this->answer(PaymentOutcome::Succeeded, Money::of(1_234_500, 'NGN'));
        $this->verifier()->runOnce();

        $this->clock->advance('+1 hour');
        self::assertSame(0, $this->verifier()->runOnce());
        self::assertCount(1, $this->attempts->postings);
        self::assertCount(1, $this->gateways->verified);
    }

    public function testLessThanTheInvoiceIsAMismatchAndTheInvoiceStaysUnpaid(): void
    {
        $this->answer(PaymentOutcome::Succeeded, Money::of(1_234_499, 'NGN'));

        $this->verifier()->runOnce();

        self::assertSame('amount_mismatch', $this->state());
        self::assertSame(InvoiceStatus::Unpaid, $this->invoiceStatus(), 'PT-03');
        self::assertSame([['kind' => 'unallocated', 'payment' => self::ATTEMPT, 'minor' => 1_234_499, 'currency' => 'NGN']], $this->attempts->postings);
        self::assertSame([AuditEventType::PAYMENT_AMOUNT_MISMATCH], $this->audit->types());
        self::assertSame(1_234_499, $this->audit->events[0]->details['paid_minor']);
        self::assertSame(
            [['ada@example.ng', EmailTemplates::PAYMENT_AMOUNT_MISMATCH], ['billing@paxofi.com', EmailTemplates::BILLING_PAYMENT_REVIEW]],
            array_map(static fn (array $q): array => [$q['to'], $q['template']], $this->outbox->queued),
        );
        self::assertSame('1234499', $this->outbox->queued[0]['parameters']['paid_minor']);
        self::assertSame('1234500', $this->outbox->queued[0]['parameters']['expected_minor']);
        self::assertSame('mismatch', $this->outbox->queued[1]['parameters']['kind']);
    }

    public function testTheSameNumberInAnotherCurrencyIsAMismatch(): void
    {
        $this->answer(PaymentOutcome::Succeeded, Money::of(1_234_500, 'USD'));

        $this->verifier()->runOnce();

        self::assertSame('amount_mismatch', $this->state());
        self::assertSame(InvoiceStatus::Unpaid, $this->invoiceStatus(), 'PT-04');
        self::assertSame('usd', $this->audit->events[0]->details['paid_currency']);
    }

    public function testASecondPaymentForAPaidInvoiceGoesToTheCustomersCredit(): void
    {
        $this->pending(self::SECOND, Gateway::Flutterwave);
        $this->answer(PaymentOutcome::Succeeded, Money::of(1_234_500, 'NGN'));

        self::assertSame(2, $this->verifier()->runOnce());

        self::assertSame('succeeded', $this->state(self::ATTEMPT));
        self::assertSame('succeeded', $this->state(self::SECOND));
        self::assertSame(['payment', 'overpayment'], array_column($this->attempts->postings, 'kind'), 'PT-07: never paid twice');
        self::assertSame([AuditEventType::PAYMENT_SUCCEEDED, AuditEventType::PAYMENT_CREDITED], $this->audit->types());
        self::assertSame(
            [['ada@example.ng', EmailTemplates::PAYMENT_RECEIVED], ['ada@example.ng', EmailTemplates::PAYMENT_CREDITED], ['billing@paxofi.com', EmailTemplates::BILLING_PAYMENT_REVIEW]],
            array_map(static fn (array $q): array => [$q['to'], $q['template']], $this->outbox->queued),
            'E-19 for the first payment; PY-12: the customer and Billing are told about the second, once',
        );
        self::assertSame('Ada Obi', $this->outbox->queued[1]['parameters']['name']);
        self::assertSame('flutterwave', $this->outbox->queued[2]['parameters']['gateway']);

        $this->clock->advance('+1 day');
        $this->verifier()->runOnce();
        self::assertCount(3, $this->outbox->queued);
    }

    public function testAnOpenPaymentIsCheckedAgainOnTheSchedule(): void
    {
        $this->answer(PaymentOutcome::Pending);

        $this->verifier()->runOnce();

        self::assertSame('pending', $this->state());
        self::assertSame(1, $this->attempts->attempts[self::ATTEMPT]['checks']);
        self::assertEquals($this->created->modify('+600 seconds'), $this->attempts->attempts[self::ATTEMPT]['next']);
        self::assertSame(0, $this->verifier()->runOnce(), 'not due again until 10 minutes after creation');
        self::assertSame([], $this->attempts->postings);
    }

    public function testAGatewayThatCannotAnswerMakesTheAttemptUnknownAndKeepsChecking(): void
    {
        $this->gateways->verifyAnswer = static fn (): \Throwable => new GatewayUnavailable('transport');

        $this->verifier()->runOnce();

        self::assertSame('unknown', $this->state());
        self::assertSame(InvoiceStatus::Unpaid, $this->invoiceStatus(), 'PT-21');

        $this->clock->advance('+8 minutes');
        $this->answer(PaymentOutcome::Succeeded, Money::of(1_234_500, 'NGN'));
        $this->verifier()->runOnce();
        self::assertSame('succeeded', $this->state());
    }

    public function testAFailedAnswerWaitsForTheLastCheckBeforeClosing(): void
    {
        $this->answer(PaymentOutcome::Failed);
        $seen = [];
        foreach (PaymentVerifier::SCHEDULE_SECONDS as $offset) {
            $this->clock->setTo($this->created->modify('+' . $offset . ' seconds'));
            $this->verifier()->runOnce();
            $seen[] = $this->state();
        }

        self::assertSame(['pending', 'pending', 'pending', 'pending', 'failed'], $seen);
        self::assertSame([AuditEventType::PAYMENT_FAILED], $this->audit->types());
        self::assertNull($this->attempts->attempts[self::ATTEMPT]['next']);
    }

    public function testNoAnswerAfterADayIsAbandoned(): void
    {
        $this->answer(PaymentOutcome::Abandoned);
        foreach (PaymentVerifier::SCHEDULE_SECONDS as $offset) {
            $this->clock->setTo($this->created->modify('+' . $offset . ' seconds'));
            $this->verifier()->runOnce();
        }

        self::assertSame('abandoned', $this->state());
        self::assertSame([AuditEventType::PAYMENT_ABANDONED], $this->audit->types());
        self::assertCount(5, $this->gateways->verified, 'bounded: exactly five checks');
    }

    /**
     * Runs `$times` checks, each when it is due, and returns the state after each.
     *
     * @return list<string>
     */
    private function runDue(int $times): array
    {
        $seen = [];
        for ($i = 0; $i < $times; ++$i) {
            $this->clock->setTo($this->attempts->attempts[self::ATTEMPT]['next'] ?? throw new \LogicException('Nothing is due.'));
            $this->verifier()->runOnce();
            $seen[] = $this->state();
        }

        return $seen;
    }

    /** @return list<string> */
    private function billingKinds(): array
    {
        return array_map(static fn (array $q): string => $q['to'] . ' ' . ($q['parameters']['kind'] ?? ''), $this->outbox->queued);
    }

    /** PS-1. */
    public function testAGatewayThatNeverAnswersIsAskedForSevenMoreDaysAndBillingHearsTwice(): void
    {
        $this->gateways->verifyAnswer = static fn (): \Throwable => new GatewayUnavailable('transport');

        self::assertSame(array_fill(0, 4, 'unknown'), $this->runDue(4));
        self::assertSame([], $this->billingKinds(), 'nobody is told before the last scheduled check');
        self::assertSame(['unknown'], $this->runDue(1));
        self::assertSame(['billing@paxofi.com unanswered'], $this->billingKinds(), 'Billing only: we do not know whether the customer paid');
        self::assertSame([AuditEventType::PAYMENT_UNANSWERED], $this->audit->types());
        self::assertEquals($this->created->modify('+2 days'), $this->attempts->attempts[self::ATTEMPT]['next']);

        self::assertSame(array_fill(0, 6, 'unknown'), $this->runDue(6));
        self::assertCount(1, $this->outbox->queued, 'one email, not one a day');
        self::assertSame(['abandoned'], $this->runDue(1));
        self::assertEquals($this->created->modify('+8 days'), $this->clock->now());
        self::assertSame(['billing@paxofi.com unanswered', 'billing@paxofi.com unanswered_closed'], $this->billingKinds());
        self::assertSame([AuditEventType::PAYMENT_UNANSWERED, AuditEventType::PAYMENT_ABANDONED], $this->audit->types());
        self::assertCount(12, $this->gateways->verified, 'bounded');
    }

    /** PS-1. */
    public function testAnAnswerInTheExtraDaysSettlesThePayment(): void
    {
        $this->gateways->verifyAnswer = static fn (): \Throwable => new GatewayUnavailable('transport');
        $this->runDue(6);
        $this->answer(PaymentOutcome::Succeeded, Money::of(1_234_500, 'NGN'));
        self::assertSame(['succeeded'], $this->runDue(1));

        $this->setUp();
        $this->gateways->verifyAnswer = static fn (): \Throwable => new GatewayUnavailable('transport');
        $this->runDue(6);
        $this->answer(PaymentOutcome::NotFound);
        self::assertSame(['abandoned'], $this->runDue(1), 'the gateway answered: closed at once');
        self::assertCount(1, $this->outbox->queued, 'no second email');
    }

    /** PS-1: the customer's page cannot use up the daily checks. */
    public function testTheCustomerCannotBringTheExtraChecksForward(): void
    {
        $this->gateways->verifyAnswer = static fn (): \Throwable => new GatewayUnavailable('transport');
        $this->runDue(5);

        self::assertFalse($this->attempts->checkNow(self::ACCOUNT, self::ATTEMPT, $this->clock->now()));
    }

    public function testAnAnswerAboutAnotherReferenceIsNotTrusted(): void
    {
        $this->gateways->verifyAnswer = fn (): GatewayVerification => new GatewayVerification(
            PaymentReference::generate($this->created), PaymentOutcome::Succeeded, Money::of(1_234_500, 'NGN'), '4099260516',
        );

        $this->verifier()->runOnce();

        self::assertSame('unknown', $this->state());
        self::assertSame([], $this->attempts->postings);
    }

    public function testARecordingErrorIsRetriedOnTheScheduleNotEveryLoop(): void
    {
        $this->answer(PaymentOutcome::Succeeded, Money::of(1_234_500, 'NGN'));
        $this->attempts->failNextRecord = true;

        $this->verifier()->runOnce();

        self::assertSame('unknown', $this->state());
        self::assertSame(0, $this->verifier()->runOnce());
        self::assertSame('payments.record_error', $this->logger->records[0]['message'] ?? null);
    }

    public function testGatewayTextNeverReachesTheLogs(): void
    {
        $this->gateways->verifyAnswer = static fn (): \Throwable => new \RuntimeException('card 4111 for owner@example.invalid');

        $this->verifier()->runOnce();

        $logged = json_encode($this->logger->records, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('4111', $logged);
        self::assertStringNotContainsString('owner@example.invalid', $logged);
    }
}
