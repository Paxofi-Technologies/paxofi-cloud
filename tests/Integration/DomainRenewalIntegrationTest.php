<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Provisioning\Renewal\RenewedDomain;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlRenewalStore;
use PDOException;

/**
 * Migration 0051, renewal order lines, MysqlRenewalStore and the effective
 * expiry on MySQL 8.4 (THREAT-MODEL-PROVISIONING.md PV-141, PV-143 to PV-146).
 */
final class DomainRenewalIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd2000000000000000000000000000001';
    private const string BOB = 'd2000000000000000000000000000002';
    private const string IDENTITY = 'e2000000000000000000000000000001';
    private const string FIRST_ORDER = 'c2000000000000000000000000000001';
    private const string DOMAIN = 'f2000000000000000000000000000001';

    private MysqlOrderStore $orders;
    private MysqlRenewalStore $renewals;
    private MysqlDomainPrivacyStore $domains;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->orders = new MysqlOrderStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions));
        $this->renewals = new MysqlRenewalStore($connection, $repository);
        $this->domains = new MysqlDomainPrivacyStore($connection, $repository, $transactions);

        $pdo = self::pdo();
        foreach ([self::ALICE, self::BOB] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'T')")->execute([$account]);
        }
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'r@example.test', REPEAT('8', 64), 'R', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::IDENTITY]);
        $pdo->prepare("INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                billing_country, visitor_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
            VALUES (?, 'PXO-2026-000900', ?, ?, 'fulfilled', 'NGN', 100, 0, 100, 'NG', 'VAT', 750, 'NG', NULL, 0, 'v1', 'key-0000000000000900', REPEAT('h', 64), NOW(6), NOW(6), NOW(6))")
            ->execute([self::FIRST_ORDER, self::ALICE, self::IDENTITY]);
        $pdo->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
            VALUES (?, 1, 'domain_register', 'renew-test.com.ng', 1, 100, 0, 100, 100, 'go54', 50, 'NGN', REPEAT('f', 32))")->execute([self::FIRST_ORDER]);
        $pdo->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
            VALUES (?, ?, ?, 1, 'renew-test.com.ng', 'go54', 'SIM-1', 1, '2026-03-01 10:00:00', '2027-03-01 10:00:00')")
            ->execute([self::DOMAIN, self::ALICE, self::FIRST_ORDER]);
    }

    private static function renewalOrder(string $key): NewOrder
    {
        $at = new \DateTimeImmutable('2026-12-14 09:00:00 UTC');
        $details = BillingDetails::fromInput([
            'full_name' => 'R Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);

        return new NewOrder(
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
            self::ALICE,
            self::IDENTITY,
            Currency::NGN,
            new TaxRate('NG', 'VAT', new BasisPoints(750)),
            $details,
            'NG',
            false,
            'v1',
            $key,
            hash('sha256', 'renew|' . self::DOMAIN),
            $at,
            $at->modify('+72 hours'),
            [new NewOrderLine('renew-test.com.ng', 1_815_000, 136_125, 1_815_000, 'go54', 1_000_000, 'NGN', str_repeat('f', 32), renewsDomainId: self::DOMAIN)],
        );
    }

    private static function column(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    public function testARenewalOrderIsAnOrdinaryOrderWhoseLineNamesTheDomain(): void
    {
        $placed = $this->orders->place(self::renewalOrder('key-0000000000000001'));
        $orderId = $this->orders->forAccount(self::ALICE, 1, 0)[0]['id'];

        $line = self::pdo()->query("SELECT kind, renews_domain_id, whois_privacy FROM order_lines WHERE order_id = '{$orderId}'");
        self::assertNotFalse($line);
        self::assertSame(['domain_renew', self::DOMAIN, null], $line->fetch(\PDO::FETCH_NUM));
        self::assertSame('Domain renewal: renew-test.com.ng (1 year)', $this->orders->invoiceForOrder(self::ALICE, $orderId)['lines'][0]['description'] ?? null);

        // PV-143: the open renewal shows on the domain; another account sees nothing.
        $domain = $this->domains->find(self::ALICE, self::DOMAIN);
        self::assertSame(['order_id' => $orderId, 'order_number' => $placed['order_number'], 'invoice_number' => $placed['invoice_number']], $domain?->openRenewal?->toArray());
        self::assertSame(30, $domain->graceDays);
        self::assertNull($this->domains->find(self::BOB, self::DOMAIN));

        self::pdo()->exec("UPDATE orders SET status = 'cancelled' WHERE id = '{$orderId}'");
        self::assertNull($this->domains->find(self::ALICE, self::DOMAIN)?->openRenewal, 'a closed order is no longer open');
    }

    public function testTheSchemaRefusesARenewalLineWithoutItsDomainOrWithAPrivacyChoice(): void
    {
        $insert = self::pdo()->prepare("INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id, renews_domain_id, whois_privacy)
            VALUES (:order_id, :line_no, :kind, 'renew-test.com.ng', 1, 100, 0, 100, 100, 'go54', 50, 'NGN', REPEAT('f', 32), :renews, :privacy)");
        foreach ([
            [2, 'domain_renew', null, null],
            [3, 'domain_register', self::DOMAIN, null],
            [4, 'domain_renew', self::DOMAIN, 'private'],
            [5, 'domain_transfer', null, null],
        ] as [$no, $kind, $renews, $privacy]) {
            try {
                $insert->execute(['order_id' => self::FIRST_ORDER, 'line_no' => $no, 'kind' => $kind, 'renews' => $renews, 'privacy' => $privacy]);
                self::fail("line {$no} was accepted");
            } catch (PDOException $e) {
                self::assertSame(3819, $e->errorInfo[1] ?? null, $e->getMessage());
            }
        }
    }

    public function testARenewalIsReadRecordedOnceAndMovesTheExpiry(): void
    {
        $this->orders->place(self::renewalOrder('key-0000000000000001'));
        $orderId = $this->orders->forAccount(self::ALICE, 1, 0)[0]['id'];
        self::assertNull($this->renewals->line(self::FIRST_ORDER, 1), 'a registration line is not a renewal');

        $line = $this->renewals->line($orderId, 1);
        self::assertNotNull($line);
        self::assertSame([self::ALICE, self::DOMAIN, self::ALICE, 'renew-test.com.ng', 'go54', true, false, 1_815_000, Currency::NGN],
            [$line->accountId, $line->domainId, $line->domainAccountId, $line->domainName, $line->domainRegistrar, $line->simulated, $line->recorded, $line->priceMinor, $line->currency]);
        self::assertSame('2027-03-01 10:00:00', $line->expiresBefore->format('Y-m-d H:i:s'));

        $at = new \DateTimeImmutable('2026-12-14 09:05:00 UTC');
        $renewed = static fn (): RenewedDomain => new RenewedDomain(bin2hex(random_bytes(16)), self::DOMAIN, $orderId, 1, 1,
            $line->expiresBefore, $line->expiresBefore->modify('+1 year'), true, $at);
        $this->renewals->record($renewed());
        $this->renewals->record($renewed());
        self::assertEquals(1, self::column('SELECT COUNT(*) FROM domain_renewals'), 'PV-146: a second record of the same line is a no-op');

        $again = $this->renewals->line($orderId, 1);
        self::assertTrue($again?->recorded);
        self::assertSame('2027-03-01 10:00:00', $again->expiresBefore->format('Y-m-d H:i:s'), 'its own record is not its starting point');
        self::assertSame('2028-03-01T10:00:00+00:00', $this->domains->find(self::ALICE, self::DOMAIN)?->toArray()['expires_at']);
        self::assertSame('2027-03-01 10:00:00', self::column("SELECT DATE_FORMAT(expires_at, '%Y-%m-%d %H:%i:%s') FROM domains"), 'domains is never updated');

        // The next renewal starts from the last recorded expiry.
        self::pdo()->exec("UPDATE orders SET status = 'fulfilled' WHERE id = '{$orderId}'");
        $this->orders->place(self::renewalOrder('key-0000000000000002'));
        $next = array_values(array_filter($this->orders->forAccount(self::ALICE, 5, 0), static fn (array $o): bool => $o['id'] !== $orderId))[0]['id'];
        self::assertSame('2028-03-01 10:00:00', $this->renewals->line($next, 1)?->expiresBefore->format('Y-m-d H:i:s'));
    }
}
