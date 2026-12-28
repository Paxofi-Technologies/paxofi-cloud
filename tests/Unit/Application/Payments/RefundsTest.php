<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Payments\RefundOutcome;
use PaxofiCloud\Application\Payments\RefundRefused;
use PaxofiCloud\Application\Payments\Refunds;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Money\Money;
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
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PaxofiCloud\Tests\Support\StubRefundStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Staff refunds (THREAT-MODEL-PAYMENTS.md PY-22 to PY-26, PT-39 to PT-47). The money rules under lock are in RefundsIntegrationTest. */
final class RefundsTest extends TestCase
{
    private const string BILLING = 'b0000000000000000000000000000000';
    private const string BILLING_TWO = 'b2000000000000000000000000000000';
    private const string SUPPORT = 'e0000000000000000000000000000000';
    private const string MANAGER = 'd0000000000000000000000000000000';
    private const string REFUND = 'r0000000000000000000000000000000';
    private const string REFUND_ID = 'abcdefabcdefabcdefabcdefabcdef01';
    private const string ACCOUNT = 'a0000000000000000000000000000000';
    private const string CODE = '123456';
    private const string NOTE = 'Customer called; second card charge by mistake';

    private StubRefundStore $store;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private ScriptedRateLimiter $limiter;
    private int $codeChecks = 0;
    private Refunds $refunds;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        foreach ([[self::BILLING, StaffRole::Billing, 'Bola Ade'], [self::BILLING_TWO, StaffRole::Billing, 'Chika Obi'], [self::SUPPORT, StaffRole::Support, 'Sam Eze'], [self::MANAGER, StaffRole::SuperAdmin, 'Samuel Adeniji']] as [$id, $role, $name]) {
            $directory->add($id, 'active', $role);
            $directory->profiles[$id] = ['email' => substr($id, 0, 2) . '@paxofi.example', 'full_name' => $name];
        }
        $this->store = new StubRefundStore();
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $this->limiter = new ScriptedRateLimiter();
        $trail = AuditFixtures::trail($this->audit);
        $this->refunds = new Refunds(
            new StaffAuthorizer($directory, $trail),
            $this->store,
            $this->limiter,
            function (string $staffId, string $code): bool {
                ++$this->codeChecks;

                return $code === self::CODE;
            },
            new MutableClock(new \DateTimeImmutable('2026-12-08T12:00:00Z')),
            $trail,
            $directory,
            $this->outbox,
            new RecordingLogger(),
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function input(array $overrides = []): array
    {
        return $overrides + [
            'payment_reference' => 'PXC-01JC0000000000000000000000',
            'amount_minor' => 1_075_000,
            'destination' => 'gateway',
            'reason' => 'customer_request',
            'note' => self::NOTE,
            'code' => self::CODE,
        ];
    }

    private static function outcome(RefundState $state, bool $needsApproval, ?string $creditNote = 'CN-2026-000001'): RefundOutcome
    {
        return new RefundOutcome(self::REFUND, self::ACCOUNT, $state, $needsApproval, Money::of(1_075_000, 'NGN'), RefundDestination::Gateway,
            RefundReason::CustomerRequest, self::BILLING, $creditNote === null ? null : str_repeat('c', 32), $creditNote, true, true);
    }

    /** @return list<string> */
    private function templatesTo(string $email): array
    {
        return array_values(array_map(static fn (array $q): string => $q['template'], array_filter($this->outbox->queued, static fn (array $q): bool => $q['to'] === $email)));
    }

    public function testASmallRefundIsApprovedByItsRequestAndEveryoneIsTold(): void
    {
        $this->store->next = self::outcome(RefundState::Approved, false);

        $outcome = $this->refunds->request(self::BILLING, AuditFixtures::client(), self::input());

        self::assertSame(RefundState::Approved, $outcome->state);
        $request = $this->store->requests[0];
        self::assertSame(1_075_000, $request->amountMinor);
        self::assertSame(RefundDestination::Gateway, $request->destination);
        self::assertSame(self::NOTE, $request->note);
        self::assertSame(self::BILLING, $request->requestedBy);
        self::assertSame([AuditEventType::REFUND_REQUESTED, AuditEventType::REFUND_APPROVED, AuditEventType::CREDIT_NOTE_ISSUED], $this->audit->types());
        self::assertSame([EmailTemplates::REFUND_APPROVED], $this->templatesTo('owner@example.ng'));
        // Billing (both) and the super admin hear about it; Support does not.
        self::assertSame([EmailTemplates::BILLING_REFUND], $this->templatesTo('b0@paxofi.example'));
        self::assertSame([EmailTemplates::BILLING_REFUND], $this->templatesTo('b2@paxofi.example'));
        self::assertSame([EmailTemplates::BILLING_REFUND], $this->templatesTo('d0@paxofi.example'));
        self::assertSame([], $this->templatesTo('e0@paxofi.example'));
        $staffMail = array_values(array_filter($this->outbox->queued, static fn (array $q): bool => $q['to'] === 'd0@paxofi.example'))[0];
        self::assertSame('requested', $staffMail['parameters']['event']);
        self::assertSame('Bola Ade', $staffMail['parameters']['actor_name']);
    }

    public function testALargeRefundWaitsAndOnlyStaffAreTold(): void
    {
        $this->store->next = self::outcome(RefundState::PendingApproval, true, null);

        $this->refunds->request(self::BILLING, AuditFixtures::client(), self::input());

        self::assertSame([AuditEventType::REFUND_REQUESTED], $this->audit->types());
        self::assertSame([], $this->templatesTo('owner@example.ng'));
        self::assertSame('awaiting_approval', $this->outbox->queued[0]['parameters']['event']);
    }

    public function testTheInternalNoteNeverLeavesTheAdminConsole(): void
    {
        // PT-47: not in the audit log, not in any email.
        $this->store->next = self::outcome(RefundState::Approved, false);
        $this->refunds->request(self::BILLING, AuditFixtures::client(), self::input());

        foreach ($this->audit->events as $event) {
            self::assertStringNotContainsString('mistake', json_encode($event->details, JSON_THROW_ON_ERROR));
        }
        foreach ($this->outbox->queued as $queued) {
            self::assertStringNotContainsString('mistake', json_encode($queued['parameters'], JSON_THROW_ON_ERROR));
        }
    }

    public function testAWrongCodeIsRefusedAndAudited(): void
    {
        try {
            $this->refunds->request(self::BILLING, AuditFixtures::client(), self::input(['code' => '000000']));
            self::fail('Expected a refusal.');
        } catch (RefundRefused $e) {
            self::assertSame(RefundRefused::STEP_UP, $e->reason);
        }
        self::assertSame([], $this->store->requests);
        self::assertSame([AuditEventType::REFUND_REFUSED], $this->audit->types());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function malformed(): iterable
    {
        yield 'extra field' => [self::input(['account_id' => 'a0000000000000000000000000000000'])];
        yield 'amount as text' => [self::input(['amount_minor' => '1075000'])];
        yield 'zero amount' => [self::input(['amount_minor' => 0])];
        yield 'negative amount' => [self::input(['amount_minor' => -5])];
        yield 'unknown destination' => [self::input(['destination' => 'bank_account'])];
        yield 'unknown reason' => [self::input(['reason' => 'because'])];
        yield 'bad reference' => [self::input(['payment_reference' => 'PXC-2026-000001'])];
        yield 'note too long' => [self::input(['note' => str_repeat('x', 501)])];
        yield 'note with control characters' => [self::input(['note' => "ok\x1b[31m"])];
        yield 'note not text' => [self::input(['note' => ['x']])];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('malformed')]
    public function testMalformedRequestsAreRefusedBeforeAnyMoneyIsTouched(array $input): void
    {
        try {
            $this->refunds->request(self::BILLING, AuditFixtures::client(), $input);
            self::fail('Expected a refusal.');
        } catch (RefundRefused $e) {
            self::assertSame(RefundRefused::INVALID, $e->reason);
        }
        self::assertSame([], $this->store->requests);
    }

    public function testAnExtraFieldDoesNotSpendTheCode(): void
    {
        // A recovery code is spent when it is checked; a malformed request must not use one up.
        $this->expectException(RefundRefused::class);
        try {
            $this->refunds->request(self::BILLING, AuditFixtures::client(), self::input(['customer_card' => '4111']));
        } finally {
            self::assertSame(0, $this->codeChecks);
        }
    }

    public function testStaffWithoutTheRefundPermissionAreRefused(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        $this->refunds->request(self::SUPPORT, AuditFixtures::client(), self::input());
    }

    public function testTheStoreRefusalIsPassedOnAndAudited(): void
    {
        $this->store->refusal = new RefundRefused(RefundRefused::EXCEEDS_REFUNDABLE);
        try {
            $this->refunds->request(self::BILLING, AuditFixtures::client(), self::input());
            self::fail('Expected a refusal.');
        } catch (RefundRefused $e) {
            self::assertSame(RefundRefused::EXCEEDS_REFUNDABLE, $e->reason);
        }
        self::assertSame([AuditEventType::REFUND_REFUSED], $this->audit->types());
        self::assertSame([], $this->outbox->queued);
    }

    public function testApprovalByASecondMemberIsRecordedAndTheCustomerIsTold(): void
    {
        $this->store->next = self::outcome(RefundState::Approved, true);

        $this->refunds->approve(self::BILLING_TWO, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'code' => self::CODE]);

        self::assertSame([['approve', self::REFUND_ID, self::BILLING_TWO]], $this->store->decisions);
        self::assertSame([AuditEventType::REFUND_APPROVED, AuditEventType::CREDIT_NOTE_ISSUED], $this->audit->types());
        self::assertSame([EmailTemplates::REFUND_APPROVED], $this->templatesTo('owner@example.ng'));
    }

    public function testApprovingYourOwnRefundIsRefusedByTheStoreAndAudited(): void
    {
        $this->store->refusal = new RefundRefused(RefundRefused::OWN_REFUND);
        try {
            $this->refunds->approve(self::BILLING, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'code' => self::CODE]);
            self::fail('Expected a refusal.');
        } catch (RefundRefused $e) {
            self::assertSame(RefundRefused::OWN_REFUND, $e->reason);
        }
        self::assertSame([AuditEventType::REFUND_REFUSED], $this->audit->types());
        self::assertSame(self::REFUND_ID, $this->audit->events[0]->details['refund']);
    }

