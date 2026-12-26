<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Orders\AdminOrderQuery;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Money\BasisPoints;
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
use PaxofiCloud\Infrastructure\Orders\MysqlAdminOrderSearch;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentAttemptStore;

/** The staff Orders screen on MySQL 8.4 (payments PY-21, PT-33, PT-34, PT-36). */
final class AdminOrderSearchIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string ALICE_ID = 'd2000000000000000000000000000001';
    private const string BOB = 'd1000000000000000000000000000002';
    private const string BOB_ID = 'd2000000000000000000000000000002';

    private MysqlAdminOrderSearch $search;
    private MysqlOrderStore $orders;
    private MysqlPaymentAttemptStore $attempts;
    private BillingDetails $details;
    /** @var array<string, string> order number => id */
    private array $placed = [];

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
        foreach ([[self::ALICE, self::ALICE_ID, 'alice@example.test', 'Alice'], [self::BOB, self::BOB_ID, 'bob@example.test', 'Bob']] as [$account, $identity, $email, $name]) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Test')")->execute([$account]);
            $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
                VALUES (?, ?, ?, ?, '+2348000000000', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))")
                ->execute([$identity, $email, hash('sha256', $email), $name]);
            $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([$account, $identity]);
        }
        $this->details = BillingDetails::fromInput([
            'full_name' => 'Alice Test', 'address_line1' => '1 Secret Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348011112222', 'tin' => '12345678-0001',
        ]);
        $billing = new MysqlBillingStore($connection, $repository);
        $billing->save(self::ALICE, $this->details, Currency::NGN, new \DateTimeImmutable('2026-10-31 09:00:00 UTC'));
        $billing->save(self::BOB, $this->details, Currency::NGN, new \DateTimeImmutable('2026-10-31 09:00:00 UTC'));
        $ledger = new MysqlLedger($connection, $repository, $transactions);
        $this->orders = new MysqlOrderStore($connection, $repository, $transactions, $ledger);
        $this->attempts = new MysqlPaymentAttemptStore($connection, $repository, $transactions, $ledger);
        $this->search = new MysqlAdminOrderSearch($repository);

        // Alice: three orders an hour apart; Bob: one, flagged for review.
        foreach ([1, 2, 3] as $n) {
            $this->place(self::ALICE, self::ALICE_ID, $n, false);
        }
        $this->place(self::BOB, self::BOB_ID, 4, true);
    }

    private function place(string $account, string $identity, int $n, bool $flagged): void
    {
        $id = sprintf('e%031d', $n);
        $at = (new \DateTimeImmutable('2026-10-31 10:00:00 UTC'))->modify('+' . $n . ' hours');
        $this->orders->place(new NewOrder(
            $id, bin2hex(random_bytes(16)), $account, $identity, Currency::NGN, new TaxRate('NG', 'VAT', new BasisPoints(750)), $this->details,
            'NG', $flagged, '2026-10-01', 'order-key-00000000' . $n, hash('sha256', 'order-key-' . $n), $at, $at->modify('+72 hours'),
            [new NewOrderLine('paxofi-' . $n . '.com', 1_650_000, 123_750, 1_815_000, 'domainnameapi', 1000, 'USD', str_repeat('f', 32))],
        ));
        $number = self::column("SELECT number FROM orders WHERE id = '{$id}'");
        self::assertIsString($number);
        $this->placed[$number] = $id;
    }

    private function mismatch(string $orderId): NewPaymentAttempt
    {
        $invoiceId = self::column("SELECT id FROM invoices WHERE order_id = '{$orderId}'");
        self::assertIsString($invoiceId);
        $now = new \DateTimeImmutable('2026-10-31 20:00:00 UTC');
        $attempt = new NewPaymentAttempt(bin2hex(random_bytes(16)), PaymentReference::generate($now), self::ALICE, $invoiceId, self::ALICE_ID, Gateway::Paystack, Money::of(1_773_750, 'NGN'), 'pay-key-' . $orderId, hash('sha256', $orderId), $now);
        $this->attempts->create($attempt);
        self::assertTrue($this->attempts->markCheckoutReady($attempt->id, 'https://checkout.paystack.com/secret-path', $now, $now->modify('+120 seconds')));
        self::assertTrue($this->attempts->recordMismatch($attempt->id, new GatewayVerification($attempt->reference, PaymentOutcome::Succeeded, Money::of(1_000, 'NGN'), '4099260516', $now, Money::of(15, 'NGN')), $now));

        return $attempt;
    }

    /**
     * @param array<string, string> $input
     * @return list<mixed> order numbers
     */
    private function numbers(array $input, int $limit = 51): array
    {
        return array_column($this->search->search(AdminOrderQuery::from($input), $limit), 'number');
    }

    public function testNewestFirstWithTheOwnerAndInvoice(): void
    {
        $rows = $this->search->search(AdminOrderQuery::from([]), 51);

        self::assertSame(array_reverse(array_keys($this->placed)), array_column($rows, 'number'));
        self::assertSame('Bob', $rows[0]['owner_name']);
        self::assertSame('bob@example.test', $rows[0]['owner_email']);
        self::assertSame('unpaid', $rows[0]['invoice_status']);
        self::assertSame(1_773_750, $rows[0]['total_minor']);
        self::assertSame('2026-10-31T14:00:00+00:00', $rows[0]['placed_at']);
        self::assertTrue($rows[0]['flagged_for_review']);
        self::assertSame(0, $rows[0]['attempts']);
    }

    public function testTheCursorPagesWithoutRepeatsOrGaps(): void
    {
        $first = $this->search->search(AdminOrderQuery::from([]), 2);
        $second = $this->search->search(AdminOrderQuery::from(['before' => $first[1]['cursor']]), 2);
        $third = $this->search->search(AdminOrderQuery::from(['before' => $second[1]['cursor']]), 2);

        self::assertSame(array_reverse(array_keys($this->placed)), array_merge(array_column($first, 'number'), array_column($second, 'number')));
        self::assertSame([], $third);
    }

    public function testEachSearchKindMatchesExactly(): void
    {
        [$one, $two] = array_keys($this->placed);
        $orderTwo = $this->placed[$two];
        $invoice = self::column("SELECT number FROM invoices WHERE order_id = '{$orderTwo}'");
        self::assertIsString($invoice);
        $attempt = $this->mismatch($orderTwo);

        self::assertSame([$one], $this->numbers(['q' => strtolower($one)]));
        self::assertSame([$two], $this->numbers(['q' => $invoice]));
        self::assertSame([$two], $this->numbers(['q' => $attempt->reference->value]));
        self::assertSame([$two], $this->numbers(['q' => $orderTwo]));
        self::assertCount(3, $this->numbers(['q' => self::ALICE]), 'an account id finds all its orders');
        self::assertCount(3, $this->numbers(['q' => 'ALICE@example.test']));
        self::assertSame([], $this->numbers(['q' => 'nobody@example.test']));
    }

    public function testFiltersByStatusAndAttention(): void
    {
        [, $two] = array_keys($this->placed);
        $this->mismatch($this->placed[$two]);
        self::pdo()->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([$this->placed[array_key_first($this->placed)]]);

        self::assertSame([array_key_first($this->placed)], $this->numbers(['status' => 'cancelled']));
        self::assertSame([array_key_last($this->placed), $two], $this->numbers(['attention' => '1']), 'flagged, or with a mismatched payment');
        self::assertSame([], $this->numbers(['attention' => '1', 'status' => 'cancelled']));
    }

    public function testTheDetailHoldsWhatSupportNeedsAndNothingElse(): void
    {
        [, $two] = array_keys($this->placed);
        $attempt = $this->mismatch($this->placed[$two]);

        $detail = $this->search->detail($this->placed[$two]);

        self::assertNotNull($detail);
        self::assertIsArray($detail['order']);
        self::assertSame($two, $detail['order']['number'] ?? null);
        self::assertSame([['domain' => 'paxofi-2.com', 'kind' => 'domain_register', 'years' => 1, 'price_minor' => 1_650_000, 'tax_minor' => 123_750, 'total_minor' => 1_773_750, 'registrar' => 'domainnameapi', 'priced_registrar' => null, 'hosting' => null, 'whois_privacy' => 'private', 'whois_staff_private' => false]], $detail['lines']);
        self::assertIsArray($detail['invoice']);
        self::assertSame('Alice Test', $detail['invoice']['bill_to_name'] ?? null);
        self::assertSame(['account_id' => self::ALICE, 'owner_name' => 'Alice', 'owner_email' => 'alice@example.test'], $detail['customer']);
        self::assertIsArray($detail['attempts']);
        self::assertCount(1, $detail['attempts']);
        $row = $detail['attempts'][0];
        self::assertIsArray($row);
        self::assertSame($attempt->reference->value, $row['reference']);
        self::assertSame('amount_mismatch', $row['state']);
        self::assertSame(1_000, $row['paid_minor']);
        self::assertSame(15, $row['gateway_fee_minor']);

        // PT-34: none of these may ever reach the screen.
        $json = json_encode($detail, JSON_THROW_ON_ERROR);
        foreach (['checkout_url', 'secret-path', 'idempotency', 'request_hash', 'cost', 'fx_set', 'Secret Street', '2348011112222', '12345678-0001', 'renewal'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $json, $forbidden);
        }
        $list = json_encode($this->search->search(AdminOrderQuery::from([]), 51), JSON_THROW_ON_ERROR);
        foreach (['checkout', 'idempotency', 'request_hash', 'cost', 'Secret Street', '2348011112222'] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $list, $forbidden);
        }
        self::assertNull($this->search->detail(str_repeat('0', 32)));
    }

    /** PV-341: a transfer order shows the check signals; other orders show none. */
    public function testATransferOrderShowsTheSignalsForItsCheck(): void
    {
        [$one, $two, $three, $bob] = array_keys($this->placed);
        $pdo = self::pdo();
        foreach ([$this->placed[$two], $this->placed[$three]] as $orderId) {
            $pdo->exec("UPDATE order_lines SET kind = 'domain_transfer_in' WHERE order_id = '{$orderId}'");
        }
        $pdo->exec("UPDATE orders SET status = 'fulfilled' WHERE id = '{$this->placed[$one]}'");
        $pdo->exec("UPDATE orders SET status = 'fraud_review', visitor_country = 'GB' WHERE id = '{$this->placed[$three]}'");
        $pdo->exec("UPDATE accounts SET created_at = '2026-10-01 08:00:00' WHERE id = '" . self::ALICE . "'");

        self::assertNull($this->search->detail($this->placed[$one])['transfer_check'] ?? null);
        self::assertSame([
            'account_created_at' => '2026-10-01T08:00:00+00:00',
            'first_paid_order' => false,
            'billing_country' => 'NG',
            'ip_country' => 'GB',
            'transfers_in_24h' => 2,
            'domains_on_hold' => 0,
        ], $this->search->detail($this->placed[$three])['transfer_check'] ?? null);

        $pdo->exec("UPDATE order_lines SET kind = 'domain_transfer_in' WHERE order_id = '{$this->placed[$bob]}'");
        $check = $this->search->detail($this->placed[$bob])['transfer_check'] ?? null;
        self::assertIsArray($check);
        self::assertSame([true, 1], [$check['first_paid_order'] ?? null, $check['transfers_in_24h'] ?? null], 'another account\'s orders never count');
    }

    private static function column(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }
}
