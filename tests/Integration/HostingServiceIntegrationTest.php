<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Provisioning\ProvisioningCustomerNotices;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningNoticeStore;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PDOException;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Contracts\HostingServiceStore;
use PaxofiCloud\Application\Domains\Dns\DomainDns;
use PaxofiCloud\Application\Domains\Dns\ZoneRecord;
use PaxofiCloud\Application\Hosting\CustomerHosting;
use PaxofiCloud\Application\Hosting\HostingAccountReadings;
use PaxofiCloud\Application\Hosting\HostingCreateHandler;
use PaxofiCloud\Application\Hosting\HostingDomainLinker;
use PaxofiCloud\Application\Hosting\HostingDomainProof;
use PaxofiCloud\Application\Hosting\HostingLineChoice;
use PaxofiCloud\Application\Hosting\HostingOpenWorker;
use PaxofiCloud\Application\Hosting\HostingPlanDraft;
use PaxofiCloud\Application\Hosting\HostingService;
use PaxofiCloud\Application\Hosting\HostingWriteGuard;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Provisioning\ProvisioningWorker;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Infrastructure\Billing\MysqlBillingStore;
use PaxofiCloud\Infrastructure\Catalogue\MysqlCatalogueStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Domains\MysqlDnsZoneStore;
use PaxofiCloud\Infrastructure\Domains\MysqlDomainPrivacyStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingDomainStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingLinkStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingOpeningStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingPlanStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingReadingStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingServerStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingServiceStore;
use PaxofiCloud\Infrastructure\Hosting\SimulatedHostingAccounts;
use PaxofiCloud\Infrastructure\Hosting\SimulatedSiteProbe;
use PaxofiCloud\Infrastructure\Hosting\SodiumHostingLinks;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningJobStore;
use PaxofiCloud\Integration\Hosting\Simulated\SimulatedDomainProofs;
use PaxofiCloud\Integration\Hosting\Simulated\SimulatedHostingServers;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;

