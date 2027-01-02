<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Http\Controllers\Admin\AdminAttentionCountsController;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Persistence\Row;
use PaxofiCloud\Infrastructure\Staff\MysqlAttentionCountSource;
use PDO;

/**
 * The counts beside menu pages on MySQL 8.4 (identity §6.39, T-86): each
 * counts what its action would still take, and leaves out what this member
 * may not decide because they asked for it themselves.
 *
 * Rows are written with foreign key checks off, so each test writes only the
 * columns its count reads; the CHECK constraints still apply.
 */
final class AttentionCountsIntegrationTest extends IntegrationTestCase
{
    private const string ME = 'a0000000000000000000000000000001';
    private const string OTHER = 'b0000000000000000000000000000002';
    private const string THIRD = 'c0000000000000000000000000000003';
    private const string DISABLED = 'd0000000000000000000000000000004';
    private const string NOW = '2026-12-31 10:00:00';

    private MysqlAttentionCountSource $source;
    private PDO $pdo;
    private int $ids = 0;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $this->source = new MysqlAttentionCountSource(Resolve::get($container, Repository::class));
        $this->pdo = self::pdo();
        $this->pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
    }

    public function testTheAppWiresTheEndpoint(): void
    {
        $container = AppFactory::create(self::basePath())->container();

        self::assertInstanceOf(AdminAttentionCountsController::class, Resolve::get($container, AdminAttentionCountsController::class));
    }

    public function testAnEmptyDatabaseHasNothingWaiting(): void
    {
        $now = new \DateTimeImmutable(self::NOW . ' UTC');

        self::assertSame(0, $this->source->supportWaiting());
        self::assertSame(0, $this->source->abuseReportsWaiting());
        self::assertSame(0, $this->source->ordersNeedingStaff(true, true));
        self::assertSame(0, $this->source->refundsToDecide(self::ME));
        self::assertSame(0, $this->source->domainProposalsToDecide(self::ME));
        self::assertSame(0, $this->source->mfaResetsToApprove(self::ME, $now->modify('-1 day')));
        self::assertSame(0, $this->source->reconciliationOpen());
        self::assertSame(0, $this->source->switchRequestsToApprove(self::ME, $now));
        self::assertSame(0, $this->source->staffGrantsToApprove(self::ME));
    }

    public function testSupportCountsTicketsWaitingForOurAnswer(): void
    {
        $this->ticket('open');
        $this->ticket('open');
        $this->ticket('answered');
        $this->ticket('closed');

        self::assertSame(2, $this->source->supportWaiting());
    }

    public function testOrdersCountsEachOrderHeldForACheckOrWithAJobThatNeedsStaffOnce(): void
    {
        $this->order('fraud_review', []);                   // a paid transfer in, or a fraud flag: held for a staff check
        $this->order('fulfilling', ['needs_staff', 'succeeded']);
        $this->order('fraud_review', ['needs_staff']);      // both: counted once
        $this->order('fulfilling', ['queued', 'retry_wait']);
        $this->order('partially_fulfilled', ['failed', 'succeeded']);
        $this->order('paid', []);
        $this->order('fulfilled', ['succeeded']);

        self::assertSame(3, $this->source->ordersNeedingStaff(true, false));
        // A member who may only record outside refunds has none of this work.
        self::assertSame(0, $this->source->ordersNeedingStaff(false, true));
        self::assertSame(0, $this->source->ordersNeedingStaff(false, false));
    }

    public function testOrdersCountsCompletedOutsideRefundsNobodyHasAskedToRecordYet(): void
    {
        // Payments ER-11: what "Record this refund" would accept.
        $this->outsideRefund($this->order('fulfilled', []), 'completed');                              // counted
        $this->outsideRefund($this->order('fulfilled', []), 'completed', attemptState: 'partially_refunded'); // counted
        $twice = $this->order('fulfilled', []);
        $this->outsideRefund($twice, 'completed');
        $this->outsideRefund($twice, 'completed');                                                     // two on one order: counted once
        $this->outsideRefund($this->order('fulfilled', []), 'pending');                                // waits for the gateway (ER-3)
        $this->outsideRefund($this->order('fulfilled', []), 'failed');                                 // moved no money
        $this->outsideRefund($this->order('fulfilled', []), 'completed', claimed: true);               // asked to record: waits on Refunds
        $this->outsideRefund($this->order('fulfilled', []), 'completed', claimed: true, recorded: true); // booked
        $this->outsideRefund($this->order('fulfilled', []), 'completed', paidCurrency: 'USD');          // the ask would refuse another currency
        $this->outsideRefund($this->order('fulfilled', []), 'completed', attemptState: 'refunded');     // nothing left to refund on the payment
        $this->outsideRefund(null, 'completed');                                                       // a top-up's: no order, on the customer's credit page

        self::assertSame(3, $this->source->ordersNeedingStaff(false, true));
        // A member who may not record refunds is not shown them.
        self::assertSame(0, $this->source->ordersNeedingStaff(true, false));
    }

    public function testOrdersCountsAnOrderWithSeveralKindsOfWorkOnceAndOnlyTheKindsAskedFor(): void
    {
        $this->outsideRefund($this->order('fraud_review', ['needs_staff']), 'completed'); // all three kinds: counted once
        $this->outsideRefund($this->order('fulfilled', []), 'completed');
        $this->order('fraud_review', []);

        self::assertSame(3, $this->source->ordersNeedingStaff(true, true));
        self::assertSame(2, $this->source->ordersNeedingStaff(true, false));
        self::assertSame(2, $this->source->ordersNeedingStaff(false, true));
    }

    public function testRefundsCountsWhatThisMemberMayApproveOrAnswer(): void
    {
        $this->refund('pending_approval', requestedBy: self::OTHER);          // counted
        $this->refund('pending_approval', requestedBy: self::ME);             // OWN_REFUND: someone else approves it
        $this->refund('pending_approval', requestedBy: null);                 // automatic credit return: counted
        $this->refund('submitted', checksEnded: true);                        // nobody has said whether it was paid: counted
        $this->refund('submitted', checksEnded: true, answeredBy: self::ME);  // PS-2: waits for a different person
        $this->refund('submitted', checksEnded: true, answeredBy: self::OTHER); // this member can confirm it: counted
        $this->refund('submitted', checksEnded: false);                       // the daily checks are still running
        $this->refund('failed');
        $this->refund('completed');
        $this->refund('rejected');

        self::assertSame(4, $this->source->refundsToDecide(self::ME));
        // Seen by the other member: their own request and their own answer drop out instead.
        self::assertSame(4, $this->source->refundsToDecide(self::OTHER));
    }

    public function testExistingDomainsCountsProposalsBySomeoneElse(): void
    {
        $this->proposal('proposed', self::OTHER);
        $this->proposal('proposed', self::ME);
        $this->proposal('approved', self::OTHER, decidedBy: self::THIRD);
        $this->proposal('declined', self::OTHER, decidedBy: self::ME);

        self::assertSame(1, $this->source->domainProposalsToDecide(self::ME));
        self::assertSame(1, $this->source->domainProposalsToDecide(self::OTHER));
        self::assertSame(2, $this->source->domainProposalsToDecide(self::THIRD));
    }

    public function testTwoStepResetsCountsRequestsThatCouldStillBeApproved(): void
    {
        $ready = $this->customer('ready', totp: true);
        // A second personal account of the same customer must not count the request twice.
        $this->pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Second')")->execute([$this->id()]);
        $this->pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) SELECT id, ?, 'owner' FROM accounts WHERE name = 'Second'")->execute([$ready]);
        $noApp = $this->customer('no-app', totp: false);

        $this->reset($ready, self::OTHER, '2026-12-31 09:00:00');                       // counted
        $this->reset($ready, self::ME, '2026-12-31 09:00:00');                          // T-81: the requester cannot approve
        $this->reset($ready, self::OTHER, '2026-12-30 10:00:00');                       // exactly 24 hours: lapsed
        $this->reset($ready, self::OTHER, '2026-12-30 09:59:59');                       // lapsed
        $this->reset($ready, self::OTHER, '2026-12-31 08:00:00', approvedBy: self::THIRD);
        $this->reset($ready, self::OTHER, '2026-12-31 08:00:00', cancelled: true);
        $this->reset($noApp, self::OTHER, '2026-12-31 09:00:00');                       // nothing left to reset

        self::assertSame(1, $this->source->mfaResetsToApprove(self::ME, new \DateTimeImmutable('2026-12-30 10:00:00 UTC')));
    }

    public function testReconciliationCountsDifferencesNobodyHasLookedAt(): void
    {
        $this->difference('open');
        $this->difference('open');
        $this->difference('seen');
        $this->difference('solved');

        self::assertSame(2, $this->source->reconciliationOpen());
    }

    public function testSwitchesCountsLiveRequestsToTurnOnBySomeoneElse(): void
    {
        $this->switchChange('turn_on', 'open', self::OTHER, '2027-01-01 09:00:00');   // counted
        $this->switchChange('turn_on', 'open', self::ME, '2027-01-01 09:00:00');      // no self-approval
        $this->switchChange('turn_on', 'open', self::OTHER, self::NOW);               // expires now: expired
        $this->switchChange('turn_on', 'approved', self::OTHER, '2027-01-01 09:00:00', decidedBy: self::THIRD);
        $this->switchChange('turn_on', 'cancelled', self::OTHER, '2027-01-01 09:00:00', decidedBy: self::OTHER);
        $this->switchChange('turn_off', 'done', self::OTHER, null, decidedBy: self::OTHER);

        self::assertSame(1, $this->source->switchRequestsToApprove(self::ME, new \DateTimeImmutable(self::NOW . ' UTC')));
    }

    public function testStaffCountsGrantsThisMemberMayApprove(): void
    {
        foreach ([self::ME => 'active', self::OTHER => 'active', self::THIRD => 'active', self::DISABLED => 'disabled'] as $id => $status) {
            $this->member($id, $status);
        }
        $this->grant(self::THIRD, 'super_admin', 'pending', self::OTHER);      // counted
        $this->grant(self::OTHER, 'super_admin', 'pending', null);             // the operator bootstrap asked: counted
        $this->grant(self::ME, 'super_admin', 'pending', self::OTHER);         // to this member: someone else approves it
        $this->grant(self::THIRD, 'billing', 'pending', self::ME);             // asked for by this member
        $this->grant(self::DISABLED, 'super_admin', 'pending', self::OTHER);   // the approval refuses a disabled member
        $this->grant(self::THIRD, 'support', 'active', self::OTHER);
        $this->grant(self::OTHER, 'finance', 'revoked', self::THIRD);

        self::assertSame(2, $this->source->staffGrantsToApprove(self::ME));
    }

    private function id(): string
    {
        return sprintf('%032x', ++$this->ids);
    }

    private function ticket(string $status): void
    {
        $closed = $status === 'closed';
        $reference = sprintf('T%09d', $this->ids);
        $this->pdo->prepare(
            "INSERT INTO support_tickets (id, reference, account_id, opened_by, department, priority, subject, status, created_at, last_message_at, answer_due_at, closed_at, closed_by)
             VALUES (?, ?, ?, ?, 'technical', 'normal', 'Help', ?, ?, ?, ?, ?, ?)",
        )->execute([$this->id(), $reference, $this->id(), $this->id(), $status, self::NOW, self::NOW, self::NOW, $closed ? self::NOW : null, $closed ? 'staff' : null]);
    }

    /** @param list<string> $jobs the state of each job, one line each */
    private function order(string $status, array $jobs): string
    {
        $order = $this->id();
        $number = sprintf('PXO-2026-%06d', $this->ids);
        $this->pdo->prepare(
            "INSERT INTO orders (id, number, account_id, placed_by, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                                 billing_country, flagged_for_review, terms_version, idempotency_key, request_hash, placed_at, expires_at, status_changed_at)
             VALUES (?, ?, ?, ?, ?, 'NGN', 1000, 75, 1075, 'NG', 'VAT', 750, 'NG', ?, 'v1', ?, ?, ?, ?, ?)",
        )->execute([$order, $number, $this->id(), $this->id(), $status, $status === 'fraud_review' ? 1 : 0, $order, str_repeat('0', 64), self::NOW, self::NOW, self::NOW]);
        foreach ($jobs as $line => $state) {
            $due = in_array($state, ['queued', 'retry_wait'], true) ? self::NOW : null;
            $this->pdo->prepare(
                "INSERT INTO provisioning_jobs (id, order_id, line_no, kind, state, next_attempt_at, created_at, state_changed_at)
                 VALUES (?, ?, ?, 'domain_register', ?, ?, ?, ?)",
            )->execute([$this->id(), $order, $line + 1, $state, $due, self::NOW, self::NOW]);
        }

        return $order;
    }

    /**
     * An outside refund (payments §13) on the order's invoice, or on a top-up when $order is null,
     * against a payment in $attemptState that was paid in $paidCurrency; the refund is in NGN.
     */
    private function outsideRefund(?string $order, string $status, bool $claimed = false, bool $recorded = false, string $attemptState = 'succeeded', string $paidCurrency = 'NGN'): void
    {
        $account = $this->id();
        $invoice = null;
        if ($order !== null) {
            $invoice = $this->id();
            $number = sprintf('PXC-2026-%06d', $this->ids);
            $this->pdo->prepare(
                "INSERT INTO invoices (id, number, account_id, order_id, status, currency, subtotal_minor, tax_minor, total_minor, tax_country, tax_name, tax_rate_bp,
                                       bill_to_name, bill_to_line1, bill_to_city, bill_to_region, bill_to_country, bill_to_phone, issued_at, due_at, expires_at, status_changed_at)
                 SELECT ?, ?, ?, ?, 'paid', 'NGN', 1000, 75, 1075, 'NG', 'VAT', 750, 'Ada Obi', '1 Street', 'Ikeja', 'Lagos', 'NG', '+2348000000000', ?, ?, ?, ?
                 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM invoices WHERE order_id = ?)",
            )->execute([$invoice, $number, $account, $order, self::NOW, self::NOW, self::NOW, self::NOW, $order]);
            $find = $this->pdo->prepare('SELECT id FROM invoices WHERE order_id = ?');
            $find->execute([$order]);
            $invoice = Row::string($find->fetch(PDO::FETCH_ASSOC) ?: [], 'id');
        }
        $attempt = $this->id();
        $reference = sprintf('PXC-0%025d', $this->ids);
        $this->pdo->prepare(
            "INSERT INTO payment_attempts (id, reference, account_id, invoice_id, topup_id, initiated_by, gateway, state, amount_minor, currency, idempotency_key, request_hash,
                                           created_at, state_changed_at, paid_minor, paid_currency)
             VALUES (?, ?, ?, ?, ?, ?, 'paystack', ?, 1075, 'NGN', ?, REPEAT('a', 64), ?, ?, 1075, ?)",
        )->execute([$attempt, $reference, $account, $invoice, $invoice === null ? $this->id() : null, $this->id(), $attemptState, $attempt, self::NOW, self::NOW, $paidCurrency]);
        $this->pdo->prepare(
            "INSERT INTO external_refunds (id, gateway, gateway_refund_id, attempt_id, account_id, invoice_id, amount_minor, currency, status, first_seen_at, last_seen_at, refund_id, recorded_at)
             VALUES (?, 'paystack', ?, ?, ?, ?, 500, 'NGN', ?, ?, ?, ?, ?)",
        )->execute([$this->id(), (string) (1000 + $this->ids), $attempt, $account, $invoice, $status, self::NOW, self::NOW, $claimed ? $this->id() : null, $recorded ? self::NOW : null]);
    }

    private function refund(string $state, ?string $requestedBy = self::THIRD, bool $checksEnded = false, ?string $answeredBy = null): void
    {
        $automatic = $requestedBy === null;
        $submitted = $state === 'submitted';
        $this->pdo->prepare(
            "INSERT INTO refunds (id, account_id, attempt_id, invoice_id, destination, state, amount_minor, currency, reason, needs_approval, requested_by, requested_via,
                                  requested_at, submitted_at, next_check_at, checks_ended_at, settle_answer, settle_by, settle_at, completed_at, state_changed_at)
             VALUES (?, ?, ?, ?, ?, ?, 500, 'NGN', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
        )->execute([
            $this->id(),
            $this->id(),
            $automatic ? null : $this->id(),
            $this->id(),
            $automatic ? 'credit' : 'gateway',
            $state,
            $automatic ? 'provisioning_failed' : 'customer_request',
            $state === 'pending_approval' ? 1 : 0,
            $requestedBy,
            $automatic ? 'compensation' : 'staff',
            self::NOW,
            $submitted ? self::NOW : null,
            $submitted && !$checksEnded ? self::NOW : null,
            $checksEnded ? self::NOW : null,
            $answeredBy === null ? null : 'paid',
            $answeredBy,
            $answeredBy === null ? null : self::NOW,
            $state === 'completed' ? self::NOW : null,
            self::NOW,
        ]);
    }

    private function proposal(string $state, string $proposedBy, ?string $decidedBy = null): void
    {
        $finished = in_array($state, ['done', 'declined', 'failed'], true);
        $this->pdo->prepare(
            "INSERT INTO domain_assignments (id, kind, registrar_domain_id, account_id, proof, state, proposed_by, proposed_at, decided_by, decided_at, finished_at)
             VALUES (?, 'link', ?, ?, 'Invoice from the old host', ?, ?, ?, ?, ?, ?)",
        )->execute([$this->id(), $this->id(), $this->id(), $state, $proposedBy, self::NOW, $decidedBy, $decidedBy === null ? null : self::NOW, $finished ? self::NOW : null]);
    }

    /** @return string the identity id: an active customer who owns a personal account */
    private function customer(string $key, bool $totp): string
    {
        $identity = $this->id();
        $account = $this->id();
        $email = $key . '@example.test';
        $this->pdo->prepare("INSERT INTO accounts (id, type, name) VALUES (?, 'personal', 'Test')")->execute([$account]);
        $this->pdo->prepare(
            "INSERT INTO identities (id, email, email_lookup, full_name, phone_e164, password_hash, status, terms_version, terms_accepted_at, verified_at)
             VALUES (?, ?, ?, 'Customer', '+2348000000000', '\$argon2id\$v=19\$m=65536,t=4,p=1\$x\$y', 'active', 'v1', NOW(6), NOW(6))",
        )->execute([$identity, $email, hash('sha256', $email)]);
        $this->pdo->prepare("INSERT INTO account_members (account_id, identity_id, role) VALUES (?, ?, 'owner')")->execute([$account, $identity]);
        if ($totp) {
            $this->pdo->prepare("INSERT INTO identity_totp (identity_id, secret_envelope, confirmed_at) VALUES (?, 'v1.test', NOW(6))")->execute([$identity]);
        }

        return $identity;
    }

    private function reset(string $identity, string $requestedBy, string $createdAt, ?string $approvedBy = null, bool $cancelled = false): void
    {
        $approved = $approvedBy !== null;
        $this->pdo->prepare(
            "INSERT INTO mfa_resets (id, identity_id, staff_id, checks, reference, created_at, effective_at, cancel_token_hash, approved_by, approved_at, cancelled_at, cancelled_by)
             VALUES (?, ?, ?, 'sign_in_inbox,phone_call', 'TICKET-1', ?, ?, ?, ?, ?, ?, ?)",
        )->execute([
            $this->id(),
            $identity,
            $requestedBy,
            $createdAt,
            $approved ? '2027-01-01 08:00:00' : null,
            $approved ? hash('sha256', $this->id()) : null,
            $approvedBy,
            $approved ? self::NOW : null,
            $cancelled ? self::NOW : null,
            $cancelled ? self::OTHER : null,
        ]);
    }

    private function difference(string $state): void
    {
        $subject = sprintf('payment:%d', $this->ids + 1);
        $this->pdo->prepare(
            "INSERT INTO reconciliation_differences (id, source, area, label, kind, subject, ours, theirs, critical, state, first_seen_at, last_seen_at, state_changed_at)
             VALUES (?, 'paystack', 'payments', 'A payment', 'amount', ?, '1000', '900', 0, ?, ?, ?, ?)",
        )->execute([$this->id(), $subject, $state, self::NOW, self::NOW, self::NOW]);
    }

    private function switchChange(string $action, string $state, string $requestedBy, ?string $expiresAt, ?string $decidedBy = null): void
    {
        $this->pdo->prepare(
            "INSERT INTO operating_switch_changes (id, switch_key, scope, action, reason, requested_by, requested_at, expires_at, state, decided_by, decided_at)
             VALUES (?, 'domain_transfers', '', ?, 'Launch', ?, ?, ?, ?, ?, ?)",
        )->execute([$this->id(), $action, $requestedBy, self::NOW, $expiresAt, $state, $decidedBy, $decidedBy === null ? null : self::NOW]);
    }

    private function member(string $id, string $status): void
    {
        $email = $id . '@paxofi.test';
        $name = 'Staff ' . $id;
        $this->pdo->prepare(
            'INSERT INTO staff_members (id, email, email_lookup, full_name, status, created_at, webauthn_user_handle) VALUES (?, ?, ?, ?, ?, ?, ?)',
        )->execute([$id, $email, hash('sha256', $email), $name, $status, self::NOW, random_bytes(32)]);
    }

    private function grant(string $staffId, string $role, string $status, ?string $grantedBy): void
    {
        $this->pdo->prepare(
            'INSERT INTO staff_role_assignments (id, staff_id, role, status, granted_by, requested_at, activated_at, revoked_at, revoked_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        )->execute([
            $this->id(),
            $staffId,
            $role,
            $status,
            $grantedBy,
            self::NOW,
            $status === 'pending' ? null : self::NOW,
            $status === 'revoked' ? self::NOW : null,
            $status === 'revoked' ? self::THIRD : null,
        ]);
    }
}
