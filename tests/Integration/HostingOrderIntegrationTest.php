<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Hosting\HostingDomainProof;
use PaxofiCloud\Application\Hosting\HostingLineChoice;
use PaxofiCloud\Application\Hosting\HostingPlanDraft;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Infrastructure\Billing\MysqlBillingStore;
use PaxofiCloud\Infrastructure\Catalogue\MysqlCatalogueStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingDomainStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingPlanStore;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Orders\MysqlAdminOrderSearch;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningJobStore;
use PDOException;

/** Hosting order lines and domain proofs on MySQL (migration 0075; THREAT-MODEL-HOSTING.md HO-7 to HO-9). */
final class HostingOrderIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'c1000000000000000000000000000001';
    private const string ALICE_ID = 'c2000000000000000000000000000001';
    private const string BOB = 'c1000000000000000000000000000002';

    private MysqlOrderStore $orders;
    private MysqlHostingDomainStore $domains;
    private MysqlAdminOrderSearch $search;
    private MysqlProvisioningJobStore $jobs;
    private BillingDetails $details;
    private string $planId;
    private \DateTimeImmutable $at;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->at = new \DateTimeImmutable('2026-12-26 12:00:00 UTC');
        foreach ([self::ALICE, self::BOB] as $account) {
            self::pdo()->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Test')")->execute([$account]);
        }
        self::pdo()->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'alice@example.test', ?, 'Alice', '+2348000000000', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))")
            ->execute([self::ALICE_ID, hash('sha256', 'alice@example.test')]);
        $this->details = BillingDetails::fromInput([
            'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        (new MysqlBillingStore($connection, $repository))->save(self::ALICE, $this->details, Currency::NGN, $this->at);
        $this->orders = new MysqlOrderStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions));
        $this->domains = new MysqlHostingDomainStore($connection, $repository);
        $this->jobs = new MysqlProvisioningJobStore($connection, $repository, $transactions);
        $this->search = new MysqlAdminOrderSearch($repository);
        $draft = HostingPlanDraft::fromInput(['name' => 'Starter', 'description' => '', 'package' => 'paxofi_starter', 'cycles' => [
            ['cycle' => 'annual', 'ngn_first_minor' => 2_000_000, 'ngn_renewal_minor' => 2_500_000, 'usd_first_minor' => 2000, 'usd_renewal_minor' => 2500, 'cost_minor' => 900, 'cost_currency' => 'USD'],
        ]]);
        self::assertNotNull($draft);
        $this->planId = (new MysqlHostingPlanStore($connection, $repository, $transactions, new MysqlCatalogueStore($repository)))->create('starter', $draft, $this->at);
    }

    private function place(string $domain): string
    {
        $order = new NewOrder(
            bin2hex(random_bytes(16)),
            bin2hex(random_bytes(16)),
            self::ALICE,
            self::ALICE_ID,
            Currency::NGN,
            new TaxRate('NG', 'VAT', new BasisPoints(750)),
            $this->details,
            'NG',
            false,
            '2026-12-26',
            'key-' . $domain . '-00000000',
            hash('sha256', $domain),
            $this->at,
            $this->at->modify('+72 hours'),
            [
                new NewOrderLine($domain, 1_650_000, 123_750, 1_815_000, 'domainnameapi', 1000, 'USD', str_repeat('f', 32)),
                new NewOrderLine($domain, 2_000_000, 150_000, 2_500_000, null, 900, 'USD', null, hosting: new HostingLineChoice($this->planId, 'Starter', 'paxofi_starter', BillingCycle::Annual, DomainSource::Cart)),
            ],
        );
        $this->orders->place($order);

        return $order->orderId;
    }

    public function testAnOrderKeepsThePlanAsItWasSold(): void
    {
        $id = $this->place('shop-test.com');
        $order = $this->orders->find(self::ALICE, $id);
        self::assertNotNull($order);
        self::assertSame([null, ['plan' => 'Starter', 'cycle' => 'annual', 'change' => false, 'renew' => false]], array_column($order['lines'], 'hosting'));
        self::assertSame([1, 0], array_column($order['lines'], 'years'));
        self::assertSame(3_923_750, $order['total']);
        self::assertSame('Web hosting: Starter for shop-test.com (1 year)', $this->orders->invoiceForOrder(self::ALICE, $id)['lines'][1]['description'] ?? null);

        $lines = $this->search->detail($id)['lines'] ?? null;
        self::assertIsArray($lines);
        $line = $lines[1] ?? null;
        self::assertIsArray($line);
        self::assertSame(['hosting_create', '', null, ['plan' => 'Starter', 'cycle' => 'annual', 'domain_source' => 'cart']], [$line['kind'], $line['registrar'], $line['priced_registrar'], $line['hosting']]);
    }

    public function testAPaidOrderStartsAndItsHostingJobWaitsForItsHandler(): void
    {
        $id = $this->place('shop-test.com');
        self::pdo()->exec("UPDATE orders SET status = 'paid' WHERE id = '{$id}'");
        self::pdo()->exec("UPDATE invoices SET status = 'paid' WHERE order_id = '{$id}'");
        self::assertSame(MysqlProvisioningJobStore::STARTED, $this->jobs->start($id, $this->at));
        $domain = $this->jobs->claim([JobKind::DomainRegister, JobKind::DomainRenew, JobKind::DomainTransferIn], $this->at, 60);
        self::assertSame(1, $domain?->lineNo, 'the domain goes ahead');
        self::assertNull($this->jobs->claim([JobKind::DomainRegister, JobKind::DomainRenew, JobKind::DomainTransferIn], $this->at, 60));
        $state = self::pdo()->query("SELECT state FROM provisioning_jobs WHERE kind = 'hosting_create'");
        self::assertNotFalse($state);
        self::assertSame('queued', $state->fetchColumn());
    }

    public function testTheDatabaseRefusesAMixedLine(): void
    {
        $id = $this->place('shop-test.com');
        foreach (["registrar = 'go54' WHERE line_no = 2", 'registrar = NULL WHERE line_no = 1', 'fx_set_id = NULL WHERE line_no = 1', 'years = 1 WHERE line_no = 2', 'years = 0 WHERE line_no = 1', "whois_privacy = 'private' WHERE line_no = 2"] as $change) {
            try {
                self::pdo()->exec("UPDATE order_lines SET {$change} AND order_id = '{$id}'");
                self::fail('accepted: ' . $change);
            } catch (PDOException $e) {
                self::assertStringContainsString('chk_order_lines', $e->getMessage(), $change);
            }
        }
    }

    public function testANameCountsAsHostedOnlyWhenPaidOrInTheirOwnOpenOrder(): void
    {
        $id = $this->place('shop-test.com');
        self::assertTrue($this->domains->hosted('shop-test.com', self::ALICE));
        self::assertFalse($this->domains->hosted('shop-test.com', self::BOB), 'an unpaid order of someone else blocks nobody');
        self::assertFalse($this->domains->hosted('else-test.com', self::ALICE));
        foreach (['paid' => true, 'fulfilling' => true, 'expired' => false, 'cancelled' => false] as $status => $expected) {
            self::pdo()->exec("UPDATE orders SET status = '{$status}' WHERE id = '{$id}'");
            self::assertSame($expected, $this->domains->hosted('shop-test.com', self::BOB), $status);
        }
    }

    public function testOnlyDomainsStillWithUsCanBeChosen(): void
    {
        $id = $this->place('shop-test.com');
        self::pdo()->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, simulated, registered_at, expires_at) VALUES (?, ?, ?, 1, 'shop-test.com', 'domainnameapi', 1, '2026-12-26 12:00:00', '2027-12-26 12:00:00')")
            ->execute([str_repeat('d', 32), self::ALICE, $id]);
        self::assertSame(['shop-test.com'], $this->domains->owned(self::ALICE, $this->at));
        self::assertSame([], $this->domains->owned(self::BOB, $this->at));
        self::assertSame([], $this->domains->owned(self::ALICE, $this->at->modify('+366 days')), 'expired');
        self::pdo()->prepare("INSERT INTO domain_transfers_out (domain_id, account_id, checked_at, left_at) VALUES (?, ?, '2026-12-26 12:00:00', '2026-12-26 12:00:00')")->execute([str_repeat('d', 32), self::ALICE]);
        self::assertSame([], $this->domains->owned(self::ALICE, $this->at), 'transferred away');
    }

    public function testAProofIsReadRecordedAndExpires(): void
    {
        $token = str_repeat('a', 32);
        $this->domains->addProof(new HostingDomainProof(str_repeat('1', 32), self::ALICE, 'other-test.com', $token), $this->at);
        $this->domains->addProof(new HostingDomainProof(str_repeat('2', 32), self::ALICE, 'other-test.com', str_repeat('b', 32)), $this->at);
        self::assertSame([$token, 1, []], [$this->domains->proof(self::ALICE, 'other-test.com')?->token, $this->domains->countProofs(self::ALICE), $this->domains->dueProofs(5)]);

        $this->domains->requestCheck(str_repeat('1', 32), $this->at);
        self::assertCount(1, $this->domains->dueProofs(5));
        $this->domains->recordCheck(str_repeat('1', 32), HostingDomainProof::VERIFIED, $this->at);
        $this->domains->recordCheck(str_repeat('1', 32), HostingDomainProof::NO_ANSWER, $this->at->modify('+1 hour'));
        $proof = $this->domains->proof(self::ALICE, 'other-test.com');
        self::assertNotNull($proof);
        self::assertSame([true, false, []], [$proof->holds($this->at->modify('+2 hours')), $proof->holds($this->at->modify('+1 day')), $this->domains->dueProofs(5)]);
        $this->domains->recordCheck(str_repeat('1', 32), HostingDomainProof::MISSING, $this->at);
        self::assertNull($this->domains->proof(self::ALICE, 'other-test.com')?->verifiedAt);
        self::assertNull($this->domains->proof(self::BOB, 'other-test.com'));
    }
}
