<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Reconciliation;

use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\ListedPayment;
use PaxofiCloud\Application\Reconciliation\NightlyRun;
use PaxofiCloud\Application\Reconciliation\OurPayments;
use PaxofiCloud\Application\Reconciliation\PaymentReconciliation;
use PaxofiCloud\Application\Reconciliation\ReconciliationAlerts;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Reconciliation\Difference;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryReconciliationStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedPaymentGateways;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-RECONCILIATION.md RC-2 to RC-4, RC-8, RC-11 (RC-T1, RC-T2, RC-T7). */
final class PaymentReconciliationTest extends TestCase
{
    private const string REF = 'PXC-01JB8Z5X3R2Q4M6N8P0S2T4V6';

    private InMemoryReconciliationStore $store;
    private ScriptedPaymentGateways $gateways;
    private MutableClock $clock;
    private RecordingOutbox $outbox;
    private InMemoryStaffDirectory $staff;
    private InMemoryAuditLog $audit;
    /** @var array<string, array{id: string, reference: string, state: string, transaction: ?string, paid_minor: ?int, paid_currency: ?string, created_at: \DateTimeImmutable}> */
    public array $attempts = [];
    /** @var list<string> */
    public array $checked = [];
    /** @var list<string> references handed over as possible transfers (PAYMENTS BT-11) */
    public array $transfers = [];
    /** @var list<string> gateway transactions already credited as transfers */
    public array $creditedTransfers = [];

    protected function setUp(): void
    {
        $this->store = new InMemoryReconciliationStore();
        $this->gateways = new ScriptedPaymentGateways();
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-01-14T01:00:30Z'));
        $this->outbox = new RecordingOutbox();
        $this->audit = new InMemoryAuditLog();
        $this->staff = new InMemoryStaffDirectory();
        $this->staff->add('b1', 'active', StaffRole::Billing);
        $this->staff->profiles['b1'] = ['email' => 'bola@example.test', 'full_name' => 'Bola'];
        $this->staff->add('b2', 'active', StaffRole::ProvisioningOperator);
        $this->staff->profiles['b2'] = ['email' => 'chika@example.test', 'full_name' => 'Chika'];
    }

    private function reconciliation(): PaymentReconciliation
    {
        $ours = new class ($this) implements OurPayments {
            public function __construct(private PaymentReconciliationTest $test)
            {
            }

            public function gateways(): array
            {
                return [Gateway::Paystack];
            }

            public function byReference(Gateway $gateway, array $references): array
            {
                return array_intersect_key($this->test->attempts, array_flip($references));
            }

            public function booked(Gateway $gateway, \DateTimeImmutable $from, \DateTimeImmutable $until): array
            {
                return array_values(array_filter($this->test->attempts, static fn (array $a): bool => $a['state'] === 'succeeded'));
            }

            public function checkNow(string $attemptId, \DateTimeImmutable $now): bool
            {
                $this->test->checked[] = $attemptId;

                return $attemptId !== 'no-page';
            }

            public function transfer(Gateway $gateway, string $gatewayTransactionId, string $reference, \DateTimeImmutable $now): bool
            {
                $this->test->transfers[] = $reference;

                return in_array($gatewayTransactionId, $this->test->creditedTransfers, true);
            }
        };
        $night = new NightlyRun($this->store, new ReconciliationAlerts($this->staff, $this->outbox, new RecordingLogger()), AuditFixtures::trail($this->audit), $this->clock, new RecordingLogger());

        return new PaymentReconciliation($ours, $this->gateways, $this->store, $night, $this->clock);
    }

    private function attempt(string $last, string $state, ?string $transaction = null, ?int $paid = null, string $created = '-1 day', string $id = 'a1'): string
    {
        $reference = self::REF . $last;
        $this->attempts[$reference] = ['id' => $id, 'reference' => $reference, 'state' => $state, 'transaction' => $transaction, 'paid_minor' => $paid, 'paid_currency' => $paid === null ? null : 'NGN', 'created_at' => $this->clock->now()->modify($created)];

        return $reference;
    }

