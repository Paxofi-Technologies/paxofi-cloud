<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Contracts\DuplicateIdempotencyKey;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\NewCreditTopUp;
use PaxofiCloud\Application\Payments\NewRefund;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Application\Payments\RefundRefused;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Ledger\LedgerAccount;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentAttemptState;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Payments\RefundDestination;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Infrastructure\Billing\MysqlBillingStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Payments\MysqlAccountCredit;
use PaxofiCloud\Infrastructure\Payments\MysqlCreditTopUpStore;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentAttemptStore;
use PaxofiCloud\Infrastructure\Payments\MysqlRefundStore;

/** Migration 0088 and adding funds on MySQL 8.4 (THREAT-MODEL-PAYMENTS.md TF-2 to TF-6; PT-89, PT-90, PT-94, PT-96). */
final class CreditTopUpIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string ALICE_ID = 'd2000000000000000000000000000001';
    private const string BOB = 'd1000000000000000000000000000002';

    private MysqlCreditTopUpStore $topUps;
    private MysqlPaymentAttemptStore $attempts;
    private MysqlAccountCredit $credit;
    private MysqlRefundStore $refunds;
    private MysqlLedger $ledger;
    private \DateTimeImmutable $now;
    private int $keys = 0;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $pdo = self::pdo();
        foreach ([self::ALICE, self::BOB] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Test')")->execute([$account]);
        }
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'alice@example.test', ?, 'Alice', '+2348000000000', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))")
            ->execute([self::ALICE_ID, hash('sha256', 'alice@example.test')]);
        $this->now = new \DateTimeImmutable('2026-12-26 10:00:00 UTC');
        $billing = new MysqlBillingStore($connection, $repository);
        foreach ([self::ALICE, self::BOB] as $account) {
            $billing->save($account, BillingDetails::fromInput([
                'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
            ]), Currency::NGN, $this->now);
        }
        $this->ledger = new MysqlLedger($connection, $repository, $transactions);
        $this->topUps = new MysqlCreditTopUpStore($connection, $repository, $transactions);
        $this->attempts = new MysqlPaymentAttemptStore($connection, $repository, $transactions, $this->ledger);
        $this->credit = new MysqlAccountCredit($connection, $repository, $transactions, $this->ledger);
        $this->refunds = new MysqlRefundStore($connection, $repository, $transactions, $this->ledger);
    }

    private function topUp(int $amount = 1_000_000, int $fee = 0, ?\DateTimeImmutable $at = null, ?string $key = null, string $account = self::ALICE, string $currency = 'NGN'): NewCreditTopUp
    {
        $key ??= sprintf('topup-key-%09d', ++$this->keys);

        return new NewCreditTopUp(
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
            PaymentReference::generate($at ?? $this->now),
            $account,
            self::ALICE_ID,
            Gateway::Paystack,
            Money::of($amount, $currency),
            Money::of($fee, $currency),
            $key,
            hash('sha256', $key),
            $at ?? $this->now,
        );
    }

    /** Starts a top-up and takes it to the gateway's page. */
    private function pending(NewCreditTopUp $topUp): NewCreditTopUp
    {
        $this->topUps->create($topUp);
        $this->attempts->markCheckoutReady($topUp->attemptId, 'https://checkout.paystack.com/x', $topUp->createdAt, $topUp->createdAt->modify('+2 minutes'));

        return $topUp;
    }

    private static function verified(NewCreditTopUp $topUp, int $paid, string $currency = 'NGN', ?int $gatewayFee = null, string $tx = '9001'): GatewayVerification
    {
        return new GatewayVerification($topUp->reference, PaymentOutcome::Succeeded, Money::of($paid, $currency), $tx, null, $gatewayFee === null ? null : Money::of($gatewayFee, $currency));
    }

    private function refusal(NewCreditTopUp $topUp): string
    {
        try {
            $this->topUps->create($topUp);
        } catch (PaymentRefused $e) {
            return $e->reason;
        }
        self::fail('Expected the top-up to be refused.');
    }

    private static function column(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    private function credited(): int
    {
        return $this->credit->available(self::ALICE, Currency::NGN);
    }

    public function testCreditIsAddedOnceAndOnlyWhenTheGatewayConfirms(): void
    {
        $topUp = $this->pending($this->topUp(1_000_000, 25_381));
        self::assertSame(0, $this->credited(), 'PT-89: starting, or coming back from the gateway, adds nothing');

        self::assertSame('topped_up', $this->attempts->recordSuccess($topUp->attemptId, self::verified($topUp, 1_025_381, gatewayFee: 25_381), $this->now));
        self::assertNull($this->attempts->recordSuccess($topUp->attemptId, self::verified($topUp, 1_025_381, gatewayFee: 25_381), $this->now), 'a repeat adds nothing');

        self::assertSame(1_000_000, $this->credited(), 'TF-7: the fee is not credit');
        self::assertSame(-25_381, $this->ledger->balance(LedgerAccount::PaymentSurcharges, Currency::NGN));
        self::assertSame(1_000_000, $this->ledger->balance(LedgerAccount::ClearingPaystack, Currency::NGN));
        self::assertSame(0, $this->credit->available(self::BOB, Currency::NGN));
        self::assertSame(1, self::column("SELECT COUNT(*) FROM journal_entries WHERE kind = 'credit_topup'"));

        $open = $this->topUp(200_000, at: $this->now->modify('+1 minute'));
        $this->topUps->create($open);
        $failed = $this->topUp(300_000);
        $this->topUps->create($failed);
        $this->attempts->markFailed($failed->attemptId, 'gateway_down', $this->now);
        self::assertSame(
            [['PXT-2026-000002', 'open', 200_000, 0], ['PXT-2026-000001', 'added', 1_000_000, 25_381]],
            array_map(static fn (array $r): array => [$r['number'], $r['state'], $r['credit'], $r['fee']], $this->topUps->recent(self::ALICE, 50)),
            'TF-8: Billing lists what was paid or is open, not what came to nothing',
        );
        self::assertSame([], $this->topUps->recent(self::BOB, 50));
    }

    public function testADifferentAmountAddsNoCredit(): void
    {
        $topUp = $this->pending($this->topUp());

        self::assertTrue($this->attempts->recordMismatch($topUp->attemptId, self::verified($topUp, 100), $this->now));

        self::assertSame(0, $this->credited(), 'PT-90');
        self::assertSame(-100, $this->ledger->balance(LedgerAccount::UnallocatedReceipts, Currency::NGN));
        self::assertSame('amount_mismatch', $this->attempts->find(self::ALICE, $topUp->attemptId)['state'] ?? null);
        self::assertSame('PXT-2026-000001', $this->attempts->noticeDetails($topUp->attemptId)['invoice_number'] ?? null);
    }

    public function testThePaymentGoesTheSameWayAsAnInvoicePayment(): void
    {
        $topUp = $this->topUp(1_000_000, 5_000);
        self::assertSame('PXT-2026-000001', $this->topUps->create($topUp));

        $claimed = $this->attempts->claimNext($this->now);
        self::assertNotNull($claimed);
        self::assertSame([$topUp->attemptId, 'PXT-2026-000001', 1_005_000, 'alice@example.test'], [$claimed->id, $claimed->invoiceNumber, $claimed->amount->minorUnits, $claimed->payerEmail]);
        $this->attempts->markCheckoutReady($topUp->attemptId, 'https://checkout.paystack.com/x', $this->now, $this->now);
        self::assertCount(1, $this->attempts->dueForCheck($this->now, 10));

        $row = $this->attempts->find(self::ALICE, $topUp->attemptId);
        self::assertNotNull($row);
        self::assertSame([null, null, 'PXT-2026-000001', 5_000], [$row['invoice_number'], $row['order_id'], $row['topup_number'], $row['fee']]);
        self::assertNull($this->attempts->find(self::BOB, $topUp->attemptId), 'PT-91');
        self::assertSame(0, self::column('SELECT COUNT(*) FROM invoices'), 'TF-4: nothing is sold');
        self::assertNotNull(self::column("SELECT currency_locked_at FROM account_billing_details WHERE account_id = '" . self::ALICE . "'"), 'TF-2: the currency is fixed');
    }

    /** TF-3: open top-ups count, failed ones free their room again. */
    public function testTheCeilingCountsWhatIsHeldAndOpen(): void
    {
        $first = $this->pending($this->topUp(50_000_000));
        $this->attempts->recordSuccess($first->attemptId, self::verified($first, 50_000_000), $this->now);
        $later = $this->now->modify('+2 days');
        $second = $this->topUp(40_000_000, at: $later);
        $this->topUps->create($second);

        self::assertSame(10_000_000, $this->topUps->standing(self::ALICE, Currency::NGN, $later)->room);
        self::assertSame(PaymentRefused::CREDIT_LIMIT, $this->refusal($this->topUp(10_000_001, at: $later)));
        $this->attempts->markFailed($second->attemptId, 'gateway_down', $later);
        self::assertSame(50_000_000, $this->topUps->standing(self::ALICE, Currency::NGN, $later)->room);
        $this->topUps->create($this->topUp(50_000_000, at: $later));
        self::assertSame(0, $this->topUps->standing(self::ALICE, Currency::NGN, $later)->room);
    }

    public function testTheDayAndHourLimits(): void
    {
        foreach ([50_000_000, 30_000_000] as $i => $amount) {
            $topUp = $this->pending($this->topUp($amount));
            $this->attempts->recordSuccess($topUp->attemptId, self::verified($topUp, $amount, tx: '90' . $i), $this->now);
        }
        // The credit is spent; the day's limit still counts what was added.
        self::pdo()->exec("UPDATE journal_lines SET credit_minor = 1 WHERE account_code = 'customer_credit'");
        self::assertSame(20_000_000, $this->topUps->standing(self::ALICE, Currency::NGN, $this->now)->room);
        self::assertSame(50_000_000, $this->topUps->standing(self::ALICE, Currency::NGN, $this->now->modify('+25 hours'))->room);

        foreach ([1, 2, 3] as $minutes) {
            $small = $this->topUp(100_000, at: $this->now->modify('+' . $minutes . ' minutes'));
            $this->topUps->create($small);
            $this->attempts->markFailed($small->attemptId, 'gateway_down', $this->now);
        }
        self::assertSame(PaymentRefused::TOO_MANY, $this->refusal($this->topUp(100_000, at: $this->now->modify('+4 minutes'))), 'PT-92: failed tries count');
        $this->topUps->create($this->topUp(100_000, at: $this->now->modify('+70 minutes')));
        self::assertSame(6, self::column('SELECT COUNT(*) FROM credit_topups'));
    }

    public function testAKeyIsUsedOnceEvenAtTheLimit(): void
    {
        $this->topUps->create($this->topUp(50_000_000, key: str_repeat('k', 20)));

        $this->expectException(DuplicateIdempotencyKey::class);
        $this->topUps->create($this->topUp(50_000_000, key: str_repeat('k', 20)));
    }

    public function testAnUnconfirmedEmailOrAnotherCurrencyIsRefused(): void
    {
        self::assertSame(PaymentRefused::BILLING_DETAILS, $this->refusal($this->topUp(5_000, currency: 'USD')));
        self::pdo()->exec("UPDATE identities SET status = 'pending_verification', verified_at = NULL");
        self::assertSame(PaymentRefused::EMAIL_UNCONFIRMED, $this->refusal($this->topUp()));
        self::assertSame(0, self::column('SELECT COUNT(*) FROM credit_topups'));
        self::assertNull(self::column("SELECT currency_locked_at FROM account_billing_details WHERE account_id = '" . self::ALICE . "'"), 'a refused top-up fixes nothing');
    }

    public function testAnAttemptPaysForExactlyOneThing(): void
    {
        $topUp = $this->topUp();
        $this->topUps->create($topUp);

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('chk_payment_attempts_subject');
        self::pdo()->exec('UPDATE payment_attempts SET topup_id = NULL');
    }

    /** TF-10 comes in build step 4: until then the invoice refund path does not touch a top-up. */
    public function testTheInvoiceRefundPathRefusesATopUp(): void
    {
        $topUp = $this->pending($this->topUp());
        $this->attempts->recordSuccess($topUp->attemptId, self::verified($topUp, 1_000_000), $this->now);
        self::assertSame(PaymentAttemptState::Succeeded->value, $this->attempts->find(self::ALICE, $topUp->attemptId)['state'] ?? null);

        $this->expectException(RefundRefused::class);
        $this->expectExceptionMessage(RefundRefused::NOT_FOUND);
        $this->refunds->request(new NewRefund(bin2hex(random_bytes(16)), $topUp->reference, 1_000_000, RefundDestination::Gateway, RefundReason::cases()[0], null, str_repeat('e', 32), $this->now));
    }
}
