<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\ExternalRefundStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Payments\ExternalRefundCheck;
use PaxofiCloud\Application\Payments\ExternalRefunds;
use PaxofiCloud\Application\Payments\GatewayRefund;
use PaxofiCloud\Application\Payments\GatewayRefundStatus;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedPaymentGateways;
use PHPUnit\Framework\TestCase;

/** Refunds made outside PaxofiCloud (THREAT-MODEL-PAYMENTS.md §13, PT-62 to PT-67). The SQL is in ExternalRefundsIntegrationTest. */
final class ExternalRefundsTest extends TestCase
{
    private const string ATTEMPT = 'a1000000000000000000000000000001';
    private const string OUR_REFUND = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string TX = '6844656570';

    private FakeExternalRefundStore $store;
    private ScriptedPaymentGateways $gateways;
    private InMemoryAuditLog $audit;
    private RecordingOutbox $outbox;
    private MutableClock $clock;
    private ExternalRefunds $external;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(str_repeat('b', 32), 'active', StaffRole::Billing);
        $directory->profiles[str_repeat('b', 32)] = ['email' => 'billing@paxofi.example', 'full_name' => 'Bola Ade'];
        $directory->add(str_repeat('c', 32), 'active', StaffRole::Catalogue);
        $directory->profiles[str_repeat('c', 32)] = ['email' => 'catalogue@paxofi.example', 'full_name' => 'Chika Obi'];
        $this->store = new FakeExternalRefundStore();
        $this->gateways = new ScriptedPaymentGateways();
        $this->audit = new InMemoryAuditLog();
        $this->outbox = new RecordingOutbox();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-09T16:00:00Z'));
        $this->external = new ExternalRefunds($this->store, $this->gateways, $directory, $this->outbox, AuditFixtures::trail($this->audit), $this->clock, new RecordingLogger());
    }

    private function due(Gateway $gateway = Gateway::Paystack, int $checksDone = 0, ?string $tx = self::TX): void
    {
        $this->store->due = [new ExternalRefundCheck(self::ATTEMPT, $checksDone, $gateway, $tx, Currency::NGN, 'd1000000000000000000000000000001', 'f1000000000000000000000000000001', 'PXC-2026-000002')];
    }

    private static function listed(string $id, GatewayRefundStatus $status, int $minor = 1_978_000, ?string $note = null, ?string $tx = self::TX, Currency $currency = Currency::NGN): GatewayRefund
    {
        return new GatewayRefund($id, $status, $tx, new Money($minor, $currency), $note);
    }

    public function testADashboardRefundIsRecordedAuditedAndReportedOnceThenFollowed(): void
    {
        $this->due();
        $this->gateways->refundsForAnswer = static fn (): array => [self::listed('3018284', GatewayRefundStatus::Pending)];

        self::assertSame(1, $this->external->runOnce());

        self::assertSame(['3018284' => 'pending'], $this->store->recorded);
        self::assertSame([AuditEventType::REFUND_EXTERNAL_DETECTED], $this->audit->types());
        self::assertSame(
            ['payment' => self::ATTEMPT, 'gateway' => 'paystack', 'gateway_refund' => '3018284', 'amount_minor' => 1_978_000, 'currency' => 'ngn', 'status' => 'pending'],
            $this->audit->events[0]->details,
        );
        self::assertCount(1, $this->outbox->queued, 'Billing only: the catalogue member is not told');
        self::assertSame('billing@paxofi.example', $this->outbox->queued[0]['to']);
        self::assertSame(EmailTemplates::BILLING_EXTERNAL_REFUND, $this->outbox->queued[0]['template']);
        self::assertSame(
            ['name' => 'Bola Ade', 'invoice' => 'PXC-2026-000002', 'gateway' => 'paystack', 'kind' => 'detected', 'amount_minor' => '1978000', 'currency' => 'NGN', 'status' => 'pending', 'gateway_refund_id' => '3018284'],
            $this->outbox->queued[0]['parameters'],
        );
        self::assertSame([1, '2026-12-09T17:00:00+00:00'], $this->store->rescheduled, 'still pending: looked at again in an hour');
        self::assertSame(['found', null], $this->store->outcome, 'ER-8');

        // The next look sees it completed: the status moves, nobody is told twice.
        $this->due(checksDone: 1);
        $this->gateways->refundsForAnswer = static fn (): array => [self::listed('3018284', GatewayRefundStatus::Completed)];
        $this->external->runOnce();
        self::assertSame(['3018284' => 'completed'], $this->store->recorded);
        self::assertCount(1, $this->audit->types());
        self::assertCount(1, $this->outbox->queued);
        self::assertSame([2, null], $this->store->rescheduled, 'final: nothing left to follow');
    }

    public function testOurOwnRefundsAreNeverOutsideOnes(): void
    {
        $this->due();
        $this->store->ours = [
            ['id' => self::OUR_REFUND, 'state' => 'completed', 'amount_minor' => 500_000, 'gateway_refund_id' => '1111'],
            ['id' => str_repeat('b', 32), 'state' => 'submitted', 'amount_minor' => 300_000, 'gateway_refund_id' => null],
            ['id' => str_repeat('d', 32), 'state' => 'submitted', 'amount_minor' => 200_000, 'gateway_refund_id' => null],
        ];
        $this->gateways->refundsForAnswer = static fn (): array => [
            self::listed('1111', GatewayRefundStatus::Completed, 500_000),
            self::listed('2222', GatewayRefundStatus::Pending, 300_000, 'PaxofiCloud refund ' . str_repeat('b', 32)),
            // PT-66: the amount of our submitted refund with no gateway ID yet: left for PY-28, looked at again.
            self::listed('3333', GatewayRefundStatus::Pending, 200_000),
        ];

        $this->external->runOnce();

        self::assertSame([], $this->store->recorded);
        self::assertSame([], $this->audit->types());
        self::assertSame([], $this->outbox->queued);
        self::assertSame([1, '2026-12-09T17:00:00+00:00'], $this->store->rescheduled);
    }

    /** PS-2. */
    public function testAFailedRefundTheGatewayPaidGoesBackToBeBooked(): void
    {
        $this->store->ours = [['id' => self::OUR_REFUND, 'state' => 'failed', 'amount_minor' => 500_000, 'gateway_refund_id' => null]];
        $note = 'PaxofiCloud refund ' . self::OUR_REFUND;
        foreach ([
            self::listed('1111', GatewayRefundStatus::Pending, 500_000, $note),
            self::listed('1111', GatewayRefundStatus::Completed, 400_000, $note),
            self::listed('1111', GatewayRefundStatus::Completed, 500_000, $note, currency: Currency::USD),
        ] as $other) {
            $this->due();
            $this->gateways->refundsForAnswer = static fn (): array => [$other];
            $this->external->runOnce();
        }
        self::assertSame([], $this->store->reopened, 'only the same amount, completed');

        $this->due();
        $this->gateways->refundsForAnswer = static fn (): array => [self::listed('1111', GatewayRefundStatus::Completed, 500_000, $note)];
        $this->external->runOnce();
        $this->due();
        $this->external->runOnce();

        self::assertSame([[self::OUR_REFUND, '1111']], $this->store->reopened);
        self::assertSame([], $this->store->recorded, 'ours, not an outside refund');
        self::assertSame([AuditEventType::REFUND_REOPENED], $this->audit->types());
        self::assertSame(['name' => 'Bola Ade', 'invoice' => 'PXC-2026-000002', 'gateway' => 'paystack', 'kind' => 'reopened', 'amount_minor' => '500000', 'currency' => 'NGN'], $this->outbox->queued[0]['parameters']);
        self::assertCount(1, $this->outbox->queued);
    }

    /** PS-2: an earlier try paid after the retry was booked is money we did not record. */
    public function testASecondPayoutOfABookedRefundIsReported(): void
    {
        $this->due();
        $this->store->ours = [['id' => self::OUR_REFUND, 'state' => 'completed', 'amount_minor' => 500_000, 'gateway_refund_id' => '2222']];
        $note = 'PaxofiCloud refund ' . self::OUR_REFUND;
        $this->gateways->refundsForAnswer = static fn (): array => [
            self::listed('2222', GatewayRefundStatus::Completed, 500_000, $note),
            self::listed('1111', GatewayRefundStatus::Completed, 500_000, $note),
        ];

        $this->external->runOnce();

        self::assertSame([1111 => 'completed'], $this->store->recorded);
        self::assertSame('detected', $this->outbox->queued[0]['parameters']['kind'] ?? null);
    }

    public function testRefundsOnAnotherTransactionOrInAnotherCurrencyAreIgnored(): void
    {
        $this->due();
        $this->gateways->refundsForAnswer = static fn (): array => [
            self::listed('4444', GatewayRefundStatus::Completed, tx: '999'),
            self::listed('5555', GatewayRefundStatus::Completed, currency: Currency::USD),
        ];

        $this->external->runOnce();

        self::assertSame([], $this->store->recorded);
        self::assertSame([1, null], $this->store->rescheduled);
        self::assertSame(['none', null], $this->store->outcome, 'nothing outside on this transaction');
    }

    public function testAFailedLookupIsTriedAgainLaterAndTheScheduleEnds(): void
    {
        $this->due();
        $this->gateways->refundsForAnswer = static fn (): \Throwable => new GatewayUnavailable('transport');
        $this->external->runOnce();
        self::assertSame([1, '2026-12-09T17:00:00+00:00'], $this->store->rescheduled);
        self::assertSame(['failed', 'transport'], $this->store->outcome, 'ER-8: a short reason code, never the message');

        $this->due(checksDone: 4);
        $this->external->runOnce();
        self::assertSame([5, null], $this->store->rescheduled, 'after the 3-day check, a webhook must start it again');
    }

    public function testAPaymentWithoutAGatewayTransactionIsNotLookedUp(): void
    {
        $this->due(tx: null);
        $this->gateways->refundsForAnswer = static fn (): array => throw new \LogicException('must not be called');

        $this->external->runOnce();

        self::assertSame([1, null], $this->store->rescheduled);
        self::assertSame(['no_transaction', null], $this->store->outcome);
    }

    public function testFlutterwaveCannotBeLookedUpSoBillingIsToldOnceADayWithoutAnAmount(): void
    {
        $this->due(Gateway::Flutterwave);
        $this->gateways->refundsForAnswer = static fn (): ?array => null;

        $this->external->runOnce();
        $this->external->runOnce();

        self::assertSame([AuditEventType::REFUND_EXTERNAL_UNVERIFIED], $this->audit->types());
        self::assertCount(1, $this->outbox->queued);
        self::assertSame(['name' => 'Bola Ade', 'invoice' => 'PXC-2026-000002', 'gateway' => 'flutterwave', 'kind' => 'unverified'], $this->outbox->queued[0]['parameters']);
        self::assertSame([], $this->store->recorded);
        self::assertSame(['unverifiable', null], $this->store->outcome);
    }

    public function testFlutterwaveEventsForOurOwnRefundInFlightAreNotReported(): void
    {
        $this->due(Gateway::Flutterwave);
        $this->gateways->refundsForAnswer = static fn (): ?array => null;
        $this->store->ours = [['id' => self::OUR_REFUND, 'state' => 'submitted', 'amount_minor' => 1_000, 'gateway_refund_id' => null]];

        $this->external->runOnce();

        self::assertSame([], $this->audit->types());
        self::assertSame([], $this->outbox->queued);
    }

    public function testTheTemplateStatesWhatChangedAndWhatDidNot(): void
    {
        $templates = new EmailTemplates('https://cloud.paxofi.com', 'PaxofiCloud', 'https://admin.paxofi.com');
        $to = new EmailAddress('billing@paxofi.example');
        $detected = $templates->render($to, EmailTemplates::BILLING_EXTERNAL_REFUND, ['name' => 'Bola', 'invoice' => 'PXC-2026-000002', 'gateway' => 'paystack', 'kind' => 'detected', 'amount_minor' => '1978000', 'currency' => 'NGN', 'status' => 'pending', 'gateway_refund_id' => '3018284'], 'k1');
        self::assertSame('Refund made outside PaxofiCloud: PXC-2026-000002', $detected->subject);
        self::assertStringContainsString('NGN 19,780.00', $detected->textBody);
        self::assertStringContainsString('in the Paystack dashboard', $detected->textBody);
        self::assertStringContainsString('have not changed', $detected->textBody);
        self::assertStringContainsString('https://admin.paxofi.com/orders', $detected->textBody);
        $unverified = $templates->render($to, EmailTemplates::BILLING_EXTERNAL_REFUND, ['name' => 'Bola', 'invoice' => 'PXC-2026-000002', 'gateway' => 'flutterwave', 'kind' => 'unverified'], 'k2');
        self::assertStringContainsString('check the Flutterwave dashboard', $unverified->textBody);

        $reopened = $templates->render($to, EmailTemplates::BILLING_EXTERNAL_REFUND, ['name' => 'Bola', 'invoice' => 'PXC-2026-000002', 'gateway' => 'paystack', 'kind' => 'reopened', 'amount_minor' => '500000', 'currency' => 'NGN'], 'k4');
        self::assertSame('Failed refund was paid: PXC-2026-000002', $reopened->subject);
        self::assertStringContainsString('https://admin.paxofi.com/refunds', $reopened->textBody);
        self::assertStringNotContainsString('outside PaxofiCloud', $reopened->textBody . $reopened->htmlBody);

        $this->expectException(\InvalidArgumentException::class);
        $templates->render($to, EmailTemplates::BILLING_EXTERNAL_REFUND, ['name' => 'Bola', 'invoice' => 'PXC-2026-000002', 'gateway' => 'paystack', 'kind' => 'detected', 'amount_minor' => '1', 'currency' => 'NGN', 'status' => 'pending', 'gateway_refund_id' => '<b>'], 'k3');
    }
}

