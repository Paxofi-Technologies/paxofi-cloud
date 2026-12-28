<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Domains\TransferIn\TransferInView;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferredDomain;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Http\Controllers\DomainTransfersController;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainTransfersIn;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PDOException;

/**
 * Migration 0060, transfer-in order lines and MysqlDomainTransfersIn on MySQL 8.4
 * (THREAT-MODEL-PROVISIONING.md PV-258 to PV-267).
 */
final class DomainTransferInIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'd3000000000000000000000000000001';
    private const string BOB = 'd3000000000000000000000000000002';
    private const string IDENTITY = 'e3000000000000000000000000000001';
    private const string NAME = 'moving-test.com';

    private MysqlOrderStore $orders;
    private MysqlDomainTransfersIn $transfers;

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
        $this->transfers = new MysqlDomainTransfersIn($connection, $repository, $transactions);

        $pdo = self::pdo();
        foreach ([self::ALICE, self::BOB] as $account) {
            $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'T')")->execute([$account]);
        }
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 't@example.test', REPEAT('7', 64), 'T', '+2348000000000', '\$argon2id\$x', 'active', 'v1', NOW(6), NOW(6))")->execute([self::IDENTITY]);
    }

    private static function sealed(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(90)), '+/', '-_'), '=');
    }

    private function placeTransfer(string $key, ?string $sealed = null): string
    {
        $at = new \DateTimeImmutable('2026-12-19 09:00:00 UTC');
        $details = BillingDetails::fromInput([
            'full_name' => 'T Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        $this->orders->place(new NewOrder(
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
            hash('sha256', 'transfer_in|' . self::NAME . '|private'),
            $at,
            $at->modify('+72 hours'),
            [new NewOrderLine(self::NAME, 1_500_000, 112_500, 1_815_000, 'domainnameapi', 900_000, 'NGN', str_repeat('f', 32), WhoisPrivacy::Private, sealedAuthCode: $sealed ?? self::sealed())],
        ));

        $id = self::column("SELECT id FROM orders WHERE idempotency_key = '{$key}'");
        self::assertIsString($id);

        return $id;
    }

    private static function column(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    public function testATransferOrderKeepsItsSealedCodeBesideTheLine(): void
    {
        $sealed = self::sealed();
        $orderId = $this->placeTransfer('key-0000000000000001', $sealed);

        self::assertSame('domain_transfer_in', self::column("SELECT kind FROM order_lines WHERE order_id = '{$orderId}'"));
        self::assertSame($sealed, self::column("SELECT sealed_auth_code FROM domain_transfers_in WHERE order_id = '{$orderId}'"));
        self::assertSame('Domain transfer: moving-test.com (includes 1 year)', $this->orders->invoiceForOrder(self::ALICE, $orderId)['lines'][0]['description'] ?? null);

        $line = $this->transfers->line($orderId, 1);
        self::assertNotNull($line);
        self::assertSame([self::NAME, 'domainnameapi', $sealed, null, false, WhoisPrivacy::Private],
            [$line->domain(), $line->registrar(), $line->sealedAuthCode, $line->sentAt, $line->recorded, $line->line->privacy]);
        self::assertTrue($this->transfers->openTransfer(self::NAME));
        self::assertNull($this->transfers->holder(self::NAME));
    }

    /** PV-263: the order reaches its checks behind the real database lock, whose names are short. */
    public function testAnOrderTakesTheDatabaseLockForItsName(): void
    {
        self::pdo()->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([self::ALICE, self::IDENTITY]);
        $container = AppFactory::create(self::basePath())->container();
        $session = Resolve::get($container, Sessions::class)->issue(self::IDENTITY, self::ALICE, ClientContext::from('198.18.7.7', 'test', null, null, null, 'test'));
        $answer = Resolve::get($container, DomainTransfersController::class)->place(new Request(
            'POST',
            '/api/v1/domains/transfer-in',
            ['cookie' => SessionCookie::NAME . '=' . $session->sessionId, 'x-csrf-token' => $session->csrfToken, 'idempotency-key' => 'key-0000000000000009'],
            json_encode(['domain' => self::NAME, 'auth_code' => 'abcDEF123!', 'accept_terms' => true, 'contact_consent' => true], JSON_THROW_ON_ERROR),
        ));
        self::assertSame(422, $answer->status(), $answer->body());
        self::assertStringContainsString('"code":"billing_details_required"', $answer->body());
    }

    public function testASentTransferIsRecordedOncePurgedAndShownCompleted(): void
    {
        $orderId = $this->placeTransfer('key-0000000000000001');
        $sent = new \DateTimeImmutable('2026-12-19 10:00:00 UTC');
        $this->transfers->markSent($orderId, 1, $sent);
        $this->transfers->markSent($orderId, 1, $sent->modify('+1 hour'));
        self::assertSame('2026-12-19 10:00:00', $this->transfers->line($orderId, 1)?->sentAt?->format('Y-m-d H:i:s'), 'the first send time stands');

        $views = $this->transfers->transfers(self::ALICE, $sent->modify('-1 day'), 10);
        self::assertCount(1, $views);
        self::assertSame(TransferInView::AWAITING_PAYMENT, $views[0]->state);
        self::assertSame([], $this->transfers->transfers(self::BOB, $sent->modify('-1 day'), 10), 'another account sees nothing');

        $done = new \DateTimeImmutable('2026-12-21 08:00:00 UTC');
        $record = static fn (): TransferredDomain => new TransferredDomain(bin2hex(random_bytes(16)), self::ALICE, $orderId, 1, self::NAME, 'domainnameapi', true, $done, $done->modify('+1 year'));
        $this->transfers->record($record());
        $this->transfers->record($record());

        self::assertEquals(1, self::column("SELECT COUNT(*) FROM domains WHERE name = 'moving-test.com'"), 'PV-267: a second record is a no-op');
        self::assertNull(self::column("SELECT provider_ref FROM domains WHERE name = 'moving-test.com'"));
        self::assertNull(self::column("SELECT sealed_auth_code FROM domain_transfers_in WHERE order_id = '{$orderId}'"), 'PV-262: purged on completion');
        self::assertTrue($this->transfers->line($orderId, 1)?->recorded);
        self::assertSame(self::ALICE, $this->transfers->holder(self::NAME));
        self::assertSame(TransferInView::COMPLETED, $this->transfers->transfers(self::ALICE, $sent->modify('-1 day'), 10)[0]->state);
    }

    public function testCodesArePurgedOnRequestAndWhenTheirOrderClosesOrGoesUnsent(): void
    {
        $first = $this->placeTransfer('key-0000000000000001');
        $second = $this->placeTransfer('key-0000000000000002');
        $third = $this->placeTransfer('key-0000000000000003');
        $now = new \DateTimeImmutable('2026-12-19 12:00:00 UTC');

        $this->transfers->purgeCode($first, 1, $now);
        self::assertNull($this->transfers->line($first, 1)?->sealedAuthCode);
        self::assertNotNull(self::column("SELECT code_purged_at FROM domain_transfers_in WHERE order_id = '{$first}'"));

        self::pdo()->exec("UPDATE orders SET status = 'cancelled' WHERE id = '{$second}'");
        self::assertSame(1, $this->transfers->purgeAbandoned($now, 14), 'a closed order loses its code; an open one keeps it');
        self::assertNotNull($this->transfers->line($third, 1)?->sealedAuthCode);

        self::pdo()->exec("UPDATE domain_transfers_in SET created_at = '2026-11-01 00:00:00' WHERE order_id = '{$third}'");
        self::assertSame(1, $this->transfers->purgeAbandoned($now, 14), 'an unsent code older than the limit goes too');
        self::assertEquals(0, self::column('SELECT COUNT(*) FROM domain_transfers_in WHERE sealed_auth_code IS NOT NULL'));
    }

    public function testTheSchemaRefusesABadCodeAKeptAndPurgedCodeOrACompletionBeforeSending(): void
    {
        $orderId = $this->placeTransfer('key-0000000000000001');
        foreach ([
            "UPDATE domain_transfers_in SET sealed_auth_code = 'not base64 url!' WHERE order_id = '{$orderId}'",
            "UPDATE domain_transfers_in SET code_purged_at = NOW(6) WHERE order_id = '{$orderId}'",
            "UPDATE domain_transfers_in SET completed_at = NOW(6), sealed_auth_code = NULL, code_purged_at = NOW(6) WHERE order_id = '{$orderId}'",
            "INSERT INTO order_lines (order_id, line_no, kind, domain, years, price_minor, tax_minor, total_minor, renewal_price_minor, registrar, cost_minor, cost_currency, fx_set_id)
                VALUES ('{$orderId}', 2, 'domain_transfer', 'x.com', 1, 100, 0, 100, 100, 'go54', 50, 'NGN', REPEAT('f', 32))",
        ] as $sql) {
            try {
                self::pdo()->exec($sql);
                self::fail("accepted: {$sql}");
            } catch (PDOException $e) {
                self::assertSame(3819, $e->errorInfo[1] ?? null, $e->getMessage());
            }
        }
    }
}
