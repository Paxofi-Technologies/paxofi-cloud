<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\NewCreditTopUp;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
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

/** Two accounts on MySQL and what tops up, spends and refunds their credit. */
abstract class CreditIntegrationTestCase extends IntegrationTestCase
{
    protected const string ALICE = 'd1000000000000000000000000000001';
    protected const string ALICE_ID = 'd2000000000000000000000000000001';
    protected const string BOB = 'd1000000000000000000000000000002';

    protected MysqlCreditTopUpStore $topUps;
    protected MysqlPaymentAttemptStore $attempts;
    protected MysqlAccountCredit $credit;
    protected MysqlRefundStore $refunds;
    protected MysqlLedger $ledger;
    protected \DateTimeImmutable $now;
    protected int $keys = 0;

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

    protected function topUp(int $amount = 1_000_000, int $fee = 0, ?\DateTimeImmutable $at = null, ?string $key = null, string $account = self::ALICE, string $currency = 'NGN'): NewCreditTopUp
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
    protected function pending(NewCreditTopUp $topUp): NewCreditTopUp
    {
        $this->topUps->create($topUp);
        $this->attempts->markCheckoutReady($topUp->attemptId, 'https://checkout.paystack.com/x', $topUp->createdAt, $topUp->createdAt->modify('+2 minutes'));

        return $topUp;
    }

    protected static function verified(NewCreditTopUp $topUp, int $paid, string $currency = 'NGN', ?int $gatewayFee = null, string $tx = '9001'): GatewayVerification
    {
        return new GatewayVerification($topUp->reference, PaymentOutcome::Succeeded, Money::of($paid, $currency), $tx, null, $gatewayFee === null ? null : Money::of($gatewayFee, $currency));
    }

    protected function refusal(NewCreditTopUp $topUp): string
    {
        try {
            $this->topUps->create($topUp);
        } catch (PaymentRefused $e) {
            return $e->reason;
        }
        self::fail('Expected the top-up to be refused.');
    }

    protected static function column(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    protected function credited(): int
    {
        return $this->credit->available(self::ALICE, Currency::NGN);
    }
}
