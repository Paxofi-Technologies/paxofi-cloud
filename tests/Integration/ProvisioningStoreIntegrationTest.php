<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Checkout\NewOrder;
use PaxofiCloud\Application\Checkout\NewOrderLine;
use PaxofiCloud\Application\Contracts\ProvisioningJobStore;
use PaxofiCloud\Application\Payments\GatewayVerification;
use PaxofiCloud\Application\Payments\NewPaymentAttempt;
use PaxofiCloud\Application\Payments\NewRefund;
use PaxofiCloud\Application\Payments\PaymentOutcome;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Billing\TaxRate;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Money\Money;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Payments\RefundDestination;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\StaffJobAction;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Application\Provisioning\StaffActionResult;
use PaxofiCloud\Application\Provisioning\FraudReleaseResult;
use PaxofiCloud\Infrastructure\Billing\MysqlBillingStore;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Ledger\MysqlLedger;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Orders\MysqlOrderStore;
use PaxofiCloud\Infrastructure\Payments\MysqlPaymentAttemptStore;
use PaxofiCloud\Infrastructure\Payments\MysqlRefundStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningJobStore;
use PaxofiCloud\Infrastructure\Provisioning\MysqlRegistrationStore;
use PaxofiCloud\Application\Provisioning\Registration\RegisteredDomain;
use PaxofiCloud\Infrastructure\Provisioning\MysqlProvisioningAlertStore;
use PaxofiCloud\Infrastructure\Orders\MysqlAdminOrderSearch;
use PaxofiCloud\Application\Orders\AdminOrderQuery;
use PDOException;

/**
 * Migrations 0041-0042, MysqlProvisioningJobStore and MysqlRegistrationStore on
 * MySQL 8.4 (THREAT-MODEL-PROVISIONING.md PV-1 to PV-12, PV-17, PV-23; PV-T1 to PV-T4). The order has
 * two domain lines and is paid through the real payment store.
 */
final class ProvisioningStoreIntegrationTest extends IntegrationTestCase
{
    private MysqlOrderStore $orderStore;
    private const string ALICE = 'd1000000000000000000000000000001';
    private const string ALICE_ID = 'd2000000000000000000000000000001';
    private const string BOLA = 'b1000000000000000000000000000001';
    private const string CHIKA = 'b1000000000000000000000000000002';
    private const int TOTAL = 107_500_000;

