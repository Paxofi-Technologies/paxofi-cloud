<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Payments\CreditTopUps;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Application\Payments\TopUpLimitAlert;
use PaxofiCloud\Domain\Ledger\JournalLine;
use PaxofiCloud\Domain\Ledger\Postings;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentFeeRule;
use PaxofiCloud\Domain\Payments\TopUpLimits;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryBillingStore;
use PaxofiCloud\Tests\Support\InMemoryCreditTopUpStore;
use PaxofiCloud\Tests\Support\InMemoryPaymentAttemptStore;
use PaxofiCloud\Tests\Support\InMemoryPaymentFeeSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md TF-1 to TF-7, TF-12; PT-91, PT-92, PT-96. */
final class CreditTopUpRulesTest extends TestCase
{
    private const string ALICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ALICE_ID = '11111111111111111111111111111111';
    private const string BOB_ID = '22222222222222222222222222222222';
    private const string KEY = 'topup-key-000000001'; // gitleaks:allow (fake test key)

    private InMemoryPaymentAttemptStore $attempts;
    private InMemoryCreditTopUpStore $store;
    private InMemoryBillingStore $billing;
    private InMemoryPaymentFeeSettingsStore $fees;
    private InMemoryAuditLog $audit;
    private InMemoryStaffDirectory $staff;
    private RecordingOutbox $outbox;
    private ScriptedRateLimiter $limiter;
    private bool $on = true;

    protected function setUp(): void
    {
        $this->attempts = new InMemoryPaymentAttemptStore();
        $this->attempts->connected['staging'] = [Gateway::Flutterwave, Gateway::Paystack];
        $this->store = new InMemoryCreditTopUpStore($this->attempts);
        $this->billing = new InMemoryBillingStore();
        $this->billing->owners = [self::ALICE => self::ALICE_ID];
        $this->bill(Currency::NGN);
        $this->fees = new InMemoryPaymentFeeSettingsStore();
        $this->audit = new InMemoryAuditLog();
        $this->staff = new InMemoryStaffDirectory();
        $this->staff->add('b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0', 'active', StaffRole::Billing);
        $this->staff->profiles['b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0'] = ['email' => 'billing@example.test', 'full_name' => 'Bola Billing'];
        $this->outbox = new RecordingOutbox();
        $this->limiter = new ScriptedRateLimiter();
    }