    private static function paid(string $id, string $reference, int $minor = 500_000): ListedPayment
    {
        return new ListedPayment($id, $reference, new Money($minor, Currency::NGN));
    }

    /** @return list<array{string, string, string, string, bool}> */
    private function found(): array
    {
        return array_map(static fn (Difference $d): array => [$d->kind->value, $d->subject, $d->ours, $d->theirs, $d->critical], $this->store->completed['paystack']->differences ?? []);
    }

    private function finish(PaymentReconciliation $reconciliation): void
    {
        for ($i = 0; $i < 300 && $reconciliation->runOnce() === 1; ++$i) {
        }
    }

    public function testAgreementIsQuietAndReadsOnePageACall(): void
    {
        $this->gateways->pages = [[self::paid('1', $this->attempt('A', 'succeeded', '1', 500_000))], [self::paid('2', $this->attempt('B', 'succeeded', '2', 700_000), 700_000)]];
        $reconciliation = $this->reconciliation();

        self::assertSame(1, $reconciliation->runOnce());
        self::assertSame([[Gateway::Paystack, 1]], $this->gateways->pagesRead);
        $this->finish($reconciliation);

        self::assertSame([1, 2, 3], array_column($this->gateways->pagesRead, 1));
        self::assertSame([], $this->found());
        self::assertSame(2, $this->store->rows['paystack']['compared']);
        self::assertSame([], $this->outbox->queued);
        self::assertSame([], $this->checked);

        // Not again this night; again after the next 01:00 UTC.
        $this->clock->advance('+22 hours');
        $this->finish($reconciliation);
        self::assertCount(3, $this->gateways->pagesRead);
        $this->clock->advance('+2 hours');
        $this->attempts = [];
        $this->finish($reconciliation);
        self::assertCount(4, $this->gateways->pagesRead);
    }

    public function testAMissedPaymentOnlyBringsItsOrdinaryCheckForward(): void
    {
        $abandoned = $this->attempt('A', 'abandoned');
        $young = $this->attempt('B', 'pending', created: '-10 minutes', id: 'a2');
        $noPage = $this->attempt('C', 'failed', id: 'no-page');
        $this->gateways->pages = [[self::paid('1', $abandoned), self::paid('2', $young), self::paid('3', $noPage)]];
        $reconciliation = $this->reconciliation();
        $this->finish($reconciliation);

        self::assertSame(['a1', 'no-page'], $this->checked);
        self::assertSame([
            ['payment_missed', $noPage, 'failed', '5000.00 NGN', true],
            ['payment_missed', $abandoned, 'abandoned', '5000.00 NGN', false],
        ], $this->found());

        // Still there the next night: serious.
        $this->store->missed = [$abandoned => $this->clock->now()];
        $this->clock->advance('+1 day');
        $this->gateways->pages = [[self::paid('1', $abandoned)]];
        $this->finish($reconciliation);
        self::assertSame([['payment_missed', $abandoned, 'abandoned', '5000.00 NGN', true]], $this->found());

        // Its check settled it: the row closes without a comparison.
        $this->attempts[$abandoned]['state'] = 'succeeded';
        $this->clock->advance('+2 minutes');
        self::assertSame(0, $reconciliation->runOnce());
        self::assertSame([$abandoned], $this->store->solved);
    }

