<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Payments;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Application\Payments\PaymentNotices;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Application\Payments\Transfers\BankTransferAccounts;
use PaxofiCloud\Application\Payments\Transfers\BankTransferReceipts;
use PaxofiCloud\Application\Payments\Transfers\IssuedTransferAccount;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountIssuer;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountRequest;
use PaxofiCloud\Application\Payments\Transfers\TransferAccountToIssue;
use PaxofiCloud\Application\Payments\Transfers\TransferAlerts;
use PaxofiCloud\Application\Payments\Transfers\TransferPlacement;
use PaxofiCloud\Application\Payments\Transfers\TransferToCheck;
use PaxofiCloud\Application\Payments\Transfers\TransferVerification;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedSwitchReader;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryBankTransferStore;
use PaxofiCloud\Tests\Support\InMemoryBillingStore;
use PaxofiCloud\Tests\Support\InMemoryPaymentAttemptStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedBankTransferGateway;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md §21: BT-1, BT-4 to BT-10, BT-13, BT-15; PT-102, PT-106, PT-108, PT-111. */
final class BankTransferRulesTest extends TestCase
{
    private const string ALICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ALICE_ID = '11111111111111111111111111111111';
    private const string BOB_ID = '22222222222222222222222222222222';
    private const string TRANSFER = 'cccccccccccccccccccccccccccccccc';

    private InMemoryBankTransferStore $store;
    private InMemoryBillingStore $billing;
    private InMemoryAuditLog $audit;
    private InMemoryStaffDirectory $staff;
    private RecordingOutbox $outbox;
    private ScriptedRateLimiter $limiter;
    private ScriptedBankTransferGateway $gateway;
    private InMemoryPaymentAttemptStore $attempts;
    private MutableClock $clock;
    private bool $on = true;

    protected function setUp(): void
    {
        $this->store = new InMemoryBankTransferStore();
        $this->billing = new InMemoryBillingStore();
        $this->billing->owners = [self::ALICE => self::ALICE_ID];
        $this->bill(Currency::NGN);
        $this->audit = new InMemoryAuditLog();
        $this->staff = new InMemoryStaffDirectory();
        $this->staff->add('b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0', 'active', StaffRole::Billing);
        $this->staff->profiles['b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0'] = ['email' => 'billing@example.test', 'full_name' => 'Bola Billing'];
        $this->outbox = new RecordingOutbox();
        $this->limiter = new ScriptedRateLimiter();
        $this->gateway = new ScriptedBankTransferGateway();
        $this->attempts = new InMemoryPaymentAttemptStore();
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-01-01T10:00:00Z'));
    }

