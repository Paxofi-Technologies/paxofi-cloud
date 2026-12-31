<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Identity\CustomerTally;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Identity\MysqlCustomerCountSource;

/** The customer count query on MySQL 8.4 (identity §6.38, T-85). */
final class CustomerCountsIntegrationTest extends IntegrationTestCase
{
    /** Midnight on 1 December 2026 in Lagos. */
    private const string MONTH_START = '2026-11-30 23:00:00 UTC';

    private MysqlCustomerCountSource $source;
    private int $orders = 0;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $this->source = new MysqlCustomerCountSource(Resolve::get($container, Repository::class));
    }

    public function testAnEmptyDatabaseCountsNoCustomers(): void
    {
        self::assertEquals(new CustomerTally(0, 0, 0, 0, 0, 0), $this->source->tally(new \DateTimeImmutable(self::MONTH_START)));
    }

    public function testCountsConfirmedSignUpsAndLeavesOutTestAccounts(): void
    {
        // A: signed up this month and paid; the paid order went through fulfilment.
        $this->customer('a', 'active', '2026-12-05 10:00:00', ['fulfilled', 'pending_payment']);
        // B: signed up last month; never paid (an unpaid order, one cancelled before payment and one that expired).
        $this->customer('b', 'active', '2026-11-10 10:00:00', ['pending_payment', 'cancelled', 'expired']);
        // C: suspended, still a customer; a paid order still being fulfilled.
        $this->customer('c', 'suspended', '2026-10-01 10:00:00', ['fulfilling']);
        // D: never confirmed the email: not a customer yet.
        $this->customer('d', 'pending_verification', '2026-12-20 10:00:00', []);
        // E: owns an account on the hosting test list: left out, though it paid this month.
        $account = $this->customer('e', 'active', '2026-12-10 10:00:00', ['paid']);
        self::pdo()->prepare("INSERT INTO hosting_test_customers (account_id, added_by, added_at) VALUES (?, REPEAT('9', 32), NOW(6))")->execute([$account]);
        // F: signed up just before midnight on 30 November in Lagos (22:59 UTC), so last month; a member, not owner, of A's paying account.
        $this->customer('f', 'active', '2026-11-30 22:59:59', []);
        self::pdo()->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'billing')")->execute([self::id('a', 'account'), self::id('f', 'identity')]);
        // G: signed up at the first moment of December in Lagos.
        $this->customer('g', 'active', '2026-11-30 23:00:00', ['failed']);

        $tally = $this->source->tally(new \DateTimeImmutable(self::MONTH_START));

        self::assertEquals(new CustomerTally(
            customers: 5,     // A, B, C, F, G
            newThisMonth: 2,  // A, G
            paid: 3,          // A, C, G (a failed order was paid first)
            suspended: 1,     // C
            unconfirmed: 1,   // D
            testLeftOut: 1,   // E
        ), $tally);
    }

    /**
     * A sign-up with its own personal account and the given orders on it.
     *
     * @param list<string> $orderStatuses
     * @return string the account id
     */
    private function customer(string $key, string $status, string $createdAt, array $orderStatuses): string
    {
        $pdo = self::pdo();
        $identity = self::id($key, 'identity');
        $account = self::id($key, 'account');
        $name = "Customer {$key}";
        $email = "{$key}@example.ng";
        $lookup = hash('sha256', $email);
        $verifiedAt = $status === 'pending_verification' ? null : $createdAt;
        $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', ?)")->execute([$account, $name]);
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at, created_at)
            VALUES (?, ?, ?, ?, '+2348000000000', '\$argon2id\$x', ?, 'v1', ?, ?, ?)")
            ->execute([$identity, $email, $lookup, $name, $status, $createdAt, $verifiedAt, $createdAt]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([$account, $identity]);
        foreach ($orderStatuses as $orderStatus) {
            ++$this->orders;
            $orderId = str_pad(dechex($this->orders), 32, 'c', STR_PAD_LEFT);
            $number = 'PXO-2026-' . str_pad((string) $this->orders, 6, '0', STR_PAD_LEFT);
            $idempotencyKey = 'key-' . str_pad((string) $this->orders, 16, '0', STR_PAD_LEFT);
            $pdo->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                    billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
                VALUES (?, ?, ?, ?, ?, 'NGN', 100, 0, 100, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', ?, REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
                ->execute([$orderId, $number, $account, $identity, $orderStatus, $idempotencyKey]);
        }

        return $account;
    }

    /** A 32-character id, distinct per customer key and kind. */
    private static function id(string $key, string $kind): string
    {
        return substr(hash('sha256', $kind . ':' . $key), 0, 32);
    }
}
