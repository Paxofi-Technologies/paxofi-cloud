<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PDOException;
use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Hosting\HostingChangeHandler;
use PaxofiCloud\Application\Hosting\HostingCreateHandler;
use PaxofiCloud\Application\Hosting\HostingDomainProof;
use PaxofiCloud\Application\Hosting\HostingLineChoice;
use PaxofiCloud\Application\Hosting\HostingOffers;
use PaxofiCloud\Application\Hosting\HostingPackageSwitch;
use PaxofiCloud\Application\Hosting\HostingPlanChangeWorker;
use PaxofiCloud\Application\Hosting\HostingPlanChanges;
use PaxofiCloud\Application\Hosting\HostingPlanDraft;
use PaxofiCloud\Application\Hosting\HostingWriteGuard;
use PaxofiCloud\Application\Hosting\PlanChangeRefused;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Application\Provisioning\ProvisioningWorker;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Catalogue\PlanState;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Payments\RefundState;
use PaxofiCloud\Infrastructure\Billing\MysqlBillingStore;
use PaxofiCloud\Infrastructure\Billing\MysqlTaxRateStore;
use PaxofiCloud\Infrastructure\Catalogue\MysqlCatalogueStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingDomainStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingPlanChangeStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingPlanStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingServerStore;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingServiceStore;
use PaxofiCloud\Infrastructure\Hosting\SimulatedHostingAccounts;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentAttemptStore;
use PaxofiCloud\Infrastructure\Payments\MysqlRefundStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningJobStore;
use PaxofiCloud\Integration\Hosting\Simulated\SimulatedDomainProofs;
use PaxofiCloud\Integration\Hosting\Simulated\SimulatedHostingServers;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;

/** Changing the plan of a hosting service on MySQL (migration 0082; THREAT-MODEL-HOSTING.md HO-40 to HO-43; H-23 to H-26). */
final class HostingPlanChangeIntegrationTest extends IntegrationTestCase
{
    private const string ALICE = 'c1000000000000000000000000000001';
    private const string ALICE_ID = 'c2000000000000000000000000000001';
    private const string BOB = 'c1000000000000000000000000000002';
    private const string STAFF = '99999999999999999999999999999999';
    private const string SERVER = '55555555555555555555555555555555';

    private MysqlOrderStore $orders;
    private MysqlHostingServiceStore $services;
    private MysqlHostingServerStore $servers;
    private MysqlHostingDomainStore $domains;
    private MysqlProvisioningJobStore $jobs;
    private SimulatedHostingAccounts $accounts;
    private BillingDetails $details;
    private MutableClock $clock;
    private MysqlHostingPlanChangeStore $store;
    private MysqlRefundStore $refunds;
    private MysqlPaymentAttemptStore $attempts;
    private HostingPlanChanges $changes;
    private bool $writes = true;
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
        // In the past: the plan store reads costs in force at the database's own time.
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-01 12:00:00 UTC'));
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
        $this->orders = new MysqlOrderStore($connection, $repository, $transactions, new MysqlLedger($connection, $repository, $transactions));
        $this->services = new MysqlHostingServiceStore($connection, $repository, $transactions);
        $this->servers = new MysqlHostingServerStore($connection, $repository, $transactions);
        $this->domains = new MysqlHostingDomainStore($connection, $repository);
        $this->jobs = new MysqlProvisioningJobStore($connection, $repository, $transactions);
        $this->accounts = new SimulatedHostingAccounts($connection, $repository, $this->clock, 'testing');
        $plans = new MysqlHostingPlanStore($connection, $repository, $transactions, new MysqlCatalogueStore($repository));
        $ids = [];
        foreach (['starter' => 2_000_000, 'business' => 5_000_000, 'pro' => 90_000_000] as $slug => $price) {
            $draft = HostingPlanDraft::fromInput(['name' => ucfirst($slug), 'description' => '', 'package' => 'paxofi_' . $slug, 'cycles' => [
                ['cycle' => 'annual', 'ngn_first_minor' => $price, 'ngn_renewal_minor' => $price + 500_000, 'usd_first_minor' => 2000, 'usd_renewal_minor' => 2500, 'cost_minor' => 900, 'cost_currency' => 'USD'],
            ]]);
            self::assertNotNull($draft);
            $ids[$slug] = $plans->create($slug, $draft, $this->clock->now());
            $plan = $plans->find($ids[$slug]);
            self::assertNotNull($plan);
            self::assertTrue($plans->move($plan->definition->id, $plan->version, PlanState::Active, $this->clock->now()));
        }
        $this->planId = $ids['starter'];
        $this->servers->add(new HostingServer(self::SERVER, 'Web 1', 'web1.hosting.test', ServerState::Open, 200, 80), 'staff', $this->clock->now());
        $this->servers->recordReading(self::SERVER, new ServerReading(0, 10, SimulatedHostingServers::PACKAGES), $this->clock->now());
        $ledger = new MysqlLedger($connection, $repository, $transactions);
        $this->store = new MysqlHostingPlanChangeStore($connection, $repository, $transactions);
        $this->refunds = new MysqlRefundStore($connection, $repository, $transactions, $ledger);
        $this->attempts = new MysqlPaymentAttemptStore($connection, $repository, $transactions, $ledger);
        $this->changes = new HostingPlanChanges(
            $this->store,
            new HostingOffers($plans, $this->servers, $this->clock, true),
            $this->servers,
            new MysqlBillingStore($connection, $repository),
            new MysqlTaxRateStore($connection, $repository),
            $this->orders,
            new RecordingLock(),
            new ScriptedRateLimiter(),
            AuditFixtures::trail(),
            $this->clock,
            '2026-12-26',
        );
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
        $this->pay($orderId);