    private function bill(Currency $currency): void
    {
        $this->billing->save(self::ALICE, BillingDetails::fromInput([
            'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]), $currency, new \DateTimeImmutable('2027-01-01T09:00:00Z'));
    }

    private function accounts(): BankTransferAccounts
    {
        $switches = $this->on ? new FixedSwitchReader(OperatingSwitch::BankTransferAccounts) : new FixedSwitchReader();

        return new BankTransferAccounts($this->store, $this->billing, $switches, $this->limiter, AuditFixtures::trail($this->audit), $this->clock);
    }

    private function issuer(): TransferAccountIssuer
    {
        return new TransferAccountIssuer($this->store, $this->gateway, AuditFixtures::trail($this->audit), $this->clock, new RecordingLogger());
    }

    private function receipts(): BankTransferReceipts
    {
        return new BankTransferReceipts(
            $this->store,
            $this->gateway,
            AuditFixtures::trail($this->audit),
            $this->clock,
            new RecordingLogger(),
            new PaymentNotices($this->attempts, $this->staff, $this->outbox, new RecordingLogger()),
            new TransferAlerts($this->staff, $this->outbox, $this->limiter, new RecordingLogger()),
        );
    }

    private function refusal(\Closure $call): string
    {
        try {
            $call();
        } catch (PaymentRefused $e) {
            return $e->reason;
        }
        self::fail('Expected a refusal.');
    }

    private function request(string $identity = self::ALICE_ID): void
    {
        $this->accounts()->request($identity, self::ALICE, ClientContext::ip('192.0.2.10'));
    }

    public function testAMemberWhoMayPayAsksOnceAndTheRequestIsAudited(): void
    {
        self::assertSame(['enabled' => true, 'state' => 'none', 'account_number' => null, 'account_name' => null, 'bank_name' => null, 'currency_ok' => true], $this->accounts()->show(self::ALICE_ID, self::ALICE));

        $this->request();

        self::assertSame('requested', $this->accounts()->show(self::ALICE_ID, self::ALICE)['state']);
        self::assertSame([AuditEventType::PAYMENT_TRANSFER_ACCOUNT_REQUESTED], $this->audit->types());
        self::assertSame(PaymentRefused::TRANSFER_ACCOUNT_EXISTS, $this->refusal(fn () => $this->request()));
    }

    public function testSomeoneOfAnotherAccountCanNeitherSeeNorAsk(): void
    {
        self::assertSame(PaymentRefused::NOT_OWNER, $this->refusal(fn () => $this->accounts()->show(self::BOB_ID, self::ALICE)));
        self::assertSame(PaymentRefused::NOT_OWNER, $this->refusal(fn () => $this->request(self::BOB_ID)));
        self::assertSame([], $this->store->accounts);
    }

    public function testTheSwitchAndTheCurrencyDecideWhetherANewNumberCanBeAsked(): void
    {
        $this->on = false;
        self::assertSame(PaymentRefused::TRANSFER_ACCOUNTS_OFF, $this->refusal(fn () => $this->request()));
        $this->on = true;
        $this->bill(Currency::USD);
        self::assertFalse($this->accounts()->show(self::ALICE_ID, self::ALICE)['currency_ok']);
        self::assertSame(PaymentRefused::TRANSFER_CURRENCY, $this->refusal(fn () => $this->request()));
    }

    public function testANumberAlreadyGivenOutIsShownEvenWithTheSwitchOff(): void
    {
        $this->store->accounts[self::ALICE] = ['state' => 'active', 'account_number' => '9930000902', 'account_name' => 'PAXOFICLOUD/ALICE TEST', 'bank_name' => 'Test Bank', 'failure_reason' => null];
        $this->on = false;

        $shown = $this->accounts()->show(self::ALICE_ID, self::ALICE);

        self::assertSame([false, 'active', '9930000902', 'Test Bank'], [$shown['enabled'], $shown['state'], $shown['account_number'], $shown['bank_name']]);
    }

    public function testAskingIsLimitedPerAccount(): void
    {
        $this->store->accounts[self::ALICE] = ['state' => 'failed', 'account_number' => null, 'account_name' => null, 'bank_name' => null, 'failure_reason' => 'rejected'];
        for ($i = 0; $i < BankTransferAccounts::REQUESTS_PER_HOUR; $i++) {
            $this->store->accounts[self::ALICE]['state'] = 'failed';
            $this->request();
        }
        $this->store->accounts[self::ALICE]['state'] = 'failed';
        self::assertSame(PaymentRefused::TOO_MANY, $this->refusal(fn () => $this->request()));
    }

    private static function claim(int $tries = 0, ?string $refusal = null): TransferAccountToIssue
    {
        return new TransferAccountToIssue(self::TRANSFER, self::ALICE, self::ALICE_ID, $tries, $refusal === null ? new TransferAccountRequest('alice@example.test', 'Alice', 'Test', '+2348000000000') : null, $refusal);
    }

    public function testTheWorkerStoresWhatPaystackGaveAndAuditsIt(): void
    {
        $this->store->toIssue = [self::claim()];
        $this->gateway->opened = [new IssuedTransferAccount('CUS_kpb3qj71u1m0rw8', '253', '9930000902', 'PAXOFICLOUD/ALICE TEST', 'Test Bank')];

        self::assertSame(1, $this->issuer()->runOnce());

        self::assertSame('9930000902', $this->store->issued[self::TRANSFER]->accountNumber);
        self::assertSame([AuditEventType::PAYMENT_TRANSFER_ACCOUNT_ISSUED], $this->audit->types());
    }

    public function testAnOutageIsTriedAgainButARefusalOrTheLastTryEndsIt(): void
    {
        $this->store->toIssue = [self::claim(), self::claim(), self::claim(TransferAccountIssuer::MAX_TRIES - 1), self::claim(refusal: 'account_currency')];
        $this->gateway->opened = [new GatewayUnavailable('transport'), new GatewayUnavailable('rejected'), new GatewayUnavailable('transport')];

        $this->issuer()->runOnce();

        self::assertSame([self::TRANSFER], $this->store->later);
        self::assertSame('account_currency', $this->store->failures[self::TRANSFER]);
        self::assertCount(3, $this->gateway->requests, 'a claim the store refused is never sent to Paystack');
        self::assertSame(array_fill(0, 3, AuditEventType::PAYMENT_TRANSFER_ACCOUNT_FAILED), $this->audit->types());
    }

    private function due(int $checks = 0): void
    {
        $this->store->due = [new TransferToCheck(self::TRANSFER, 'T100', $checks, new \DateTimeImmutable('2027-01-01T10:00:00Z'))];
    }

    private static function confirmed(): TransferVerification
    {
        return new TransferVerification('T100', PaymentOutcome::Succeeded, new Money(2_500_000, Currency::NGN), '4099260516', 'dedicated_nuban', 'CUS_kpb3qj71u1m0rw8', '9930000902');
    }

    public function testACreditedTransferIsAuditedAndTheOwnerGetsTheReceipt(): void
    {
        $reference = PaymentReference::generate($this->clock->now());
        $this->attempts->notices['a1'] = ['invoice_number' => 'PXT-2027-000001', 'fee_minor' => 0, 'owner_email' => 'alice@example.test', 'owner_name' => 'Alice Test'];
        $this->store->placement = TransferPlacement::credited(self::ALICE, 'a1', $reference->value, 'PXT-2027-000001', false);
        $this->gateway->verified = [self::confirmed()];
        $this->due();

        self::assertSame(1, $this->receipts()->runOnce());

        self::assertSame([AuditEventType::PAYMENT_TOPPED_UP], $this->audit->types());
        self::assertSame('transfer', $this->audit->events[0]->details['via'] ?? null);
        self::assertSame([EmailTemplates::CREDIT_ADDED], array_column($this->outbox->queued, 'template'));
        self::assertSame('2500000', $this->outbox->queued[0]['parameters']['credit_minor']);
    }

    public function testMoneyPastTheLimitsTellsBillingOnce(): void
    {
        $reference = PaymentReference::generate($this->clock->now())->value;
        foreach ([1, 2] as $i) {
            $this->store->placement = TransferPlacement::credited(self::ALICE, 'a' . $i, $reference, 'PXT-2027-00000' . $i, true);
            $this->gateway->verified = [self::confirmed()];
            $this->due();
            $this->receipts()->runOnce();
        }

        $alerts = array_values(array_filter($this->outbox->queued, static fn (array $m): bool => $m['template'] === EmailTemplates::BILLING_TRANSFER_REVIEW));
        self::assertCount(1, $alerts);
        self::assertSame(['over_limit', self::ALICE], [$alerts[0]['parameters']['kind'], $alerts[0]['parameters']['account']]);
    }

    public function testATransferThatCannotBePlacedTellsBillingWithoutTheSendersDetails(): void
    {
        $this->store->placement = TransferPlacement::unplaced('unknown_customer');
        $this->gateway->verified = [self::confirmed()];
        $this->due();

        $this->receipts()->runOnce();

        self::assertSame([AuditEventType::PAYMENT_TRANSFER_UNPLACED], $this->audit->types());
        self::assertSame(['kind' => 'unplaced', 'transfer' => self::TRANSFER, 'reference' => 'T100', 'reason' => 'unknown_customer'], array_diff_key($this->outbox->queued[0]['parameters'], ['name' => 1]));
    }

    public function testAWebhookAloneMovesNoMoneyAndAnUnansweredCheckWaitsForTheNextOne(): void
    {
        // PT-102: Paystack does not confirm it, so nothing is placed.
        $this->gateway->verified = [new TransferVerification('T100', PaymentOutcome::NotFound)];
        $this->due();
        $this->receipts()->runOnce();
        self::assertSame([], $this->store->placed);
        self::assertSame('2027-01-01T10:01:00+00:00', $this->store->rescheduled[self::TRANSFER]);

        $this->gateway->verified = [new GatewayUnavailable('transport')];
        $this->due(count(BankTransferReceipts::SCHEDULE_SECONDS) - 1);
        $this->receipts()->runOnce();
        self::assertSame('unanswered', $this->store->unresolved[self::TRANSFER]);
        self::assertSame([AuditEventType::PAYMENT_TRANSFER_UNRESOLVED], $this->audit->types());
        self::assertSame('unresolved', $this->outbox->queued[0]['parameters']['kind']);
    }
}