    private MysqlProvisioningJobStore $jobs;
    private MysqlRegistrationStore $registrations;
    private MysqlPaymentAttemptStore $attempts;
    private MysqlRefundStore $refunds;
    private string $orderId;
    private string $invoiceId;
    private \DateTimeImmutable $now;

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
        $pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Test')")->execute([self::ALICE]);
        $pdo->prepare("INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
            VALUES (?, 'alice@example.test', ?, 'Alice', '+2348000000000', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))")
            ->execute([self::ALICE_ID, hash('sha256', 'alice@example.test')]);
        $pdo->prepare("INSERT INTO account_members (account_id, identity_id, role, created_at) VALUES (?, ?, 'owner', NOW(6))")->execute([self::ALICE, self::ALICE_ID]);
        $pdo->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, 'bola@example.test', ?, 'Bola', 'active', NOW(6), ?)")
            ->execute([self::BOLA, hash('sha256', 'bola@example.test'), random_bytes(32)]);
        $pdo->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, 'chika@example.test', ?, 'Chika', 'active', NOW(6), ?)")
            ->execute([self::CHIKA, hash('sha256', 'chika@example.test'), random_bytes(32)]);
        $details = BillingDetails::fromInput([
            'full_name' => 'Alice Test', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        (new MysqlBillingStore($connection, $repository))->save(self::ALICE, $details, Currency::NGN, new \DateTimeImmutable('2026-12-08 09:00:00 UTC'));
        $this->now = new \DateTimeImmutable('2026-12-08 10:00:00 UTC');
        $ledger = new MysqlLedger($connection, $repository, $transactions);
        $this->orderId = bin2hex(random_bytes(16));
        $this->orderStore = new MysqlOrderStore($connection, $repository, $transactions, $ledger);
        $this->orderStore->place(new NewOrder(
            $this->orderId,
            bin2hex(random_bytes(16)),
            self::ALICE,
            self::ALICE_ID,
            Currency::NGN,
            new TaxRate('NG', 'VAT', new BasisPoints(750)),
            $details,
            'NG',
            false,
            '2026-10-01',
            'order-key-000000001',
            hash('sha256', 'order-key-000000001'),
            $this->now,
            $this->now->modify('+72 hours'),
            [
                // PV-103: the customer chose to publish the .com line, with consent.
                new NewOrderLine('paxofi-test.com', 50_000_000, 3_750_000, 53_750_000, 'domainnameapi', 1000, 'USD', str_repeat('f', 32), WhoisPrivacy::Public, $this->now),
                new NewOrderLine('paxofi-test.com.ng', 50_000_000, 3_750_000, 53_750_000, 'go54', 300_000, 'NGN', str_repeat('f', 32)),
            ],
        ));
        $invoiceId = self::column("SELECT id FROM invoices WHERE order_id = '{$this->orderId}'");
        self::assertIsString($invoiceId);
        $this->invoiceId = $invoiceId;
        $this->attempts = new MysqlPaymentAttemptStore($connection, $repository, $transactions, $ledger);
        $this->refunds = new MysqlRefundStore($connection, $repository, $transactions, $ledger);
        $this->jobs = new MysqlProvisioningJobStore($connection, $repository, $transactions);
        $this->registrations = new MysqlRegistrationStore($connection, $repository);
    }

    private function pay(): PaymentReference
    {
        $attempt = new NewPaymentAttempt(
            bin2hex(random_bytes(16)), PaymentReference::generate($this->now), self::ALICE, $this->invoiceId, self::ALICE_ID, Gateway::Paystack,
            Money::of(self::TOTAL, 'NGN'), 'pay-key-00000000001', hash('sha256', 'pay-key-00000000001'), $this->now,
        );
        self::assertTrue($this->attempts->create($attempt));
        self::assertTrue($this->attempts->markCheckoutReady($attempt->id, 'https://checkout.paystack.com/abc', $this->now, $this->now->modify('+120 seconds')));
        $this->attempts->recordSuccess($attempt->id, new GatewayVerification($attempt->reference, PaymentOutcome::Succeeded, Money::of(self::TOTAL, 'NGN'), '4099260516', $this->now, null), $this->now);

        return $attempt->reference;
    }

    public function testAPaidOrderStartsOnceWithOneQueuedJobPerLine(): void
    {
        self::assertSame([], $this->jobs->paidOrders(10), 'unpaid orders are not started');
        $this->pay();

        self::assertSame([['order_id' => $this->orderId, 'account_id' => self::ALICE]], $this->jobs->paidOrders(10));
        self::assertSame(ProvisioningJobStore::STARTED, $this->jobs->start($this->orderId, $this->now));
        self::assertSame(ProvisioningJobStore::GONE, $this->jobs->start($this->orderId, $this->now), 'PV-T1: a second start does nothing');

        self::assertSame('fulfilling', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));
        self::assertSame(2, self::rows("SELECT COUNT(*) FROM provisioning_jobs WHERE state = 'queued'"));
        self::assertSame(2, self::rows("SELECT COUNT(*) FROM provisioning_job_events WHERE event = 'created'"));
        $view = $this->jobs->forOrder($this->orderId);
        self::assertSame(['paxofi-test.com', 'paxofi-test.com.ng'], array_column($view, 'domain'));
        self::assertSame(['created'], array_column($view[0]['events'], 'event'));

        $this->expectException(PDOException::class);
        self::pdo()->exec("INSERT INTO provisioning_jobs (id, order_id, line_no, kind, state, next_attempt_at, created_at, state_changed_at)
            VALUES ('" . str_repeat('a', 32) . "', '{$this->orderId}', 1, 'domain_register', 'queued', NOW(6), NOW(6), NOW(6))");
    }

    public function testAnOpenRefundHoldsTheStartAndAFlaggedOrderIsHeldForReview(): void
    {
        $payment = $this->pay();
        $this->refunds->request(new NewRefund(bin2hex(random_bytes(16)), $payment, self::TOTAL, RefundDestination::Gateway, RefundReason::CustomerRequest, 'note', self::BOLA, $this->now));

        self::assertSame([], $this->jobs->paidOrders(10), 'PV-2: the refund waits for a second approver');
        self::assertSame(ProvisioningJobStore::WAITING, $this->jobs->start($this->orderId, $this->now));
        self::assertSame(0, self::rows('SELECT COUNT(*) FROM provisioning_jobs'));

        self::pdo()->exec("UPDATE refunds SET state = 'rejected'");
        self::pdo()->exec("UPDATE orders SET flagged_for_review = 1 WHERE id = '{$this->orderId}'");
        self::assertSame(ProvisioningJobStore::FRAUD_HOLD, $this->jobs->start($this->orderId, $this->now));
        self::assertSame('fraud_review', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));
        self::assertSame(0, self::rows('SELECT COUNT(*) FROM provisioning_jobs'), 'PV-3: no jobs while held');
        $held = (new MysqlProvisioningAlertStore(Resolve::get(AppFactory::create(self::basePath())->container(), Repository::class)))->waitingJobs();
        self::assertSame([0, 1], [$held->count, $held->held], 'PV-70: the held order is counted in the summary');
    }

    public function testAReleasedOrderGoesStraightToFulfillingWithItsJobsOnce(): void
    {
        // PV-60 to PV-62, PV-T40.
        $this->pay();
        self::pdo()->exec("UPDATE orders SET flagged_for_review = 1 WHERE id = '{$this->orderId}'");
        self::assertSame(FraudReleaseResult::NOT_HELD, $this->jobs->releaseFraudHold($this->orderId, $this->now)->result, 'a paid order is not held yet');
        self::assertSame(ProvisioningJobStore::FRAUD_HOLD, $this->jobs->start($this->orderId, $this->now));

        $released = $this->jobs->releaseFraudHold($this->orderId, $this->now);
        self::assertSame([FraudReleaseResult::RELEASED, self::ALICE, 2], [$released->result, $released->accountId, $released->jobs]);
        self::assertSame('fulfilling', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));
        self::assertSame(1, self::rows("SELECT COUNT(*) FROM orders WHERE flagged_for_review = 1"), 'the flag stays as the record of the hold');
        self::assertSame(2, self::rows("SELECT COUNT(*) FROM provisioning_jobs WHERE state = 'queued'"));
        self::assertSame(2, self::rows("SELECT COUNT(*) FROM provisioning_job_events WHERE event = 'created'"));
        self::assertSame([], $this->jobs->paidOrders(10), 'never back to paid, so the starter cannot hold it again');

        self::assertSame(FraudReleaseResult::NOT_HELD, $this->jobs->releaseFraudHold($this->orderId, $this->now)->result);
        self::assertSame(2, self::rows('SELECT COUNT(*) FROM provisioning_jobs'));
        self::assertSame(FraudReleaseResult::NOT_FOUND, $this->jobs->releaseFraudHold(str_repeat('0', 32), $this->now)->result);
    }

    public function testARejectionRefundBlocksTheReleaseAndCancelsTheHeldOrder(): void
    {
        // PV-61, PV-63, PV-T39, PV-T41: the full refund is the rejection.
        $payment = $this->pay();
        self::pdo()->exec("UPDATE orders SET flagged_for_review = 1 WHERE id = '{$this->orderId}'");
        self::assertSame(ProvisioningJobStore::FRAUD_HOLD, $this->jobs->start($this->orderId, $this->now));
        $refund = $this->refunds->request(new NewRefund(bin2hex(random_bytes(16)), $payment, self::TOTAL, RefundDestination::Gateway, RefundReason::SuspectedFraud, 'note', self::BOLA, $this->now));

        self::assertSame(FraudReleaseResult::REFUND_OPEN, $this->jobs->releaseFraudHold($this->orderId, $this->now)->result);
        self::assertSame('fraud_review', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));

        $approved = $this->refunds->approve($refund->refundId, self::CHIKA, $this->now);
        self::assertTrue($approved->orderCancelled);
        self::assertSame('cancelled', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));
        self::assertSame('suspected_fraud', self::column('SELECT reason FROM refunds'));
        self::assertSame(FraudReleaseResult::NOT_HELD, $this->jobs->releaseFraudHold($this->orderId, $this->now)->result);
        self::assertSame(0, self::rows('SELECT COUNT(*) FROM provisioning_jobs'));
    }

    public function testAnUnpaidHeldOrderIsNotReleased(): void
    {
        $this->pay();
        self::pdo()->exec("UPDATE orders SET status = 'fraud_review' WHERE id = '{$this->orderId}'");
        self::pdo()->exec("UPDATE invoices SET status = 'refunded' WHERE id = '{$this->invoiceId}'");
        self::assertSame(FraudReleaseResult::NOT_PAID, $this->jobs->releaseFraudHold($this->orderId, $this->now)->result);
        self::assertSame('fraud_review', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));
    }

    public function testClaimsAreExclusiveLeasesAndOnlyTheLeaseHolderRecordsTheResult(): void
    {
        $this->pay();
        $this->jobs->start($this->orderId, $this->now);
        $kinds = [JobKind::DomainRegister];

        $first = $this->jobs->claim($kinds, $this->now, 600);
        $second = $this->jobs->claim($kinds, $this->now, 600);
        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotSame($first->id, $second->id);
        self::assertNull($this->jobs->claim($kinds, $this->now, 600), 'both jobs are leased');

        // The first worker dies; its lease runs out and the job comes back uncertain (PV-7).
        $later = $this->now->modify('+11 minutes');
        self::assertCount(2, $this->jobs->reclaimExpired($later));
        $again = $this->jobs->claim($kinds, $later, 600);
        self::assertNotNull($again);
        self::assertTrue($again->uncertain);
        self::assertSame(2, $again->attempt);
        self::assertFalse($this->jobs->finish($first->id === $again->id ? $first : $second, JobState::Failed, 'late', null, false, null, $later), 'PV-T3');

        self::assertTrue($this->jobs->finish($again, JobState::Succeeded, null, 'DNA-123', true, null, $later));
        self::assertSame('fulfilling', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"), 'one job is still open');
        $last = $this->jobs->claim($kinds, $later, 600);
        self::assertNotNull($last);
        self::assertTrue($this->jobs->finish($last, JobState::Failed, 'name_taken', null, true, null, $later));

        self::assertSame('partially_fulfilled', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));
        self::assertSame('DNA-123', self::column("SELECT provider_ref FROM provisioning_jobs WHERE state = 'succeeded'"));
        self::assertSame(
            ['created', 'claimed', 'lease_expired', 'claimed', 'succeeded'],
            array_column($this->jobs->forOrder($this->orderId)[$again->lineNo - 1]['events'], 'event'),
        );
    }

    public function testARetryIsDueAtItsTimeAndTheTableRefusesBadCodes(): void
    {
        $this->pay();
        $this->jobs->start($this->orderId, $this->now);
        $job = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        self::assertNotNull($job);
        self::assertTrue($this->jobs->finish($job, JobState::RetryWait, 'rate_limited', null, false, $this->now->modify('+1 minute'), $this->now));

        $other = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        self::assertNotNull($other);
        self::assertNotSame($job->id, $other->id, 'the retried job is not due yet');
        self::assertNull($this->jobs->claim([JobKind::DomainRegister], $this->now->modify('+30 seconds'), 600));
        self::assertSame($job->id, $this->jobs->claim([JobKind::DomainRegister], $this->now->modify('+61 seconds'), 600)?->id);

        $this->expectException(PDOException::class);
        self::pdo()->exec("UPDATE provisioning_jobs SET last_code = 'Provider said <b>no</b>' WHERE id = '{$job->id}'");
    }

    public function testStaffActionsChangeOnlyAWaitingJobAndRollTheOrderUp(): void
    {
        // PV-26 to PV-31, PV-T17, PV-T18.
        $this->pay();
        $this->jobs->start($this->orderId, $this->now);
        $kinds = [JobKind::DomainRegister];
        $a = $this->jobs->claim($kinds, $this->now, 600);
        $b = $this->jobs->claim($kinds, $this->now, 600);
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertTrue($this->jobs->finish($a, JobState::NeedsStaff, 'loss_hold', null, false, null, $this->now));
        self::assertTrue($this->jobs->finish($b, JobState::NeedsStaff, 'registration_unconfirmed', null, true, null, $this->now));

        self::assertSame(StaffActionResult::JOB_NOT_FOUND, $this->jobs->staffAction(str_repeat('0', 32), StaffJobAction::Retry, false, $this->now)->result);
        self::assertSame(StaffJobAction::NOT_ALLOWED, $this->jobs->staffAction($b->id, StaffJobAction::ApprovePrice, true, $this->now)->result);
        self::assertSame(StaffJobAction::CONFIRM_REQUIRED, $this->jobs->staffAction($b->id, StaffJobAction::GiveUp, false, $this->now)->result);
        self::assertSame('needs_staff', self::column("SELECT state FROM provisioning_jobs WHERE id = '{$b->id}'"), 'a refusal changes nothing');

        $approved = $this->jobs->staffAction($a->id, StaffJobAction::ApprovePrice, false, $this->now);
        self::assertSame([StaffActionResult::ACTED, $this->orderId, self::ALICE, 'loss_hold', false], [$approved->result, $approved->orderId, $approved->accountId, $approved->lastCode, $approved->uncertain]);
        self::assertSame(StaffActionResult::JOB_NOT_WAITING, $this->jobs->staffAction($a->id, StaffJobAction::GiveUp, false, $this->now)->result, 'acted on once');
        $again = $this->jobs->claim($kinds, $this->now, 600);
        self::assertNotNull($again);
        self::assertSame([$a->id, 1, true, false], [$again->id, $again->attempt, $again->lossApproved, $again->uncertain], 'fresh attempts, approved price');

        // Give up the uncertain one with the stated check: the other job is still running, so the order stays fulfilling.
        self::assertSame(StaffActionResult::ACTED, $this->jobs->staffAction($b->id, StaffJobAction::GiveUp, true, $this->now)->result);
        self::assertSame(['failed', 'staff_gave_up'], [self::column("SELECT state FROM provisioning_jobs WHERE id = '{$b->id}'"), self::column("SELECT last_code FROM provisioning_jobs WHERE id = '{$b->id}'")]);
        self::assertSame('fulfilling', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));
        self::assertTrue($this->jobs->finish($again, JobState::Succeeded, null, 'DNA-9', false, null, $this->now));
        self::assertSame('partially_fulfilled', self::column("SELECT status FROM orders WHERE id = '{$this->orderId}'"));

        $view = $this->jobs->forOrder($this->orderId);
        $events = array_merge(...array_map(static fn (array $job): array => $job['events'], $view));
        $actions = array_column(array_filter($events, static fn (array $e): bool => $e['event'] === 'staff_action'), 'code');
        sort($actions);
        self::assertSame(['approve_price', 'give_up'], $actions);
        self::assertSame([[], []], array_column($view, 'actions'), 'finished jobs offer nothing');
    }

    public function testTheLineKeepsTheCustomersChoiceAndStaffCanOnlySwitchItToPrivate(): void
    {
        // PV-102, PV-103, PV-109: stored on the line, read by registration, shown on the order.
        self::assertSame('2026-12-08 10:00:00.000000', self::column("SELECT whois_public_consent_at FROM order_lines WHERE order_id = '{$this->orderId}' AND line_no = 1"));
        self::assertSame(WhoisPrivacy::Public, $this->registrations->line($this->orderId, 1)?->privacy);
        self::assertSame(WhoisPrivacy::Private, $this->registrations->line($this->orderId, 2)?->privacy);
        self::assertSame(['public', 'private'], array_column($this->orderStore->find(self::ALICE, $this->orderId)['lines'] ?? [], 'whois_privacy'));

        $this->pay();
        $this->jobs->start($this->orderId, $this->now);
        $first = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        $second = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        self::assertNotNull($first);
        self::assertNotNull($second);
        $byLine = [$first->lineNo => $first, $second->lineNo => $second];
        // PV-108 (2): never while the worker holds the job.
        self::assertSame(StaffActionResult::JOB_NOT_WAITING, $this->jobs->makeLinePrivate($byLine[1]->id, self::BOLA, 'Customer asked', $this->now)->result);
        self::assertTrue($this->jobs->finish($byLine[1], JobState::NeedsStaff, 'loss_hold', null, false, null, $this->now));
        self::assertTrue($this->jobs->finish($byLine[2], JobState::NeedsStaff, 'loss_hold', null, false, null, $this->now));

        self::assertSame(StaffActionResult::ALREADY_PRIVATE, $this->jobs->makeLinePrivate($byLine[2]->id, self::BOLA, 'Customer asked', $this->now)->result);
        $made = $this->jobs->makeLinePrivate($byLine[1]->id, self::BOLA, 'Customer asked by email', $this->now);
        self::assertSame([StaffActionResult::ACTED, $this->orderId, self::ALICE], [$made->result, $made->orderId, $made->accountId]);
        self::assertSame(StaffActionResult::ALREADY_PRIVATE, $this->jobs->makeLinePrivate($byLine[1]->id, self::CHIKA, 'Again', $this->now)->result, 'one change per line');

        self::assertSame(WhoisPrivacy::Private, $this->registrations->line($this->orderId, 1)?->privacy, 'registration reads the staff change first');
        self::assertSame(['private', 'private'], array_column($this->orderStore->find(self::ALICE, $this->orderId)['lines'] ?? [], 'whois_privacy'));
        self::assertSame('Customer asked by email', self::column("SELECT reason FROM order_line_privacy_changes WHERE order_id = '{$this->orderId}' AND line_no = 1"));
        self::assertSame(self::BOLA, self::column("SELECT staff_id FROM order_line_privacy_changes WHERE order_id = '{$this->orderId}' AND line_no = 1"));
        self::assertSame('public', self::column("SELECT whois_privacy FROM order_lines WHERE order_id = '{$this->orderId}' AND line_no = 1"), 'the customer\'s own choice is kept as it was');
        self::assertSame(1, self::rows("SELECT COUNT(*) FROM provisioning_job_events WHERE job_id = '{$byLine[1]->id}' AND event = 'staff_action' AND code = 'make_private'"));
        self::assertSame('needs_staff', self::column("SELECT state FROM provisioning_jobs WHERE id = '{$byLine[1]->id}'"));
    }

    /** PV-7, PV-41, PV-45, PV-48: what staff alerts read, and where staff find the order. */
    public function testStaffAlertReadsAndTheAttentionFilter(): void
    {
        $this->pay();
        $this->jobs->start($this->orderId, $this->now);
        $repository = Resolve::get(AppFactory::create(self::basePath())->container(), Repository::class);
        $alerts = new MysqlProvisioningAlertStore($repository);
        $search = new MysqlAdminOrderSearch($repository);

        self::assertNull($alerts->orderNumber(str_repeat('0', 32)));
        self::assertMatchesRegularExpression('/^PXO-2026-\d{6}$/', (string) $alerts->orderNumber($this->orderId));
        $none = $alerts->waitingJobs();
        self::assertSame([0, 0, null, 0], [$none->count, $none->uncertain, $none->oldestSince, $none->held]);
        self::assertCount(0, $search->search(AdminOrderQuery::from(['attention' => '1']), 10));

        $kinds = [JobKind::DomainRegister];
        $a = $this->jobs->claim($kinds, $this->now, 600);
        $b = $this->jobs->claim($kinds, $this->now, 600);
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertTrue($this->jobs->finish($a, JobState::NeedsStaff, 'loss_hold', null, false, null, $this->now));

        // The other job's lease runs out on its last attempt: it goes to staff, uncertain (PV-7).
        self::pdo()->exec("UPDATE provisioning_jobs SET attempts = 6 WHERE id = '{$b->id}'");
        $later = $this->now->modify('+11 minutes');
        $reclaimed = $this->jobs->reclaimExpired($later);
        self::assertCount(1, $reclaimed);
        self::assertSame([$this->orderId, JobKind::DomainRegister, true], [$reclaimed[0]->orderId, $reclaimed[0]->kind, $reclaimed[0]->needsStaff]);

        $waiting = $alerts->waitingJobs();
        self::assertSame([2, 1], [$waiting->count, $waiting->uncertain]);
        self::assertEquals($this->now, $waiting->oldestSince);

        $rows = $search->search(AdminOrderQuery::from(['attention' => '1']), 10);
        self::assertSame([$this->orderId], array_column($rows, 'id'), 'PV-48: listed under "Needs attention only"');
        self::assertTrue($rows[0]['needs_staff']);
    }

    /** PV-52: a deferred job goes back to retry_wait with its attempt given back; only a retry may give one back. */
    public function testADeferralGivesTheAttemptBack(): void
    {
        $this->pay();
        $this->jobs->start($this->orderId, $this->now);
        $job = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        self::assertNotNull($job);
        self::assertSame(1, $job->attempt);

        $due = $this->now->modify('+6 minutes');
        self::assertTrue($this->jobs->finish($job, JobState::RetryWait, 'circuit_open', null, false, $due, $this->now, attemptUsed: false));
        self::assertSame(['retry_wait', 0, 'circuit_open'], [
            self::column("SELECT state FROM provisioning_jobs WHERE id = '{$job->id}'"),
            self::rows("SELECT attempts FROM provisioning_jobs WHERE id = '{$job->id}'"),
            self::column("SELECT last_code FROM provisioning_jobs WHERE id = '{$job->id}'"),
        ]);
        $other = $this->jobs->claim([JobKind::DomainRegister], $this->now->modify('+5 minutes'), 600);
        self::assertNotNull($other);
        self::assertNotSame($job->id, $other->id, 'the deferred job is not due before its time');

        $again = $this->jobs->claim([JobKind::DomainRegister], $due, 600);
        self::assertNotNull($again);
        self::assertSame(1, $again->attempt, 'the first real call is still attempt 1');

        $this->expectException(\InvalidArgumentException::class);
        $this->jobs->finish($again, JobState::Failed, 'name_taken', null, false, null, $due, attemptUsed: false);
    }

    public function testAWaitingJobOffersItsActions(): void
    {
        $this->pay();
        $this->jobs->start($this->orderId, $this->now);
        $job = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        self::assertNotNull($job);
        self::assertTrue($this->jobs->finish($job, JobState::NeedsStaff, 'worker_lost', null, true, null, $this->now));

        $view = $this->jobs->forOrder($this->orderId)[$job->lineNo - 1];
        self::assertSame(['retry', 'register_again', 'give_up'], $view['actions']);
        self::assertFalse($view['loss_approved']);
        self::assertSame(StaffActionResult::ACTED, $this->jobs->staffAction($job->id, StaffJobAction::RegisterAgain, true, $this->now)->result);
        self::assertSame(['queued', 0, 0], [
            self::column("SELECT state FROM provisioning_jobs WHERE id = '{$job->id}'"),
            self::rows("SELECT uncertain FROM provisioning_jobs WHERE id = '{$job->id}'"),
            self::rows("SELECT attempts FROM provisioning_jobs WHERE id = '{$job->id}'"),
        ]);
    }

    private static function rows(string $sql): int
    {
        $value = self::column($sql);
        self::assertTrue(is_int($value) || is_string($value));

        return (int) $value;
    }

    private static function column(string $sql): mixed
    {
        $statement = self::pdo()->query($sql);
        self::assertNotFalse($statement);

        return $statement->fetchColumn();
    }

    public function testAFailoverMoveChangesTheLinesRegistrarOnceAndNeverBack(): void
    {
        // PV-318, PV-T150: order lines are never edited; the newest move names the registrar.
        $at = new \DateTimeImmutable('2026-12-21 09:00:00 UTC');
        self::assertSame('domainnameapi', $this->registrations->line($this->orderId, 1)?->registrar);
        self::assertSame([], $this->registrations->failedOverFrom($this->orderId, 1));

        self::assertTrue($this->registrations->recordFailover($this->orderId, 1, 'domainnameapi', 'namecheap', 31_500, $at));
        self::assertSame('namecheap', $this->registrations->line($this->orderId, 1)?->registrar);
        self::assertFalse($this->registrations->recordFailover($this->orderId, 1, 'domainnameapi', 'dynadot', 31_500, $at), 'a second move away from the same registrar');

        self::assertTrue($this->registrations->recordFailover($this->orderId, 1, 'namecheap', 'dynadot', 32_000, $at->modify('+1 minute')));
        self::assertSame('dynadot', $this->registrations->line($this->orderId, 1)?->registrar);
        self::assertSame(['domainnameapi', 'namecheap'], $this->registrations->failedOverFrom($this->orderId, 1));
        self::assertFalse($this->registrations->recordFailover($this->orderId, 1, 'dynadot', 'namecheap', 31_500, $at), 'never back to a registrar it has left');
        self::assertSame('go54', $this->registrations->line($this->orderId, 2)?->registrar, 'other lines keep their own');
        self::assertEquals('domainnameapi', self::column("SELECT registrar FROM order_lines WHERE order_id = '{$this->orderId}' AND line_no = 1"));
    }

    public function testStaffSeeAndActOnTheRegistrarALineMovedTo(): void
    {
        // PV-318: the order page and WHOIS privacy follow the move; the priced registrar is still shown.
        $search = new MysqlAdminOrderSearch(Resolve::get(AppFactory::create(self::basePath())->container(), Repository::class));
        self::assertSame([['domainnameapi', null], ['go54', null]], self::staffRegistrars($search, $this->orderId));

        self::assertTrue($this->registrations->recordFailover($this->orderId, 1, 'domainnameapi', 'go54', 31_500, $this->now));
        self::assertSame([['go54', 'domainnameapi'], ['go54', null]], self::staffRegistrars($search, $this->orderId));

        $this->pay();
        $this->jobs->start($this->orderId, $this->now);
        $first = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        $second = $this->jobs->claim([JobKind::DomainRegister], $this->now, 600);
        self::assertNotNull($first);
        self::assertNotNull($second);
        $line1 = $first->lineNo === 1 ? $first : $second;
        self::assertTrue($this->jobs->finish($line1, JobState::NeedsStaff, 'loss_hold', null, false, null, $this->now));
        // Line 1 is public; go54 has no free privacy, so staff cannot switch it although domainnameapi could.
        self::assertSame(StaffActionResult::PRIVACY_NOT_OFFERED, $this->jobs->makeLinePrivate($line1->id, self::BOLA, 'Customer asked', $this->now)->result);
    }

    /** @return list<array{mixed, mixed}> each line's registrar and priced registrar, as staff see them */
    private static function staffRegistrars(MysqlAdminOrderSearch $search, string $orderId): array
    {
        $lines = $search->detail($orderId)['lines'] ?? null;
        self::assertIsArray($lines);
        $out = [];
        foreach ($lines as $line) {
            self::assertIsArray($line);
            $out[] = [$line['registrar'] ?? null, $line['priced_registrar'] ?? null];
        }

        return $out;
    }

    public function testTheRegistrationStoreReadsTheFrozenBillToAndRecordsADomainOnce(): void
    {
        // PV-17: the line, the invoice's bill-to and the owner's email.
        $line = $this->registrations->line($this->orderId, 2);
        self::assertNotNull($line);
        self::assertSame(['paxofi-test.com.ng', 1, 50_000_000, Currency::NGN, 'go54', self::ALICE], [$line->domain, $line->years, $line->priceMinor, $line->currency, $line->registrar, $line->accountId]);
        self::assertSame(['Alice Test', '1 Test Street', 'Ikeja', 'Lagos', 'NG', '+2348000000000', 'alice@example.test'], [$line->billToName, $line->billToLine1, $line->billToCity, $line->billToRegion, $line->billToCountry, $line->billToPhone, $line->ownerEmail]);
        self::assertSame('100001', $line->billToPostcode);
        self::assertNull($this->registrations->line($this->orderId, 9));

        // PV-250: a name is held once a domain of that name is recorded, whoever's it is.
        self::assertFalse($this->registrations->nameHeld('paxofi-test.com.ng'));

        // PV-23: recording the same line twice keeps the first row.
        $at = new \DateTimeImmutable('2026-12-11 09:00:00 UTC');
        $order = $this->orderId;
        $domain = static fn (string $id, ?string $ref): RegisteredDomain => new RegisteredDomain($id, self::ALICE, $order, 2, 'paxofi-test.com.ng', 'go54', $ref, true, $at, $at->modify('+1 year'));
        $this->registrations->record($domain(str_repeat('a', 32), 'SIM-1'));
        $this->registrations->record($domain(str_repeat('b', 32), 'SIM-2'));
        self::assertEquals(1, self::column("SELECT COUNT(*) FROM domains WHERE order_id = '{$this->orderId}'"));
        self::assertTrue($this->registrations->nameHeld('paxofi-test.com.ng'));
        self::assertFalse($this->registrations->nameHeld('another-name.com.ng'));
        self::assertEquals(0, self::column('SELECT COUNT(*) FROM domain_nameserver_changes'), 'PV-395: other name servers are not recorded');

        // PV-396: recording again after a crash writes the name servers that were still missing, once.
        $ours = ['ns1.paxofi.cloud', 'ns2.paxofi.cloud', 'ns3.paxofi.cloud'];
        foreach ([true, false] as $set) {
            $this->registrations->record(new RegisteredDomain(str_repeat('c', 32), self::ALICE, $order, 2, 'paxofi-test.com.ng', 'go54', null, true, $at, $at->modify('+1 year'), $ours, $set));
        }
        self::assertSame('succeeded,0,-,' . self::ALICE, self::column("SELECT GROUP_CONCAT(CONCAT_WS(',', state, attempts, COALESCE(next_attempt_at, '-'), account_id)) FROM domain_nameserver_changes"));
        self::assertSame('SIM-1', self::column("SELECT provider_ref FROM domains WHERE order_id = '{$this->orderId}'"));
        self::assertEquals(1, self::column("SELECT simulated FROM domains WHERE order_id = '{$this->orderId}'"));
        // PV-66: the customer's order shows the simulated line, and only that line.
        $customerView = $this->orderStore->find(self::ALICE, $this->orderId);
        self::assertNotNull($customerView);
        self::assertSame([false, true], array_column($customerView['lines'], 'simulated'));
        self::assertTrue($customerView['simulated']);
        self::assertTrue($this->orderStore->forAccount(self::ALICE, 10, 0)[0]['simulated']);
        self::assertSame('2027-12-11 09:00:00.000000', self::column("SELECT expires_at FROM domains WHERE order_id = '{$this->orderId}'"));

        // The database refuses a malformed name or reference even if the code did not.
        foreach (["'Bad Name.com'", "'x.com', provider_ref = 'has space'"] as $i => $bad) {
            try {
                self::pdo()->exec("INSERT INTO domains (id, account_id, order_id, line_no, name, registrar, provider_ref, simulated, registered_at, expires_at)
                    VALUES ('" . str_repeat((string) $i, 32) . "', '" . self::ALICE . "', '{$this->orderId}', 1, " . (str_contains($bad, 'provider_ref') ? "'x.com', 'go54', 'has space'" : "{$bad}, 'go54', NULL") . ", 0, NOW(6), NOW(6) + INTERVAL 1 YEAR)");
                self::fail('accepted ' . $bad);
            } catch (PDOException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