        return $orderId;
    }

    private function pay(string $orderId): void
    {
        $invoice = $this->orders->invoiceForOrder(self::ALICE, $orderId);
        self::assertNotNull($invoice);
        $query = self::pdo()->prepare('SELECT id FROM invoices WHERE order_id = ?');
        $query->execute([$orderId]);
        $now = $this->clock->now();
        $total = Money::of($invoice['total'], 'NGN');
        $attempt = new NewPaymentAttempt(bin2hex(random_bytes(16)), PaymentReference::generate($now), self::ALICE, (string) $query->fetchColumn(), self::ALICE_ID, Gateway::Paystack, $total, 'pay-' . $orderId, hash('sha256', $orderId), $now);
        self::assertTrue($this->attempts->create($attempt));
        self::assertTrue($this->attempts->markCheckoutReady($attempt->id, 'https://checkout.paystack.com/abc', $now, $now->modify('+120 seconds')));
        $this->attempts->recordSuccess($attempt->id, new GatewayVerification($attempt->reference, PaymentOutcome::Succeeded, $total, (string) random_int(1, 1_000_000_000), $now, null), $now);
        $this->jobs->start($orderId, $now);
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
        (new ProvisioningWorker($this->jobs, $this->clock, [$handler, new HostingChangeHandler($this->store, $this->switcher(), AuditFixtures::trail(), $this->clock)]))->runOnce();
    }

    private function switcher(): HostingPackageSwitch
    {
        $switches = $this->createStub(SwitchReader::class);
        $switches->method('isOn')->willReturnCallback(fn (): bool => $this->writes);

        return new HostingPackageSwitch($this->servers, $this->accounts, new HostingWriteGuard(true, $switches));
    }

    /** The provider worker's plan changes, until there is nothing due. */
    private function changePlans(): int
    {
        $worker = new HostingPlanChangeWorker($this->store, $this->servers, $this->accounts, $this->switcher(), $this->refunds, AuditFixtures::trail(), $this->clock);
        $done = 0;
        while ($worker->runOnce() === 1) {
            self::assertLessThan(20, ++$done);
        }

        return $done;
    }

    private function hosted(string $domain): string
    {
        $this->paid($domain);
        $this->work();
        $id = $this->services->listFor(self::ALICE)[0]['id'];
        self::assertIsString($id);

        return $id;
    }

    private function days(int $days): void
    {
        $this->clock->advance('+' . $days . ' days');
        $this->servers->recordReading(self::SERVER, new ServerReading(0, 10, SimulatedHostingServers::PACKAGES), $this->clock->now());
    }

    /** @return array{state: ?string, code: ?string, id: string, pay: int, credit: int} the change as the page shows it */
    private function change(string $serviceId): array
    {
        $change = $this->changes->options(self::ALICE, $serviceId)['change'];
        $change = is_array($change) ? $change : [];
        $quote = is_array($change['quote'] ?? null) ? $change['quote'] : [];
        $text = static fn (string $key): ?string => is_string($change[$key] ?? null) ? $change[$key] : null;

        return ['state' => $text('state'), 'code' => $text('code'), 'id' => $text('id') ?? '', 'pay' => is_int($quote['pay'] ?? null) ? $quote['pay'] : 0, 'credit' => is_int($quote['credit'] ?? null) ? $quote['credit'] : 0];
    }

    /**
     * Asks for a plan, has it checked and confirms what is shown.
     *
     * @return array{?string, int, int} order ID, to pay, credit
     */
    private function move(string $serviceId, string $plan): array
    {
        $this->clock->advance('+1 second');
        $this->changes->ask(self::ALICE_ID, self::ALICE, ['service_id' => $serviceId, 'plan' => $plan]);
        $this->changePlans();
        $c = $this->change($serviceId);
        self::assertSame('fits', $c['state'], (string) $c['code']);
        $placed = $this->changes->confirm(self::ALICE_ID, self::ALICE, AuditFixtures::client(), ['service_id' => $serviceId, 'change' => $c['id'], 'pay' => $c['pay'], 'credit' => $c['credit'], 'accept_terms' => true]);

        return [$placed['order_id'], $c['pay'], $c['credit']];
    }

    /** @param \Closure(): mixed $call */
    private static function refusal(\Closure $call): string
    {
        try {
            $call();
        } catch (PlanChangeRefused $e) {
            return $e->reason;
        }

        return 'allowed';
    }

    /** @return list<array<string, mixed>> */
    private static function rows(string $sql): array
    {
        $query = self::pdo()->query($sql);
        self::assertNotFalse($query);
        /** @var list<array<string, mixed>> */
        return $query->fetchAll(\PDO::FETCH_ASSOC);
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

    /** H-23, H-25: pay the difference for the days left, then get the plan; moving back gives the same amount as credit. */
    public function testALargerPlanIsPaidForThenAppliedAndASmallerOneGivesCredit(): void
    {
        $id = $this->hosted('simulate-verified-shop.com');
        $this->days(100);
        $options = $this->changes->options(self::ALICE, $id);
        self::assertSame(['Starter', 265, null, null], [$options['plan'], $options['days_left'], $options['problem'], $options['change']]);
        self::assertIsArray($options['plans']);
        self::assertSame(['business', 'pro'], array_column($options['plans'], 'plan'));

        // 3,000,000 x 265 / 365, plus 7.5 % VAT.
        [$orderId, $pay, $credit] = $this->move($id, 'business');
        self::assertSame([2_178_082 + 163_356, 0], [$pay, $credit]);
        self::assertIsString($orderId);
        self::assertSame('ordered', $this->change($id)['state']);
        self::assertSame('Starter', $this->services->listFor(self::ALICE)[0]['plan'], 'nothing before payment');
        $this->work();
        self::assertSame('Starter', $this->services->listFor(self::ALICE)[0]['plan']);
        self::assertSame('plan_change_pending', self::refusal(fn (): array => $this->changes->ask(self::ALICE_ID, self::ALICE, ['service_id' => $id, 'plan' => 'pro'])));

        $this->pay($orderId);
        $this->work();
        self::assertSame(['succeeded', null], $this->job($orderId));
        $list = $this->services->listFor(self::ALICE);
        self::assertSame([1, 'Business', '2027-12-01'], [count($list), $list[0]['plan'], $list[0]['paid_until']?->format('Y-m-d')]);
        self::assertSame([['package' => 'paxofi_business']], self::rows('SELECT package FROM hosting_simulated_accounts'));
        self::assertSame('done', $this->change($id)['state']);
        self::assertStringContainsString('Change of hosting plan: Business', json_encode(self::rows('SELECT description FROM invoice_lines'), JSON_THROW_ON_ERROR));

        [$none, $pay, $credit] = $this->move($id, 'starter');
        self::assertSame([null, 0, 2_178_082 + 163_356], [$none, $pay, $credit]);
        self::assertSame('applying', $this->change($id)['state']);
        self::assertSame([], self::rows('SELECT id FROM refunds'), 'no credit before the server has the smaller plan');
        self::assertSame(2, $this->changePlans());
        self::assertSame(['done', 'Starter'], [$this->change($id)['state'], $this->services->listFor(self::ALICE)[0]['plan']]);
        self::assertEquals([['amount_minor' => 2_341_438, 'state' => 'completed', 'destination' => 'credit', 'requested_via' => 'plan_change']], self::rows('SELECT amount_minor, state, destination, requested_via FROM refunds'));
        self::assertEquals([['net_minor' => 2_178_082, 'tax_minor' => 163_356]], self::rows('SELECT net_minor, tax_minor FROM credit_notes'));
        $latest = $this->store->latest($id);
        self::assertNotNull($latest);
        self::assertSame(['amount' => 2_341_438, 'waiting' => false], $this->store->creditOf($latest->id));
        self::assertSame([], $this->store->credits($latest->id));

        // The same refund ID again books nothing.
        $again = self::rows('SELECT id, invoice_id FROM refunds')[0];
        self::assertIsString($again['id']);
        self::assertIsString($again['invoice_id']);
        self::assertSame(RefundState::Completed, $this->refunds->creditPlanChange($again['id'], $again['invoice_id'], 2_341_438, $this->clock->now())->state);
        self::assertCount(1, self::rows('SELECT id FROM credit_notes'));
        // Up again costs the same: the paid-back line gives nothing twice.
        self::assertSame(2_341_438, $this->move($id, 'business')[1]);
    }

    /** H-24: what the account uses must fit; H-26: a large credit waits for a second person. */
    public function testASmallerPlanMustFitAndALargeCreditWaitsForStaff(): void
    {
        $id = $this->hosted('simulate-verified-big.com');
        $order = $this->move($id, 'pro')[0];
        self::assertIsString($order);
        $this->pay($order);
        $this->work();
        self::assertSame('Pro', $this->services->listFor(self::ALICE)[0]['plan']);

        self::pdo()->exec("UPDATE hosting_simulated_accounts SET domain = 'simulate-full-big.com'");
        $this->clock->advance('+1 second');
        $this->changes->ask(self::ALICE_ID, self::ALICE, ['service_id' => $id, 'plan' => 'starter']);
        self::assertSame('checking', $this->change($id)['state']);
        $this->changePlans();
        self::assertSame(['refused', 'over_disk'], [$this->change($id)['state'], $this->change($id)['code']]);
        self::pdo()->exec("UPDATE hosting_simulated_accounts SET domain = 'simulate-verified-big.com'");

        $credit = $this->move($id, 'starter')[2];
        self::assertSame(88_000_000 + 6_600_000, $credit);
        $this->writes = false;
        self::assertSame(1, $this->changePlans());
        self::assertSame(['Pro', 'applying'], [$this->services->listFor(self::ALICE)[0]['plan'], $this->change($id)['state']], 'switched off: it waits');
        self::assertSame(['plan' => 'Starter', 'state' => 'applying', 'code' => 'hosting_writes_off'], $this->services->search('simulate', 10)[0]['change']);
        $this->writes = true;
        $this->days(1);
        self::assertSame(2, $this->changePlans());
        $latest = $this->store->latest($id);
        self::assertNotNull($latest);
        self::assertSame(['amount' => $credit, 'waiting' => true], $this->store->creditOf($latest->id));
        self::assertSame([], self::rows('SELECT id FROM credit_notes'));
        self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, 'bola@example.test', ?, 'Bola', 'active', NOW(6), ?)")
            ->execute([self::STAFF, hash('sha256', 'bola@example.test'), random_bytes(32)]);
        $refund = self::rows('SELECT id FROM refunds')[0]['id'];
        self::assertIsString($refund);
        $this->refunds->approve($refund, self::STAFF, $this->clock->now());
        self::assertSame(['amount' => $credit, 'waiting' => false], $this->store->creditOf($latest->id));
    }

    /** H-23: nobody else, no stale or altered amount, no late term, and an unpaid order that ended makes room. */
    public function testWhatIsRefused(): void
    {
        $id = $this->hosted('simulate-verified-shop.com');
        $ask = fn (string $identity, string $account, mixed $plan): string => self::refusal(fn (): array => $this->changes->ask($identity, $account, ['service_id' => $id, 'plan' => $plan]));
        self::assertSame('service_not_found', self::refusal(fn (): array => $this->changes->options(self::BOB, $id)), 'H-01');
        self::assertSame(
            ['not_permitted', 'plan_change_unavailable', 'plan_change_unavailable', 'malformed_request', 'allowed'],
            [$ask(self::ALICE_ID, self::BOB, 'pro'), $ask(self::ALICE_ID, self::ALICE, 'starter'), $ask(self::ALICE_ID, self::ALICE, 'other'), $ask(self::ALICE_ID, self::ALICE, 5), $ask(self::ALICE_ID, self::ALICE, 'business')],
        );
        $confirm = fn (int $pay, bool $terms = true): string => self::refusal(fn (): array => $this->changes->confirm(self::ALICE_ID, self::ALICE, AuditFixtures::client(), [
            'service_id' => $id, 'change' => $this->change($id)['id'], 'pay' => $pay, 'credit' => 0, 'accept_terms' => $terms,
        ]));
        $before = $confirm(3_225_000);
        $this->changePlans();
        self::assertSame(['plan_change_not_ready', 'price_changed', 'terms_not_accepted'], [$before, $confirm(1), $confirm(3_225_000, false)]);
        $this->clock->advance('+30 minutes');
        self::assertNull($this->change($id)['state'], 'a check is good for 30 minutes');

        $orderId = $this->move($id, 'business')[0];
        self::pdo()->prepare("UPDATE orders SET status = 'cancelled' WHERE id = ?")->execute([$orderId]);
        self::assertNull($this->change($id)['state']);
        self::assertSame('allowed', $ask(self::ALICE_ID, self::ALICE, 'business'));

        $this->days(360);
        self::assertSame(['term_ending', []], [$this->changes->options(self::ALICE, $id)['problem'], $this->changes->options(self::ALICE, $id)['plans']]);
        self::assertSame('term_ending', $ask(self::ALICE_ID, self::ALICE, 'business'));

        $this->expectException(\PDOException::class);
        self::pdo()->exec("UPDATE hosting_services SET term_price_minor = NULL");
    }
}
