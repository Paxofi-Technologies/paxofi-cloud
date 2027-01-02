<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Staff;

use Paxofi\Core\Contracts\Repository;
use PaxofiCloud\Application\Contracts\AttentionCountSource;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Identity §6.39 on MySQL: one COUNT per menu page, each on an indexed
 * column where the table can grow, and each with the same rules as the
 * action that clears it. Every value is bound; no row leaves the database.
 */
final readonly class MysqlAttentionCountSource implements AttentionCountSource
{
    public function __construct(private Repository $repository)
    {
    }

    public function supportWaiting(): int
    {
        return $this->count("SELECT COUNT(*) AS n FROM support_tickets WHERE status = 'open'");
    }

    public function abuseReportsWaiting(): int
    {
        return $this->count("SELECT COUNT(*) AS n FROM abuse_reports WHERE state = 'open'");
    }

    public function ordersNeedingStaff(bool $holdsAndJobs, bool $outsideRefunds): int
    {
        if (!$holdsAndJobs && !$outsideRefunds) {
            return 0;
        }

        // UNION removes an order counted on more than one side; each side uses its own index, and a
        // bound flag switches a side off, so the SQL text never changes (SEC-011). The outside-refund
        // side repeats what "Record this refund" accepts (ER-11, PT-80): completed at the gateway, not
        // yet claimed by one of our refunds, on a payment that can still be refunded, in its currency.
        // Asking to record it claims it, so it leaves this count and waits on Refunds for a second person;
        // a rejected or cancelled ask frees it and it comes back here.
        return $this->count(
            "SELECT COUNT(*) AS n FROM (
                SELECT o.id FROM orders o WHERE :held = 1 AND o.status = 'fraud_review'
                UNION
                SELECT pj.order_id FROM provisioning_jobs pj WHERE :jobs = 1 AND pj.state = 'needs_staff'
                UNION
                SELECT i.order_id FROM external_refunds x
                JOIN invoices i ON i.id = x.invoice_id
                JOIN payment_attempts a ON a.id = x.attempt_id
                WHERE :outside = 1 AND x.refund_id IS NULL AND x.status = 'completed'
                  AND a.state IN ('succeeded', 'partially_refunded') AND a.paid_currency = x.currency
             ) waiting",
            ['held' => $holdsAndJobs ? '1' : '0', 'jobs' => $holdsAndJobs ? '1' : '0', 'outside' => $outsideRefunds ? '1' : '0'],
        );
    }

    public function refundsToDecide(string $staffId): int
    {
        // As MysqlRefundStore: nobody approves their own request (OWN_REFUND), and the
        // second answer on whether a refund was paid comes from a different person (PS-2).
        return $this->count(
            "SELECT COUNT(*) AS n FROM refunds r
             WHERE r.state IN ('pending_approval', 'submitted')
               AND ((r.state = 'pending_approval' AND (r.requested_by IS NULL OR r.requested_by <> :requester))
                    OR (r.state = 'submitted' AND r.checks_ended_at IS NOT NULL AND r.settled_by IS NULL
                        AND (r.settle_by IS NULL OR r.settle_by <> :answerer)))",
            ['requester' => $staffId, 'answerer' => $staffId],
        );
    }

    public function domainProposalsToDecide(string $staffId): int
    {
        return $this->count(
            "SELECT COUNT(*) AS n FROM domain_assignments WHERE state = 'proposed' AND proposed_by <> :staff",
            ['staff' => $staffId],
        );
    }

    public function mfaResetsToApprove(string $staffId, \DateTimeImmutable $requestedAfter): int
    {
        // The rows MysqlMfaResetStore::awaitingApprovalForUpdate would still let a second person approve.
        return $this->count(
            "SELECT COUNT(DISTINCT r.id) AS n
             FROM mfa_resets r
             JOIN identities i ON i.id = r.identity_id AND i.status = 'active'
             JOIN account_members m ON m.identity_id = i.id AND m.role = 'owner'
             JOIN accounts a ON a.id = m.account_id AND a.type = 'personal'
             JOIN identity_totp t ON t.identity_id = i.id AND t.confirmed_at IS NOT NULL
             WHERE r.created_at > :cutoff AND r.cancelled_at IS NULL AND r.completed_at IS NULL AND r.approved_at IS NULL
               AND r.staff_id <> :staff",
            ['cutoff' => self::time($requestedAfter), 'staff' => $staffId],
        );
    }

    public function reconciliationOpen(): int
    {
        return $this->count("SELECT COUNT(*) AS n FROM reconciliation_differences WHERE state = 'open'");
    }

    public function switchRequestsToApprove(string $staffId, \DateTimeImmutable $now): int
    {
        return $this->count(
            "SELECT COUNT(*) AS n FROM operating_switch_changes
             WHERE action = 'turn_on' AND state = 'open' AND (expires_at IS NULL OR expires_at > :now) AND requested_by <> :staff",
            ['now' => self::time($now), 'staff' => $staffId],
        );
    }

    public function staffGrantsToApprove(string $staffId): int
    {
        // As StaffRoles::approve: not to oneself, not one's own request, not to a disabled member.
        return $this->count(
            "SELECT COUNT(*) AS n FROM staff_role_assignments g
             JOIN staff_members s ON s.id = g.staff_id AND s.status <> 'disabled'
             WHERE g.status = 'pending' AND g.staff_id <> :grantee AND (g.granted_by IS NULL OR g.granted_by <> :granter)",
            ['grantee' => $staffId, 'granter' => $staffId],
        );
    }

    /** @param array<string, string> $params */
    private function count(string $sql, array $params = []): int
    {
        return Row::int($this->repository->fetchAll($sql, $params)[0] ?? [], 'n');
    }

    private static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
