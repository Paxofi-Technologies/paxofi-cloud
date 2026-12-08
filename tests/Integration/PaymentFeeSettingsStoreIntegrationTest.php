<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentFeeRule;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentFeeSettingsStore;
use PDOException;

/** Migration 0031 and MysqlPaymentFeeSettingsStore on MySQL 8.4 (THREAT-MODEL-PAYMENTS.md PY-20, PT-28). */
final class PaymentFeeSettingsStoreIntegrationTest extends IntegrationTestCase
{
    private const string STAFF = 'a1000000000000000000000000000001';

    private MysqlPaymentFeeSettingsStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, 'cat@example.test', ?, 'Cat', 'active', NOW(6), ?)")
            ->execute([self::STAFF, hash('sha256', 'cat@example.test'), random_bytes(32)]);
        $this->store = new MysqlPaymentFeeSettingsStore($connection, $repository);
    }

    public function testOffUntilSavedThenReadsBackAndUpdatesInPlace(): void
    {
        self::assertEquals(PaymentFeeRule::off(), $this->store->rule(Gateway::Paystack, Currency::NGN));
        self::assertSame([], $this->store->all());
        $at = new \DateTimeImmutable('2026-12-08T12:00:00.123456Z');

        $rule = new PaymentFeeRule(true, 150, 10_000, 250_000, 200_000);
        $this->store->save(Gateway::Paystack, Currency::NGN, $rule, self::STAFF, $at);
        self::assertEquals($rule, $this->store->rule(Gateway::Paystack, Currency::NGN));
        self::assertEquals(PaymentFeeRule::off(), $this->store->rule(Gateway::Flutterwave, Currency::NGN));

        $changed = new PaymentFeeRule(false, 0, 0, null, null);
        $this->store->save(Gateway::Paystack, Currency::NGN, $changed, self::STAFF, $at->modify('+1 hour'));
        self::assertEquals($changed, $this->store->rule(Gateway::Paystack, Currency::NGN));

        $all = $this->store->all();
        self::assertCount(1, $all);
        self::assertSame(Gateway::Paystack, $all[0]['gateway']);
        self::assertSame(Currency::NGN, $all[0]['currency']);
        self::assertSame(self::STAFF, $all[0]['updated_by']);
        self::assertSame('2026-12-08T13:00:00.123456+00:00', $all[0]['updated_at']->format('Y-m-d\TH:i:s.uP'));
    }

    public function testTheDatabaseRefusesSettingsOutsideTheBounds(): void
    {
        $refused = 0;
        foreach ([
            "('paystack', 'NGN', 1, 501, 0, NULL, NULL)",
            "('paystack', 'NGN', 1, 0, 50001, NULL, NULL)",
            "('paystack', 'NGN', 1, 0, 0, 10000001, NULL)",
            "('paystack', 'NGN', 1, 0, 0, NULL, 0)",
            "('paystack', 'NGN', 1, 0, 0, NULL, 1000001)",
            "('stripe', 'NGN', 1, 0, 0, NULL, NULL)",
            "('paystack', 'EUR', 1, 0, 0, NULL, NULL)",
        ] as $values) {
            try {
                self::pdo()->exec('INSERT INTO payment_fee_settings (gateway, currency, enabled, percent_bp, flat_minor, flat_waived_below_minor, cap_minor, updated_by, updated_at) VALUES '
                    . substr($values, 0, -1) . ", '" . self::STAFF . "', NOW(6))");
            } catch (PDOException) {
                ++$refused;
            }
        }
        self::assertSame(7, $refused);
    }
}