final class FakeExternalRefundStore implements ExternalRefundStore
{
    /** @var list<ExternalRefundCheck> */
    public array $due = [];
    /** @var list<array{id: string, state: string, amount_minor: int, gateway_refund_id: ?string}> */
    public array $ours = [];
    /** @var array<string, string> gateway refund ID => status */
    public array $recorded = [];
    /** @var array{0?: int, 1?: ?string} */
    public array $rescheduled = [];
    public ?\DateTimeImmutable $alertedAt = null;
    /** @var list<array{string, string}> */
    public array $reopened = [];

    public function dueChecks(\DateTimeImmutable $now, int $limit): array
    {
        $due = $this->due;
        $this->due = [];

        return $due;
    }

    public function ourRefunds(string $attemptId): array
    {
        return $this->ours;
    }

    public function reopenOurs(string $refundId, string $gatewayRefundId, \DateTimeImmutable $now): bool
    {
        foreach ($this->ours as $i => $our) {
            if ($our['id'] === $refundId && $our['state'] === 'failed') {
                $this->ours[$i] = ['id' => $refundId, 'state' => 'submitted', 'amount_minor' => $our['amount_minor'], 'gateway_refund_id' => $gatewayRefundId];
                $this->reopened[] = [$refundId, $gatewayRefundId];

                return true;
            }
        }

        return false;
    }

    public function record(ExternalRefundCheck $check, GatewayRefund $refund, \DateTimeImmutable $now): string
    {
        $before = $this->recorded[$refund->gatewayRefundId] ?? null;
        $this->recorded[$refund->gatewayRefundId] = $refund->status->value;

        return $before === null ? 'new' : ($before === $refund->status->value ? 'same' : 'changed');
    }

    /** @var array{string, ?string}|null the last check's outcome and error (ER-8) */
    public ?array $outcome = null;

    public function requestCheck(string $reference, \DateTimeImmutable $now): array
    {
        return ['outcome' => 'not_found', 'attempt_id' => null, 'account_id' => null];
    }

    public function reschedule(string $attemptId, int $checksDone, ?\DateTimeImmutable $nextAt, string $result, ?string $error, \DateTimeImmutable $checkedAt): void
    {
        $this->outcome = [$result, $error];
        $this->rescheduled = [$checksDone, $nextAt?->format(\DATE_ATOM)];
    }

    public function claimUnverifiedAlert(string $attemptId, \DateTimeImmutable $now): bool
    {
        if ($this->alertedAt !== null && $this->alertedAt > $now->modify('-1 day')) {
            return false;
        }
        $this->alertedAt = $now;

        return true;
    }
}