    public function testTheOtherDifferencesAreListedAndReportedWithoutDetails(): void
    {
        $twice = $this->attempt('A', 'succeeded', '1', 500_000);
        $amount = $this->attempt('B', 'succeeded', '3', 400_000);
        $gone = $this->attempt('C', 'succeeded', '4', 100_000);
        $dollars = $this->attempt('D', 'amount_mismatch', '7');
        $this->gateways->pages = [[
            self::paid('1', $twice), self::paid('2', $twice), self::paid('3', $amount), self::paid('5', self::REF . 'Z'), self::paid('6', "shop\u{202E}"),
            new ListedPayment('7', $dollars, null),
        ]];
        $this->finish($this->reconciliation());

        self::assertSame([
            ['payment_twice', $twice . ', transaction 2', 'transaction 1', '5000.00 NGN', true],
            ['payment_amount', $amount, '4000.00 NGN', '5000.00 NGN', true],
            ['payment_unknown', self::REF . 'Z', 'no such payment', '5000.00 NGN', true],
            ['payment_not_there', $gone, '1000.00 NGN', 'not a success', true],
            ['payment_not_ours', 'transaction 6', 'no such payment', '5000.00 NGN', false],
        ], $this->found());
        self::assertSame([], $this->checked);
        self::assertFalse($this->store->completed['paystack']->closesOthers);

        // RC-11: those who may change payment rows, a number and nothing else.
        self::assertSame([['bola@example.test', EmailTemplates::RECONCILIATION_SERIOUS, ['name' => 'Bola', 'area' => 'payments', 'number' => '4']]], array_map(array_values(...), $this->outbox->queued));
    }

    public function testABankTransferIsHandedOverAndNoLongerListedOnceCredited(): void
    {
        $this->creditedTransfers = ['8'];
        $this->gateways->pages = [[self::paid('8', 'T800'), self::paid('9', 'T900')]];
        $this->finish($this->reconciliation());

        // PAYMENTS BT-11: both are handed over; only the one not yet credited is still a difference.
        self::assertSame(['T800', 'T900'], $this->transfers);
        self::assertSame([['payment_not_ours', 'transaction 9', 'no such payment', '5000.00 NGN', false]], $this->found());
    }

    public function testAnIncompleteListIsNotCheckedAndIsTriedAgainAfterAnHour(): void
    {
        $reference = $this->attempt('A', 'succeeded', '9', 500_000);
        $reconciliation = $this->reconciliation();
        $page = [self::paid('1', 'shop-1')];
        foreach (['malformed' => [$page, $page], 'transport' => [$page, new GatewayUnavailable('transport')], 'error' => [new \RuntimeException('secret')]] as $code => $pages) {
            $this->gateways->pages = $pages;
            $this->finish($reconciliation);
            self::assertSame($code, $this->store->rows['paystack']['code']);
            self::assertNull($this->store->rows['paystack']['completed_at']);
            self::assertSame([], $this->store->completed, $reference);
            $read = count($this->gateways->pagesRead);
            $this->clock->advance('+50 minutes');
            $this->finish($reconciliation);
            self::assertCount($read, $this->gateways->pagesRead);
            $this->clock->advance('+11 minutes');
        }

        // Never ending.
        $this->gateways->pages = array_map(static fn (int $i): array => [self::paid((string) $i, 'shop')], range(1, PaymentReconciliation::MAX_PAGES + 1));
        $this->finish($reconciliation);
        self::assertSame('too_many', $this->store->rows['paystack']['code']);
        self::assertSame([], $this->store->completed);
    }

    public function testStaffCanAskForOneAndWithNobodyResponsibleTheManagersAreTold(): void
    {
        $reconciliation = $this->reconciliation();
        $this->finish($reconciliation);
        self::assertCount(1, $this->gateways->pagesRead);
        $this->clock->advance('+2 minutes');
        $this->store->request($this->clock->now());
        $this->staff = new InMemoryStaffDirectory();
        $this->staff->add('m1', 'active', StaffRole::SecurityAdmin);
        $this->staff->profiles['m1'] = ['email' => 'manager@example.test', 'full_name' => 'Manager'];
        $this->gateways->pages = [[self::paid('5', self::REF . 'Z')]];
        $this->finish($this->reconciliation());

        self::assertCount(3, $this->gateways->pagesRead);
        self::assertCount(1, $this->outbox->queued);
    }
}