    public function testApprovalNeedsTheApprovePermission(): void
    {
        $this->expectException(StaffPermissionDenied::class);
        $this->refunds->approve(self::SUPPORT, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'code' => self::CODE]);
    }

    public function testRejectionTellsStaffButNotTheCustomer(): void
    {
        $this->store->next = self::outcome(RefundState::Rejected, true, null);

        $this->refunds->reject(self::BILLING_TWO, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'code' => self::CODE]);

        self::assertSame([AuditEventType::REFUND_REJECTED], $this->audit->types());
        self::assertSame([], $this->templatesTo('owner@example.ng'));
        self::assertSame('rejected', $this->outbox->queued[0]['parameters']['event']);
    }

    public function testRetryingAFailedPayoutNeedsAnApproverAndAFreshCode(): void
    {
        $this->store->next = self::outcome(RefundState::Approved, true);

        $this->refunds->retry(self::BILLING, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'code' => self::CODE]);

        self::assertSame([['retry', self::REFUND_ID]], $this->store->decisions);
        self::assertSame(1, $this->codeChecks);
        self::assertSame([AuditEventType::REFUND_RETRIED], $this->audit->types());
        self::assertSame([], $this->templatesTo('owner@example.ng'), 'the customer was told at approval');
        self::assertSame('retried', $this->outbox->queued[0]['parameters']['event']);
        self::assertSame('Bola Ade', $this->outbox->queued[0]['parameters']['actor_name']);
    }

    public function testRetryRefusalsArePassedOnAndAudited(): void
    {
        $this->store->refusal = new RefundRefused(RefundRefused::TRIES_EXHAUSTED);
        try {
            $this->refunds->retry(self::BILLING, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'code' => self::CODE]);
            self::fail('refused');
        } catch (RefundRefused $e) {
            self::assertSame(RefundRefused::TRIES_EXHAUSTED, $e->reason);
        }
        self::assertSame([AuditEventType::REFUND_REFUSED], $this->audit->types());
        $this->expectException(StaffPermissionDenied::class);
        $this->refunds->retry(self::SUPPORT, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'code' => self::CODE]);
    }

    /** PS-2. */
    public function testSayingWhetherAnUnansweredRefundWasPaidNeedsAnApproverAndAFreshCode(): void
    {
        $this->store->next = self::outcome(RefundState::Submitted, false);
        $this->refunds->settle(self::BILLING, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'paid' => false, 'code' => self::CODE]);
        $this->store->next = self::outcome(RefundState::Failed, false);
        $this->refunds->settle(self::BILLING_TWO, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'paid' => false, 'code' => self::CODE]);
        $this->store->next = self::outcome(RefundState::Completed, false);
        $this->refunds->settle(self::BILLING_TWO, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'paid' => true, 'code' => self::CODE]);

        self::assertSame([['settle', self::REFUND_ID, false, self::BILLING], ['settle', self::REFUND_ID, false, self::BILLING_TWO], ['settle', self::REFUND_ID, true, self::BILLING_TWO]], $this->store->decisions);
        self::assertSame(3, $this->codeChecks);
        self::assertSame([AuditEventType::REFUND_ANSWER_GIVEN, AuditEventType::REFUND_ANSWER_CONFIRMED, AuditEventType::REFUND_ANSWER_CONFIRMED], $this->audit->types());
        self::assertSame(['said_not_paid', 'confirmed_not_paid', 'confirmed_paid'], array_values(array_unique(array_column(array_column($this->outbox->queued, 'parameters'), 'event'))));
        self::assertSame([], $this->templatesTo('owner@example.ng'));

        $this->expectException(StaffPermissionDenied::class);
        $this->refunds->settle(self::SUPPORT, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'paid' => true, 'code' => self::CODE]);
    }

    /** PS-2: only true or false, never a word that PHP would read as true. */
    public function testAnAnswerThatIsNotYesOrNoIsRefused(): void
    {
        foreach (['no', 'false', 1, 0, null] as $paid) {
            try {
                $this->refunds->settle(self::BILLING, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'paid' => $paid, 'code' => self::CODE]);
                self::fail('refused');
            } catch (RefundRefused $e) {
                self::assertSame(RefundRefused::INVALID, $e->reason);
            }
        }
        self::assertSame([], $this->store->decisions);
    }

    public function testCancelNeedsNoCodeAndSaysWhetherTheMemberMayCancelAny(): void
    {
        $this->store->next = self::outcome(RefundState::Cancelled, true, null);

        $this->refunds->cancel(self::BILLING, AuditFixtures::client(), ['refund_id' => self::REFUND_ID]);

        self::assertSame([['cancel', self::REFUND_ID, self::BILLING, true]], $this->store->decisions);
        self::assertSame(0, $this->codeChecks);
        self::assertSame([AuditEventType::REFUND_CANCELLED], $this->audit->types());
    }

    public function testADecisionNeedsAWellFormedRefundId(): void
    {
        $this->expectException(RefundRefused::class);
        $this->refunds->approve(self::BILLING_TWO, AuditFixtures::client(), ['refund_id' => "1' OR '1'='1", 'code' => self::CODE]);
    }

    public function testRefundWritesAreLimitedPerMember(): void
    {
        $this->store->next = self::outcome(RefundState::Cancelled, true, null);
        for ($i = 0; $i < 20; ++$i) {
            $this->refunds->cancel(self::BILLING, AuditFixtures::client(), ['refund_id' => self::REFUND_ID]);
        }
        try {
            $this->refunds->cancel(self::BILLING, AuditFixtures::client(), ['refund_id' => self::REFUND_ID]);
            self::fail('Expected throttling.');
        } catch (RefundRefused $e) {
            self::assertSame(RefundRefused::THROTTLED, $e->reason);
            self::assertSame(3600, $e->retryAfter);
        }
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private static function recordInput(array $overrides = []): array
    {
        return $overrides + ['gateway' => 'paystack', 'gateway_refund_id' => '18734562', 'reason' => 'customer_request', 'note' => null, 'code' => self::CODE];
    }

    public function testAskingToRecordAnOutsideRefundWaitsForASecondApproverAndChangesNoBooks(): void
    {
        $this->store->next = self::outcome(RefundState::PendingApproval, true, null);

        $outcome = $this->refunds->recordExternal(self::BILLING, AuditFixtures::client(), self::recordInput());

        self::assertSame(RefundState::PendingApproval, $outcome->state);
        self::assertSame([['record_external', 'paystack', '18734562', 'customer_request', '', self::BILLING]], $this->store->decisions);
        self::assertSame([AuditEventType::REFUND_EXTERNAL_RECORD_REQUESTED], $this->audit->types(), 'ER-11: no credit note until the second approver');
        self::assertSame('18734562', $this->audit->events[0]->details['gateway_refund_id']);
        self::assertSame(self::BILLING, $this->audit->events[0]->details['actor']);
        self::assertSame([], $this->templatesTo('owner@example.ng'), 'ER-13: the gateway already returned the customer\'s money');
        self::assertContains(EmailTemplates::BILLING_REFUND, $this->templatesTo('d0@paxofi.example'));
    }

    public function testTheSecondApproverBooksARecordedOutsideRefundWithoutEmailingTheCustomer(): void
    {
        $this->store->next = self::outcome(RefundState::Completed, true);

        $outcome = $this->refunds->approve(self::BILLING_TWO, AuditFixtures::client(), ['refund_id' => self::REFUND_ID, 'code' => self::CODE]);

        self::assertSame(RefundState::Completed, $outcome->state);
        self::assertSame([AuditEventType::REFUND_APPROVED, AuditEventType::REFUND_EXTERNAL_RECORDED, AuditEventType::CREDIT_NOTE_ISSUED], $this->audit->types());
        self::assertSame(self::BILLING_TWO, $this->audit->events[1]->details['actor']);
        self::assertSame([], $this->templatesTo('owner@example.ng'), 'no "your refund is on its way" for money already returned');
        self::assertContains(EmailTemplates::BILLING_REFUND, $this->templatesTo('d0@paxofi.example'));
    }

    public function testRecordingNeedsTheRefundPermissionAndAFreshCode(): void
    {
        try {
            $this->refunds->recordExternal(self::SUPPORT, AuditFixtures::client(), self::recordInput());
            self::fail('Support may not record refunds.');
        } catch (StaffPermissionDenied) {
        }
        self::assertSame(0, $this->codeChecks);

        $this->expectExceptionObject(new RefundRefused(RefundRefused::STEP_UP));
        try {
            $this->refunds->recordExternal(self::BILLING, AuditFixtures::client(), self::recordInput(['code' => '000000']));
        } finally {
            self::assertSame([], $this->store->decisions);
        }
    }

    public function testMalformedRecordRequestsNeverReachTheStore(): void
    {
        foreach ([['gateway' => 'stripe'], ['gateway_refund_id' => '0123'], ['gateway_refund_id' => 'abc'], ['reason' => 'because'], ['note' => 5]] as $bad) {
            try {
                $this->refunds->recordExternal(self::BILLING, AuditFixtures::client(), self::recordInput($bad));
                self::fail('Expected a refusal.');
            } catch (RefundRefused $e) {
                self::assertSame(RefundRefused::INVALID, $e->reason);
            }
        }
        self::assertSame([], $this->store->decisions);
    }

    public function testAnUnrecordableOutsideRefundIsRefusedAndAudited(): void
    {
        $this->store->refusal = new RefundRefused(RefundRefused::NOT_RECORDABLE);
        try {
            $this->refunds->recordExternal(self::BILLING, AuditFixtures::client(), self::recordInput());
            self::fail('Expected a refusal.');
        } catch (RefundRefused $e) {
            self::assertSame(RefundRefused::NOT_RECORDABLE, $e->reason);
        }
        self::assertContains(AuditEventType::REFUND_REFUSED, $this->audit->types());
    }

    public function testTheListMarksTheMembersOwnRefundsAndHidesStaffIds(): void
    {
        $this->store->rows = [['id' => self::REFUND_ID, 'requested_by' => self::BILLING, 'settle_by' => null], ['id' => 'abcdefabcdefabcdefabcdefabcdef02', 'requested_by' => self::BILLING_TWO, 'settle_by' => self::BILLING]];

        $page = $this->refunds->list(self::BILLING, AuditFixtures::client(), 'pending_approval');

        self::assertTrue($page['can_approve']);
        self::assertSame(['NGN' => 50_000_000, 'USD' => 50_000], $page['threshold_minor']);
        self::assertSame([true, false], array_column($page['refunds'], 'mine'));
        self::assertSame([false, true], array_column($page['refunds'], 'settle_mine'));
        self::assertArrayNotHasKey('settle_by', $page['refunds'][1]);
        self::assertArrayNotHasKey('requested_by', $page['refunds'][0]);
        self::assertSame(RefundState::PendingApproval, $this->store->listedState);
    }

    public function testTheListRefusesAnUnknownState(): void
    {
        $this->expectException(RefundRefused::class);
        $this->refunds->list(self::BILLING, AuditFixtures::client(), 'everything');
    }
}