    private function bill(Currency $currency): void
    {
        $this->billing->save(self::ALICE, BillingDetails::fromInput([
            'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]), $currency, new \DateTimeImmutable('2026-12-26T09:00:00Z'));
    }

    private function topUps(): CreditTopUps
    {
        $switches = new class (fn (): bool => $this->on) implements SwitchReader {
            /** @param \Closure(): bool $on */
            public function __construct(private readonly \Closure $on)
            {
            }

            public function isOn(OperatingSwitch $switch, string $scope = ''): bool
            {
                return $switch === OperatingSwitch::AddFunds && $scope === '' && ($this->on)();
            }
        };

        return new CreditTopUps($this->store, $this->attempts, $this->billing, $this->fees, $switches, AuditFixtures::trail($this->audit), new MutableClock(new \DateTimeImmutable('2026-12-26T10:00:00Z')), 'staging', new TopUpLimitAlert($this->staff, $this->outbox, $this->limiter, new RecordingLogger()));
    }

    /** @return array{payment_id: string, replayed: bool} */
    private function start(int $amount = 1_000_000, string $gateway = 'paystack', string $key = self::KEY, string $identity = self::ALICE_ID): array
    {
        return $this->topUps()->start($identity, self::ALICE, $amount, $gateway, $key, ClientContext::ip('192.0.2.10'));
    }

    private function refusal(\Closure $call): string
    {
        try {
            $call();
        } catch (PaymentRefused $e) {
            return $e->reason;
        }
        self::fail('Expected the top-up to be refused.');
    }

    public function testATopUpIsRecordedWithOurCurrencyAndTheFeeOnTop(): void
    {
        $this->fees->save(Gateway::Paystack, Currency::NGN, new PaymentFeeRule(true, 150, 10_000, 250_000, 200_000), 'staff', new \DateTimeImmutable('2026-12-26T09:00:00Z'));

        $started = $this->start();

        self::assertFalse($started['replayed']);
        $topUp = $this->store->created[0];
        self::assertSame([1_000_000, 'NGN'], [$topUp->credit->minorUnits, $topUp->credit->currency->value], 'TF-7: ten thousand naira gives ten thousand naira');
        self::assertGreaterThan(0, $topUp->fee->minorUnits);
        self::assertSame(1_000_000 + $topUp->fee->minorUnits, $this->attempts->attempts[$started['payment_id']]['attempt']->amount->minorUnits);
        self::assertSame([AuditEventType::PAYMENT_STARTED], $this->audit->types());
        $shown = $this->topUps()->options(self::ALICE_ID, self::ALICE, 1_000_000);
        self::assertContains(['gateway' => 'paystack', 'fee' => $topUp->fee->minorUnits, 'total' => 1_000_000 + $topUp->fee->minorUnits], $shown['fees']);
    }

    public function testTheSameKeyGivesTheSamePaymentAndNothingElse(): void
    {
        $first = $this->start();
        $this->on = false;
        self::assertSame(['payment_id' => $first['payment_id'], 'replayed' => true], $this->start(), 'PT-96: a started top-up is still answered');
        self::assertSame(PaymentRefused::KEY_REUSED, $this->refusal(fn () => $this->start(2_000_000)));
        self::assertSame(PaymentRefused::KEY_REUSED, $this->refusal(fn () => $this->start(gateway: 'flutterwave')));
        self::assertSame(PaymentRefused::KEY_INVALID, $this->refusal(fn () => $this->start(key: 'short')));
        self::assertCount(1, $this->store->created);
    }

    public function testTheSwitchStopsNewTopUpsAndTheOffer(): void
    {
        $this->on = false;

        self::assertSame(PaymentRefused::ADD_FUNDS_OFF, $this->refusal(fn () => $this->start()));
        $options = $this->topUps()->options(self::ALICE_ID, self::ALICE, 1_000_000);
        self::assertSame([false, [], []], [$options['enabled'], $options['gateways'], $options['fees']]);
        self::assertSame([], $this->store->created);
    }

    public function testOnlyAMemberWhoMayPayAndOnlyWithBillingDetails(): void
    {
        self::assertSame(PaymentRefused::NOT_OWNER, $this->refusal(fn () => $this->start(identity: self::BOB_ID)));
        self::assertSame(PaymentRefused::NOT_OWNER, $this->refusal(fn () => $this->topUps()->options(self::BOB_ID, self::ALICE, null)));
        $this->billing = new InMemoryBillingStore();
        $this->billing->owners = [self::ALICE => self::ALICE_ID];
        self::assertSame(PaymentRefused::BILLING_DETAILS, $this->refusal(fn () => $this->start()));
    }

    /** @return iterable<string, array{Currency, int, bool}> */
    public static function amounts(): iterable
    {
        yield 'under ₦1,000' => [Currency::NGN, 99_999, false];
        yield '₦1,000' => [Currency::NGN, 100_000, true];
        yield '₦500,000' => [Currency::NGN, 50_000_000, true];
        yield 'over ₦500,000' => [Currency::NGN, 50_000_001, false];
        yield 'negative' => [Currency::NGN, -100_000, false];
        yield 'under $5' => [Currency::USD, 499, false];
        yield '$5' => [Currency::USD, 500, true];
        yield '$500' => [Currency::USD, 50_000, true];
        yield 'over $500' => [Currency::USD, 50_001, false];
    }

    #[DataProvider('amounts')]
    public function testTheAmountIsWithinTheLimits(Currency $currency, int $amount, bool $allowed): void
    {
        $this->bill($currency);
        if ($allowed && Gateway::Paystack->collects($currency)) {
            $this->start($amount);
            self::assertSame($currency, $this->store->created[0]->credit->currency);

            return;
        }
        // No gateway collects dollars yet: an amount within the limits still cannot be paid.
        self::assertSame($allowed ? PaymentRefused::GATEWAY_UNAVAILABLE : PaymentRefused::TOP_UP_AMOUNT, $this->refusal(fn () => $this->start($amount)));
    }

    public function testAGatewayThatIsNotConnectedIsRefused(): void
    {
        $this->attempts->connected['staging'] = [Gateway::Flutterwave];

        self::assertSame(PaymentRefused::GATEWAY_UNAVAILABLE, $this->refusal(fn () => $this->start()));
        self::assertSame(PaymentRefused::GATEWAY_UNAVAILABLE, $this->refusal(fn () => $this->start(gateway: 'other')));
    }

    /** PT-92. */
    public function testALimitReachedIsOnRecord(): void
    {
        $this->store->refuse = new PaymentRefused(PaymentRefused::TOO_MANY, 3600);

        self::assertSame(PaymentRefused::TOO_MANY, $this->refusal(fn () => $this->start()));
        self::assertSame([AuditEventType::PAYMENT_TOP_UP_REFUSED], $this->audit->types());
        self::assertSame('too_many_attempts', $this->audit->events[0]->details['reason']);
        self::assertSame([['billing@example.test', EmailTemplates::BILLING_TOP_UP_LIMIT, self::ALICE]], array_map(static fn (array $q): array => [$q['to'], $q['template'], $q['parameters']['account'] ?? ''], $this->outbox->queued));

        $this->store->refuse = new PaymentRefused(PaymentRefused::CREDIT_LIMIT);
        self::assertSame(PaymentRefused::CREDIT_LIMIT, $this->refusal(fn () => $this->start()));
        self::assertCount(1, $this->outbox->queued, 'reaching the ceiling alarms nobody');
    }

    /** TF-3. */
    public function testTheRoomLeftUnderEachLimit(): void
    {
        $naira = TopUpLimits::for(Currency::NGN);
        self::assertSame(50_000_000, $naira->room(0, 0, 0));
        self::assertSame(20_000_000, $naira->room(80_000_000, 0, 0), 'ceiling');
        self::assertSame(10_000_000, $naira->room(60_000_000, 30_000_000, 30_000_000), 'open top-ups count');
        self::assertSame(5_000_000, $naira->room(0, 0, 95_000_000), 'day');
        self::assertSame(100_000, $naira->room(99_900_000, 0, 0));
        self::assertSame(0, $naira->room(99_900_001, 0, 0), 'less than the smallest top-up is nothing');
        self::assertSame(0, $naira->room(150_000_000, 0, 0), 'refunds may take credit over the ceiling');
        self::assertSame(100_000, TopUpLimits::for(Currency::USD)->held);
    }

    /** TF-6: the entry balances and the fee is not credit. */
    public function testThePosting(): void
    {
        $entry = Postings::creditTopUp(str_repeat('e', 32), 'a1', self::ALICE, Gateway::Paystack, Money::of(1_025_381, 'NGN'), new \DateTimeImmutable('2026-12-26T10:00:00Z'), 25_381);

        self::assertSame('credit_topup:a1', $entry->sourceKey);
        self::assertSame(
            [['clearing_paystack', 1_025_381, 0], ['customer_credit', 0, 1_000_000], ['payment_surcharges', 0, 25_381]],
            array_map(static fn (JournalLine $line): array => [$line->account->value, $line->debitMinor, $line->creditMinor], $entry->lines),
        );
    }
}