/** From a paid hosting line to an open cPanel on MySQL (migration 0076; THREAT-MODEL-HOSTING.md HO-9 to HO-16, HO-31 to HO-34). */
final class HostingServiceIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'c1000000000000000000000000000001';
    private const string ALICE_ID = 'c2000000000000000000000000000001';
    private const string BOB = 'c1000000000000000000000000000002';
    private const string SERVER = '55555555555555555555555555555555';

    private Repository $repository;
    private RecordingOutbox $outbox;
    private MysqlOrderStore $orders;
    private MysqlHostingServiceStore $services;
    private MysqlHostingOpeningStore $openings;
    private MysqlHostingServerStore $servers;
    private MysqlHostingReadingStore $readings;
    private MysqlDomainPrivacyStore $owned;
    private MysqlDnsZoneStore $zones;
    private SimulatedSiteProbe $probe;
    private MysqlHostingDomainStore $domains;
    private MysqlProvisioningJobStore $jobs;
    private SimulatedHostingAccounts $accounts;
    private BillingDetails $details;
    private MutableClock $clock;
    private string $planId;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        $transactions = Resolve::get($container, TransactionManager::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-26 12:00:00 UTC'));
        foreach ([self::ALICE, self::BOB] as $account) {
            self::pdo()->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Test')")->execute([$account]);
        }
        self::pdo()->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'alice@example.test', ?, 'Alice', '+2348000000000', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))")
            ->execute([self::ALICE_ID, hash('sha256', 'alice@example.test')]);
        self::pdo()->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([self::ALICE, self::ALICE_ID]);
        $this->details = BillingDetails::fromInput([
            'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        (new MysqlBillingStore($connection, $repository))->save(self::ALICE, $this->details, Currency::NGN, $this->clock->now());
        $this->repository = $repository;
        $this->outbox = new RecordingOutbox();
        $this->orders = new MysqlOrderStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions));
        $this->services = new MysqlHostingServiceStore($connection, $repository, $transactions);
        $this->openings = new MysqlHostingOpeningStore($connection, $repository);
        $this->servers = new MysqlHostingServerStore($connection, $repository, $transactions);
        $this->readings = new MysqlHostingReadingStore($connection, $repository);
        $this->owned = new MysqlDomainPrivacyStore($connection, $repository, $transactions);
        $this->zones = new MysqlDnsZoneStore($connection, $repository, $transactions, $this->owned);
        $this->probe = new SimulatedSiteProbe($repository, $this->clock, 'testing');
        $this->domains = new MysqlHostingDomainStore($connection, $repository);
        $this->jobs = new MysqlProvisioningJobStore($connection, $repository, $transactions);
        $this->accounts = new SimulatedHostingAccounts($connection, $repository, $this->clock, 'testing');
        $draft = HostingPlanDraft::fromInput(['name' => 'Starter', 'description' => '', 'package' => 'paxofi_starter', 'cycles' => [
            ['cycle' => 'annual', 'ngn_first_minor' => 2_000_000, 'ngn_renewal_minor' => 2_500_000, 'usd_first_minor' => 2000, 'usd_renewal_minor' => 2500, 'cost_minor' => 900, 'cost_currency' => 'USD'],
        ]]);
        self::assertNotNull($draft);
        $this->planId = (new MysqlHostingPlanStore($connection, $repository, $transactions, new MysqlCatalogueStore($repository)))->create('starter', $draft, $this->clock->now());
        $this->servers->add(new HostingServer(self::SERVER, 'Web 1', 'web1.hosting.test', ServerState::Open, 200, 80), 'staff', $this->clock->now());
        $this->servers->recordReading(self::SERVER, new ServerReading(0, 10, ['paxofi_starter']), $this->clock->now());
    }

    /** E-19: the domain email reads the recorded domain and an active owner only. */
    public function testTheDomainEmailReadsTheRecordedDomainAndItsActiveOwner(): void
    {
        $orderId = $this->paid('simulate-verified-shop.com');
        $store = new MysqlProvisioningNoticeStore($this->repository);
        self::assertNull($store->domain($orderId, 1));
        self::assertNull($store->hosting($orderId, 1), 'not active yet');
        self::pdo()->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, simulated, registered_at, expires_at)
            VALUES (?, ?, ?, 1, 'simulate-verified-shop.com', 'domainnameapi', 1, '2026-12-26 10:00:00', '2027-12-26 10:00:00')")->execute([bin2hex(random_bytes(16)), self::ALICE, $orderId]);
        $details = $store->domain($orderId, 1);
        self::assertNotNull($details);
        self::assertSame(['simulate-verified-shop.com', '2027-12-26T10:00:00+00:00', 'alice@example.test', 'Alice'], [$details['domain'], $details['until']->format('c'), $details['owner_email'], $details['owner_name']]);
        self::pdo()->exec("UPDATE identities SET status = 'suspended'");
        self::assertNull($store->domain($orderId, 1)['owner_email'] ?? null);
    }

    /** A paid order for hosting on a domain held elsewhere, with its jobs created. */
    private function paid(string $domain): string
    {
        if ($this->domains->proof(self::ALICE, $domain) === null) {
            $this->domains->addProof(new HostingDomainProof(bin2hex(random_bytes(16)), self::ALICE, $domain, bin2hex(random_bytes(16))), $this->clock->now());
        }
        $orderId = bin2hex(random_bytes(16));
        $this->orders->place(new NewOrder(
            $orderId,
            bin2hex(random_bytes(16)),
            self::ALICE,
            self::ALICE_ID,
            Currency::NGN,
            new TaxRate('NG', 'VAT', new BasisPoints(750)),
            $this->details,
            'NG',
            false,
            '2026-12-26',
            'key-' . $orderId,
            hash('sha256', $orderId),
            $this->clock->now(),
            $this->clock->now()->modify('+72 hours'),
            [new NewOrderLine($domain, 2_000_000, 150_000, 2_500_000, null, 900, 'USD', null, hosting: new HostingLineChoice($this->planId, 'Starter', 'paxofi_starter', BillingCycle::Annual, DomainSource::Outside))],
        ));
        self::pdo()->prepare("UPDATE invoices SET status = 'paid' WHERE order_id = ?")->execute([$orderId]);
        self::pdo()->prepare("UPDATE orders SET status = 'paid' WHERE id = ?")->execute([$orderId]);
        $this->jobs->start($orderId, $this->clock->now());

        return $orderId;
    }

    private function work(): void
    {
        $on = $this->createStub(SwitchReader::class);
        $on->method('isOn')->willReturn(true);
        $handler = new HostingCreateHandler(
            $this->services,
            $this->servers,
            $this->domains,
            new SimulatedDomainProofs('testing', $this->createStub(\PaxofiCloud\Application\Contracts\HostingDomainProofReader::class)),
            $this->accounts,
            new HostingWriteGuard(true, $on),
            AuditFixtures::trail(),
            $this->clock,
        );
        (new ProvisioningWorker($this->jobs, $this->clock, [$handler], customers: new ProvisioningCustomerNotices(new MysqlProvisioningNoticeStore($this->repository), $this->outbox, new RecordingLogger())))->runOnce();
    }

    /** @return array{string, ?string} the job's state and code, then the order's status */
    private function job(string $orderId): array
    {
        $query = self::pdo()->prepare('SELECT j.state, j.last_code FROM provisioning_jobs j WHERE j.order_id = ?');
        $query->execute([$orderId]);
        $row = $query->fetch(\PDO::FETCH_ASSOC);
        self::assertIsArray($row);
        self::assertIsString($row['state']);

        return [$row['state'], is_string($row['last_code']) ? $row['last_code'] : null];
    }

    public function testAPaidLineBecomesAnAccountTheCustomerOpensOnce(): void
    {
        $orderId = $this->paid('simulate-verified-shop.com');
        self::assertSame([[null, 'creating']], array_map(static fn (array $s): array => [$s['id'], $s['state']], $this->services->listFor(self::ALICE)));
        $this->work();
        self::assertSame(['succeeded', null], $this->job($orderId));
        // E-19: one email, to the owner.
        $this->work();
        self::assertSame(
            [['to' => 'alice@example.test', 'template' => EmailTemplates::HOSTING_READY, 'parameters' => ['paid_until' => '2027-12-26', 'name' => 'Alice', 'domain' => 'simulate-verified-shop.com', 'plan' => 'Starter']]],
            array_map(static fn (array $q): array => ['to' => $q['to'], 'template' => $q['template'], 'parameters' => ['paid_until' => substr($q['parameters']['paid_until'] ?? '', 0, 10)] + $q['parameters']], $this->outbox->queued),
        );

        $list = $this->services->listFor(self::ALICE);
        self::assertCount(1, $list);
        self::assertSame(['simulate-verified-shop.com', 'Starter', 'annual', 'active', true, '2027-12-26'], [$list[0]['domain'], $list[0]['plan'], $list[0]['cycle'], $list[0]['state'], $list[0]['simulated'], $list[0]['paid_until']?->format('Y-m-d')]);
        self::assertSame([], $this->services->listFor(self::BOB), 'H-01');
        $id = $list[0]['id'];
        self::assertIsString($id);
        self::assertNull($this->services->find(self::BOB, $id), 'H-01');
        self::assertSame([self::SERVER => 1], $this->services->liveCounts());
        $server = $this->servers->find(self::SERVER);
        self::assertNotNull($server);
        self::assertSame(1, (new SimulatedHostingServers('testing', $this->accounts->count(...)))->read($server)->accounts);
        self::assertSame(['Web 1'], array_column($this->services->search('simulate-ver', 10), 'server'));
        self::assertSame([], $this->services->search('other', 10));
        self::assertTrue($this->domains->hosted('simulate-verified-shop.com', self::BOB));

        $hosting = new CustomerHosting($this->services, $this->openings, new SodiumHostingLinks(), new ScriptedRateLimiter(), AuditFixtures::trail(), $this->clock, $this->readings, $this->owned);
        $asked = $hosting->open(self::ALICE_ID, self::ALICE, AuditFixtures::client(), ['service_id' => $id, 'app' => 'email']);
        self::assertSame('waiting', $hosting->result(self::ALICE_ID, self::ALICE, AuditFixtures::client(), $asked)['state']);
        $worker = new HostingOpenWorker($this->openings, $this->services, $this->servers, $this->accounts, new SodiumHostingLinks(), $this->clock);
        self::assertSame([1, 0], [$worker->runOnce(), $worker->runOnce()]);
        $stored = self::pdo()->query('SELECT sealed_link FROM hosting_open_requests');
        self::assertNotFalse($stored);
        self::assertStringNotContainsString('cpsess', (string) json_encode($stored->fetchAll()));
        $url = $hosting->result(self::ALICE_ID, self::ALICE, AuditFixtures::client(), $asked)['url'];
        self::assertIsString($url);
        self::assertStringStartsWith('https://web1.hosting.test:2083/cpsess', $url);
        self::assertStringEndsWith('&app=Email_Accounts', $url);
        self::assertSame('failed', $hosting->result(self::ALICE_ID, self::ALICE, AuditFixtures::client(), $asked)['state'], 'H-03: read once');
    }

    /** H-06: the simulated server makes the account and loses the answer. */
    public function testALostAnswerGivesOneAccount(): void
    {
        // The lost-answer name is not one the simulated proof accepts, so the order is for a domain of ours.
        $orderId = $this->paid('simulate-lost-shop.com');
        self::pdo()->prepare("UPDATE order_line_hosting SET domain_source = 'account' WHERE order_id = ?")->execute([$orderId]);
        self::pdo()->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, simulated, registered_at, expires_at) VALUES (?, ?, ?, 1, 'simulate-lost-shop.com', 'domainnameapi', 1, '2026-12-26 12:00:00', '2027-12-26 12:00:00')")
            ->execute([str_repeat('d', 32), self::ALICE, $orderId]);
        $this->work();
        self::assertSame(['retry_wait', 'server_unreachable'], $this->job($orderId));
        self::assertSame('creating', $this->services->listFor(self::ALICE)[0]['state']);
        $this->clock->advance('+2 hours');
        $this->work();
        self::assertSame(['succeeded', null], $this->job($orderId));
        $count = self::pdo()->query('SELECT COUNT(*) FROM hosting_simulated_accounts');
        self::assertNotFalse($count);
        self::assertSame(1, (int) $count->fetchColumn());
    }

    /** HO-19, HO-21, HO-36, HO-38: read, point the domain from the page, read again; HO-39: the simulator follows the saved records. */
    public function testTheAccountIsReadAndItsDomainPointed(): void
    {
        $domainId = str_repeat('d', 32);
        $orderId = $this->paid('shop-test.com');
        self::pdo()->prepare("UPDATE order_line_hosting SET domain_source = 'account' WHERE order_id = ?")->execute([$orderId]);
        self::pdo()->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, simulated, registered_at, expires_at) VALUES (?, ?, ?, 1, 'shop-test.com', 'domainnameapi', 1, '2026-12-26 12:00:00', '2027-12-26 12:00:00')")
            ->execute([$domainId, self::ALICE, $orderId]);
        $this->work();
        $on = $this->createStub(SwitchReader::class);
        $on->method('isOn')->willReturn(true);
        $job = new HostingAccountReadings($this->readings, $this->servers, $this->accounts, $this->probe, new HostingWriteGuard(true, $on), $this->clock);
        self::assertNull($this->readings->site(self::ALICE, 'shop-test.com'));
        self::assertSame([1, 0], [$job->runOnce(), $job->runOnce()]);

        $hosting = new CustomerHosting($this->services, $this->openings, new SodiumHostingLinks(), new ScriptedRateLimiter(), AuditFixtures::trail(), $this->clock, $this->readings, $this->owned);
        $before = $hosting->overview(self::ALICE)[0];
        self::assertSame($domainId, $before['dns_domain_id']);
        self::assertIsArray($before['site']);
        self::assertSame([SimulatedHostingAccounts::ADDRESS, 'none', null], [$before['site']['address'], $before['site']['dns'], $before['site']['certificate']]);
        self::assertIsArray($before['usage']);
        self::assertSame([10_240, null, false, 1], [$before['usage']['disk_limit_mb'], $before['usage']['bandwidth_limit_mb'], $before['usage']['old'], $before['usage']['websites']]);
        self::assertNull($this->readings->site(self::BOB, 'shop-test.com'), 'H-01');
        self::assertSame([], $this->readings->forAccount(self::BOB), 'H-01');

        $dns = new DomainDns($this->zones, $this->owned, $this->clock, AuditFixtures::trail(), $this->readings);
        $mail = $this->readings->site(self::ALICE, 'shop-test.com')?->mail;
        self::assertNotNull($mail);
        self::assertSame(['spf' => 'v=spf1 ip4:' . SimulatedHostingAccounts::ADDRESS . ' ~all', 'dkim' => $mail->key], $before['site']['mail'], 'HO-79');
        $plan = $dns->previewHosting(self::ALICE, ['domain_id' => $domainId]);
        $dns->setUpHosting(self::ALICE_ID, self::ALICE, AuditFixtures::client(), ['domain_id' => $domainId, 'mail' => true, 'plan' => $plan['plan']]);
        self::assertSame(0, $job->runOnce());
        $texts = array_values(array_filter(array_map(static fn (ZoneRecord $z): ?string => $z->record->type === RecordType::TXT ? $z->record->name . ' ' . $z->record->content : null, $this->zones->records($domainId))));
        sort($texts);
        self::assertSame(['@ v=spf1 ip4:' . SimulatedHostingAccounts::ADDRESS . ' ~all', 'default._domainkey ' . $mail->key], $texts);
        $this->clock->advance('+2 minutes');
        self::assertSame(1, $job->runOnce());
        $after = $hosting->overview(self::ALICE)[0];
        self::assertIsArray($after['site']);
        self::assertSame(['here', 'valid', 'Test certificate'], [$after['site']['dns'], $after['site']['certificate'], $after['site']['certificate_issuer']]);
        self::assertSame($before['usage'], $after['usage'], 'usage is read every 6 hours');

        self::pdo()->exec("UPDATE hosting_services SET state = 'suspended'");
        self::assertNull($this->readings->site(self::ALICE, 'shop-test.com'));
        self::assertNull($this->readings->due($this->clock->now()->modify('+1 day'), true));
        self::assertSame([null, null], [$hosting->overview(self::ALICE)[0]['site'], $hosting->overview(self::ALICE)[0]['dns_domain_id']]);
    }

    /** HO-99 to HO-101: only the domain the same order registered, once, and one email when it has arrived. */
    public function testADomainBoughtWithItsHostingIsConnectedOnce(): void
    {
        $domainId = str_repeat('d', 32);
        $orderId = $this->paid('shop-test.com');
        self::pdo()->prepare("UPDATE order_line_hosting SET domain_source = 'account' WHERE order_id = ?")->execute([$orderId]);
        self::pdo()->prepare("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, simulated, registered_at, expires_at) VALUES (?, ?, ?, 1, 'shop-test.com', 'domainnameapi', 1, '2026-12-26 12:00:00', '2027-12-26 12:00:00')")
            ->execute([$domainId, self::ALICE, $orderId]);
        $this->work();
        $this->outbox->queued = [];
        $on = $this->createStub(SwitchReader::class);
        $on->method('isOn')->willReturn(true);
        $job = new HostingAccountReadings($this->readings, $this->servers, $this->accounts, $this->probe, new HostingWriteGuard(true, $on), $this->clock);
        $links = $this->links();
        $linker = new HostingDomainLinker($links, $this->owned, $this->zones, $this->readings, new MysqlProvisioningNoticeStore($this->repository), $this->outbox, AuditFixtures::trail(), $on, true, true, $this->clock, new RecordingLogger());
        self::assertSame(0, $linker->runOnce(), 'the server has not given its address');
        $job->runOnce();
        self::assertSame(0, $linker->runOnce(), 'a domain the account already had is not touched');

        self::pdo()->exec("UPDATE order_line_hosting SET domain_source = 'cart'");
        self::assertSame([], $links->due($this->clock->now(), false, 20), 'H-01: real and test accounts stay apart');
        self::pdo()->prepare('UPDATE domains SET account_id = ?')->execute([self::BOB]);
        self::assertSame([], $links->due($this->clock->now(), true, 20), 'another account');
        self::pdo()->prepare('UPDATE domains SET account_id = ?')->execute([self::ALICE]);
        self::pdo()->exec("UPDATE domains SET name = 'other-test.com'");
        self::assertSame([], $links->due($this->clock->now(), true, 20), 'another name in the order');
        self::pdo()->exec("UPDATE domains SET name = 'shop-test.com'");

        self::assertSame(1, $linker->runOnce());
        self::assertCount(5, $this->zones->records($domainId));
        $actors = self::pdo()->query('SELECT DISTINCT actor_id FROM dns_changes');
        self::assertNotFalse($actors);
        self::assertSame(['system'], $actors->fetchAll(\PDO::FETCH_COLUMN));
        self::assertSame(0, $linker->runOnce());
        $this->clock->advance('+5 minutes');
        self::assertSame(1, $job->runOnce());
        self::assertSame(1, $linker->runOnce());
        self::assertSame([EmailTemplates::HOSTING_CONNECTED], array_column($this->outbox->queued, 'template'));
        self::assertSame(['to' => 'alice@example.test', 'template' => EmailTemplates::HOSTING_CONNECTED, 'parameters' => ['name' => 'Alice', 'domain' => 'shop-test.com']], $this->outbox->queued[0]);
        $row = self::pdo()->query("SELECT CONCAT_WS(' ', result, sender_done, key_done) FROM hosting_domain_links");
        self::assertNotFalse($row);
        self::assertSame(['connected', '1', '1'], explode(' ', (string) $row->fetchColumn()));
        $this->clock->advance('+1 day');
        self::assertSame(0, $linker->runOnce());
    }

    /** HO-101: the row is written once: a second claim of the email, a later look and a finish keep what was there. */
    public function testALinkIsToldOnceAndFinished(): void
    {
        $orderId = $this->paid('simulate-verified-shop.com');
        $this->work();
        $id = $this->services->forLine($orderId, 1)?->id;
        self::assertNotNull($id);
        $links = $this->links();
        $now = $this->clock->now();
        $links->later($id, $now);
        self::assertFalse($links->tell($id, $now), 'not connected');
        $links->connected($id, true, false, $now, $now);
        self::assertSame([true, false], [$links->tell($id, $now), $links->tell($id, $now)]);
        $links->connected($id, true, true, $now->modify('+1 hour'), $now->modify('+2 hours'));
        $links->finish($id, MysqlHostingLinkStore::CONNECTED, $now);
        $row = self::pdo()->query('SELECT connected_at, next_at, result FROM hosting_domain_links');
        self::assertNotFalse($row);
        self::assertSame(['2026-12-26 12:00:00.000000', '2026-12-26 14:00:00.000000', 'connected'], $row->fetch(\PDO::FETCH_NUM));
    }

    private function links(): MysqlHostingLinkStore
    {
        $container = AppFactory::create(self::basePath())->container();

        return new MysqlHostingLinkStore(Resolve::get($container, Connection::class), $this->repository);
    }

    /** HO-9: the database keeps one live service per domain; a failed job gives the name back. */
    public function testOneLiveServicePerDomain(): void
    {
        $first = $this->paid('simulate-verified-one.com');
        $second = $this->paid('simulate-verified-one.com');
        $service = fn (string $order, string $id, string $user): HostingService => new HostingService($id, self::ALICE, $order, 1, 'simulate-verified-one.com', $this->planId, 'paxofi_starter', BillingCycle::Annual, self::SERVER, $user, ServiceState::Creating, true);
        $now = $this->clock->now();
        $results = [
            $this->services->reserve($service($first, str_repeat('1', 32), 'aaaaaaaa'), $now),
            $this->services->reserve($service($second, str_repeat('2', 32), 'bbbbbbbb'), $now),
        ];
        self::pdo()->prepare("UPDATE provisioning_jobs SET state = 'failed', next_attempt_at = NULL WHERE order_id = ?")->execute([$first]);
        $results[] = $this->services->reserve($service($second, str_repeat('3', 32), 'aaaaaaaa'), $now);
        $results[] = $this->services->reserve($service($second, str_repeat('4', 32), 'cccccccc'), $now);
        self::assertSame([HostingServiceStore::RESERVED, HostingServiceStore::DOMAIN_TAKEN, HostingServiceStore::USER_TAKEN, HostingServiceStore::RESERVED], $results);
        self::assertNull($this->services->forLine($first, 1));
        self::assertSame(str_repeat('4', 32), $this->services->forLine($second, 1)?->id);
        self::assertSame([true, false], [$this->services->activate(str_repeat('4', 32), $now->modify('+1 year'), $now), $this->services->activate(str_repeat('4', 32), $now->modify('+2 years'), $now)]);

        $this->expectException(PDOException::class);
        self::pdo()->prepare("UPDATE hosting_services SET user_name = 'testabcd' WHERE id = ?")->execute([str_repeat('4', 32)]);
    }
}
