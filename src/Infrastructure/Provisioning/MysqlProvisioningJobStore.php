<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Provisioning;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Contracts\ProvisioningJobStore;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\FraudReleaseResult;
use PaxofiCloud\Application\Provisioning\ReclaimedJob;
use PaxofiCloud\Application\Provisioning\StaffActionResult;
use PaxofiCloud\Domain\Orders\OrderStatus;
use PaxofiCloud\Domain\Provisioning\Backoff;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\StaffJobAction;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Infrastructure\Persistence\Row;

/**
 * Provisioning jobs in MySQL (THREAT-MODEL-PROVISIONING.md PV-1 to PV-13).
 * Every state change is a conditional update on the expected state, so a
 * concurrent writer that loses changes nothing. Lock order is invoice, then
 * order, then jobs, the same as refunds (PT-46), so the two never deadlock
 * into a wrong result.
 */
final readonly class MysqlProvisioningJobStore implements ProvisioningJobStore
{
    private const string TIME_FORMAT = 'Y-m-d H:i:s.u';
    /** PV-2: refunds that may still give money back. */
    private const string OPEN_REFUND = "EXISTS (SELECT 1 FROM refunds r WHERE r.invoice_id = i.id AND r.state IN ('pending_approval', 'approved', 'submitted'))";

    public function __construct(
        private Connection $connection,
        private Repository $repository,
        private TransactionManager $transactions,
    ) {
    }

    public function paidOrders(int $limit): array
    {
        $orders = [];
        foreach ($this->repository->fetchAll(
            "SELECT o.id, o.account_id FROM orders o JOIN invoices i ON i.order_id = o.id
             WHERE o.status = 'paid' AND i.status = 'paid' AND NOT " . self::OPEN_REFUND . '
             ORDER BY o.status_changed_at, o.id LIMIT ' . max(1, min(100, $limit)),
        ) as $row) {
            $orders[] = ['order_id' => Row::string($row, 'id'), 'account_id' => Row::string($row, 'account_id')];
        }

        return $orders;
    }

    public function start(string $orderId, \DateTimeImmutable $now): string
    {
        /** @var self::STARTED|self::FRAUD_HOLD|self::WAITING|self::GONE */
        return $this->transactions->transaction(function () use ($orderId, $now): string {
            $invoice = $this->repository->fetchAll(
                'SELECT i.id, i.status, ' . self::OPEN_REFUND . ' AS open_refund FROM invoices i WHERE i.order_id = :id FOR UPDATE',
                ['id' => $orderId],
            )[0] ?? null;
            $order = $this->repository->fetchAll(
                'SELECT status, flagged_for_review FROM orders WHERE id = :id FOR UPDATE',
                ['id' => $orderId],
            )[0] ?? null;
            if ($order === null || Row::string($order, 'status') !== OrderStatus::Paid->value) {
                return self::GONE;
            }
            if ($invoice === null || Row::string($invoice, 'status') !== 'paid' || Row::int($invoice, 'open_refund') === 1) {
                return self::WAITING;
            }
            $at = self::utc($now);
            $flagged = Row::int($order, 'flagged_for_review') === 1;
            $next = $flagged ? OrderStatus::Paid->to(OrderStatus::FraudReview) : OrderStatus::Paid->to(OrderStatus::Fulfilling);
            $moved = $this->connection->execute(
                'UPDATE orders SET status = :status, status_changed_at = :at WHERE id = :id AND status = :paid',
                ['status' => $next->value, 'at' => $at, 'id' => $orderId, 'paid' => OrderStatus::Paid->value],
            ) === 1;
            if (!$moved) {
                return self::GONE;
            }
            if ($flagged) {
                return self::FRAUD_HOLD;
            }
            $this->createJobs($orderId, $at);

            return self::STARTED;
        });
    }

    public function releaseFraudHold(string $orderId, \DateTimeImmutable $now): FraudReleaseResult
    {
        /** @var FraudReleaseResult */
        return $this->transactions->transaction(function () use ($orderId, $now): FraudReleaseResult {
            // PV-61: invoice, then order, the lock order of the starter and of refunds.
            $invoice = $this->repository->fetchAll(
                'SELECT i.id, i.status, ' . self::OPEN_REFUND . ' AS open_refund FROM invoices i WHERE i.order_id = :id FOR UPDATE',
                ['id' => $orderId],
            )[0] ?? null;
            $order = $this->repository->fetchAll(
                'SELECT status, account_id FROM orders WHERE id = :id FOR UPDATE',
                ['id' => $orderId],
            )[0] ?? null;
            if ($order === null) {
                return new FraudReleaseResult(FraudReleaseResult::NOT_FOUND);
            }
            $accountId = Row::string($order, 'account_id');
            if (Row::string($order, 'status') !== OrderStatus::FraudReview->value) {
                return new FraudReleaseResult(FraudReleaseResult::NOT_HELD, $accountId);
            }
            if ($invoice === null || Row::string($invoice, 'status') !== 'paid') {
                return new FraudReleaseResult(FraudReleaseResult::NOT_PAID, $accountId);
            }
            if (Row::int($invoice, 'open_refund') === 1) {
                return new FraudReleaseResult(FraudReleaseResult::REFUND_OPEN, $accountId);
            }
            // PV-62: checked as fraud_review -> paid -> fulfilling, written as one move, so the starter never sees it in 'paid' and holds it again.
            $next = OrderStatus::FraudReview->to(OrderStatus::Paid)->to(OrderStatus::Fulfilling);
            $at = self::utc($now);
            $moved = $this->connection->execute(
                'UPDATE orders SET status = :status, status_changed_at = :at WHERE id = :id AND status = :held',
                ['status' => $next->value, 'at' => $at, 'id' => $orderId, 'held' => OrderStatus::FraudReview->value],
            ) === 1;
            if (!$moved) {
                return new FraudReleaseResult(FraudReleaseResult::NOT_HELD, $accountId);
            }

            return new FraudReleaseResult(FraudReleaseResult::RELEASED, $accountId, $this->createJobs($orderId, $at));
        });
    }

    /** PV-1, PV-4: one queued job per order line, each with its 'created' event; returns how many. */
    private function createJobs(string $orderId, string $at): int
    {
        $created = 0;
        foreach ($this->repository->fetchAll(
            'SELECT line_no, kind FROM order_lines WHERE order_id = :id ORDER BY line_no',
            ['id' => $orderId],
        ) as $line) {
            // A kind with no job type is a bug in the catalogue; it throws and nothing is started.
            $kind = JobKind::from(Row::string($line, 'kind'));
            $jobId = bin2hex(random_bytes(16));
            $this->connection->execute(
                'INSERT INTO provisioning_jobs (id, order_id, line_no, kind, state, attempts, uncertain, next_attempt_at, created_at, state_changed_at)
                 VALUES (:id, :order_id, :line_no, :kind, :state, 0, 0, :next, :created, :changed)',
                [
                    'id' => $jobId,
                    'order_id' => $orderId,
                    'line_no' => Row::int($line, 'line_no'),
                    'kind' => $kind->value,
                    'state' => JobState::Queued->value,
                    'next' => $at,
                    'created' => $at,
                    'changed' => $at,
                ],
            );
            $this->event($jobId, 'created', 0, null, $at);
            $created++;
        }

        return $created;
    }

    public function reclaimExpired(\DateTimeImmutable $now): array
    {
        /** @var list<ReclaimedJob> */
        return $this->transactions->transaction(function () use ($now): array {
            $at = self::utc($now);
            $rows = $this->repository->fetchAll(
                "SELECT id, order_id, kind, attempts FROM provisioning_jobs WHERE state = 'running' AND lease_expires_at < :now
                 ORDER BY lease_expires_at, id LIMIT 50 FOR UPDATE SKIP LOCKED",
                ['now' => $at],
            );
            $reclaimed = [];
            foreach ($rows as $row) {
                $attempts = Row::int($row, 'attempts');
                // PV-7: the last attempt may have reached the provider; with no attempt left a person decides.
                $state = $attempts >= Backoff::MAX_ATTEMPTS ? JobState::NeedsStaff : JobState::RetryWait;
                JobState::Running->to($state);
                $this->connection->execute(
                    "UPDATE provisioning_jobs SET state = :state, uncertain = 1, last_code = 'worker_lost', next_attempt_at = :next,
                        lease_token = NULL, lease_expires_at = NULL, state_changed_at = :at
                     WHERE id = :id AND state = 'running'",
                    ['state' => $state->value, 'next' => $state === JobState::RetryWait ? $at : null, 'at' => $at, 'id' => Row::string($row, 'id')],
                );
                $this->event(Row::string($row, 'id'), 'lease_expired', $attempts, 'worker_lost', $at);
                $reclaimed[] = new ReclaimedJob(Row::string($row, 'order_id'), JobKind::from(Row::string($row, 'kind')), $state === JobState::NeedsStaff);
            }

            return $reclaimed;
        });
    }

    public function claim(array $kinds, \DateTimeImmutable $now, int $leaseSeconds): ?ClaimedJob
    {
        $params = ['now' => self::utc($now)];
        $names = [];
        foreach ($kinds as $i => $kind) {
            $params['k' . $i] = $kind->value;
            $names[] = ':k' . $i;
        }

        /** @var ?ClaimedJob */
        return $this->transactions->transaction(function () use ($params, $names, $now, $leaseSeconds): ?ClaimedJob {
            $row = $this->repository->fetchAll(
                "SELECT id, order_id, line_no, kind, state, attempts, uncertain, loss_approved FROM provisioning_jobs
                 WHERE state IN ('queued', 'retry_wait') AND next_attempt_at <= :now AND kind IN (" . implode(', ', $names) . ')
                 ORDER BY next_attempt_at, id LIMIT 1 FOR UPDATE SKIP LOCKED',
                $params,
            )[0] ?? null;
            if ($row === null) {
                return null;
            }
            JobState::from(Row::string($row, 'state'))->to(JobState::Running);
            $token = bin2hex(random_bytes(16));
            $attempt = Row::int($row, 'attempts') + 1;
            $at = self::utc($now);
            $this->connection->execute(
                "UPDATE provisioning_jobs SET state = 'running', attempts = :attempts, lease_token = :token, lease_expires_at = :until,
                    next_attempt_at = NULL, state_changed_at = :at
                 WHERE id = :id AND state IN ('queued', 'retry_wait')",
                [
                    'attempts' => $attempt,
                    'token' => $token,
                    'until' => self::utc($now->modify('+' . max(1, $leaseSeconds) . ' seconds')),
                    'at' => $at,
                    'id' => Row::string($row, 'id'),
                ],
            );
            $this->event(Row::string($row, 'id'), 'claimed', $attempt, null, $at);

            return new ClaimedJob(
                Row::string($row, 'id'),
                Row::string($row, 'order_id'),
                Row::int($row, 'line_no'),
                JobKind::from(Row::string($row, 'kind')),
                $attempt,
                Row::int($row, 'uncertain') === 1,
                $token,
                Row::int($row, 'loss_approved') === 1,
            );
        });
    }

    public function finish(ClaimedJob $job, JobState $state, ?string $code, ?string $providerRef, bool $uncertain, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now, bool $attemptUsed = true): bool
    {
        JobState::Running->to($state);
        if (!$attemptUsed && $state !== JobState::RetryWait) {
            throw new \InvalidArgumentException('Only a retry can give its attempt back (PV-52).');
        }

        /** @var bool */
        return $this->transactions->transaction(function () use ($job, $state, $code, $providerRef, $uncertain, $nextAttemptAt, $now, $attemptUsed): bool {
            $at = self::utc($now);
            // PV-11: the order row is locked first, so two jobs of one order finishing together roll up once.
            $this->repository->fetchAll('SELECT status FROM orders WHERE id = :id FOR UPDATE', ['id' => $job->orderId]);
            $written = $this->connection->execute(
                "UPDATE provisioning_jobs SET state = :state, uncertain = :uncertain, last_code = :code, provider_ref = COALESCE(:ref, provider_ref),
                    next_attempt_at = :next, lease_token = NULL, lease_expires_at = NULL, state_changed_at = :at,
                    attempts = GREATEST(attempts - :given_back, 0)
                 WHERE id = :id AND state = 'running' AND lease_token = :token",
                [
                    'state' => $state->value,
                    'uncertain' => $uncertain ? 1 : 0,
                    'code' => $code,
                    'ref' => $providerRef,
                    'next' => $state === JobState::RetryWait && $nextAttemptAt !== null ? self::utc($nextAttemptAt) : null,
                    'at' => $at,
                    'id' => $job->id,
                    'token' => $job->leaseToken,
                    'given_back' => $attemptUsed ? 0 : 1,
                ],
            ) === 1;
            if (!$written) {
                return false;
            }
            $this->event($job->id, $state === JobState::RetryWait ? 'retry' : $state->value, $job->attempt, $code, $at);
            $this->rollUp($job->orderId, $at);

            return true;
        });
    }

    public function staffAction(string $jobId, StaffJobAction $action, bool $confirmed, \DateTimeImmutable $now): StaffActionResult
    {
        /** @var StaffActionResult */
        return $this->transactions->transaction(function () use ($jobId, $action, $confirmed, $now): StaffActionResult {
            $found = $this->repository->fetchAll(
                'SELECT j.order_id, o.account_id FROM provisioning_jobs j JOIN orders o ON o.id = j.order_id WHERE j.id = :id',
                ['id' => $jobId],
            )[0] ?? null;
            if ($found === null) {
                return new StaffActionResult(StaffActionResult::JOB_NOT_FOUND);
            }
            $orderId = Row::string($found, 'order_id');
            $accountId = Row::string($found, 'account_id');
            // PV-26: the PV-11 lock order, order then job, so an action and the worker's roll-up never cross.
            $this->repository->fetchAll('SELECT status FROM orders WHERE id = :id FOR UPDATE', ['id' => $orderId]);
            $job = $this->repository->fetchAll(
                'SELECT state, uncertain, last_code FROM provisioning_jobs WHERE id = :id FOR UPDATE',
                ['id' => $jobId],
            )[0] ?? null;
            if ($job === null) {
                return new StaffActionResult(StaffActionResult::JOB_NOT_FOUND);
            }
            $lastCode = isset($job['last_code']) && is_string($job['last_code']) && $job['last_code'] !== '' ? $job['last_code'] : null;
            $uncertain = Row::int($job, 'uncertain') === 1;
            if (Row::string($job, 'state') !== JobState::NeedsStaff->value) {
                return new StaffActionResult(StaffActionResult::JOB_NOT_WAITING, $orderId, $accountId, $lastCode, $uncertain);
            }
            $refusal = $action->refusal($lastCode, $uncertain, $confirmed);
            if ($refusal !== null) {
                return new StaffActionResult($refusal, $orderId, $accountId, $lastCode, $uncertain);
            }
            $state = JobState::NeedsStaff->to($action->nextState());
            $at = self::utc($now);
            if ($state === JobState::Failed) {
                $this->connection->execute(
                    "UPDATE provisioning_jobs SET state = 'failed', last_code = :code, next_attempt_at = NULL, state_changed_at = :at
                     WHERE id = :id AND state = 'needs_staff'",
                    ['code' => StaffJobAction::GAVE_UP_CODE, 'at' => $at, 'id' => $jobId],
                );
            } else {
                // PV-27: a fresh budget of attempts. PV-28 approves the price; PV-29 clears uncertain; a retry keeps it.
                $this->connection->execute(
                    "UPDATE provisioning_jobs SET state = 'queued', attempts = 0, next_attempt_at = :at, state_changed_at = :at2,
                        uncertain = :uncertain, loss_approved = GREATEST(loss_approved, :approved)
                     WHERE id = :id AND state = 'needs_staff'",
                    [
                        'at' => $at,
                        'at2' => $at,
                        'uncertain' => $action === StaffJobAction::RegisterAgain ? 0 : ($uncertain ? 1 : 0),
                        'approved' => $action === StaffJobAction::ApprovePrice ? 1 : 0,
                        'id' => $jobId,
                    ],
                );
            }
            $this->event($jobId, 'staff_action', 0, $action->value, $at);
            if ($state === JobState::Failed) {
                $this->rollUp($orderId, $at);
            }

            return new StaffActionResult(StaffActionResult::ACTED, $orderId, $accountId, $lastCode, $uncertain);
        });
    }

    public function forOrder(string $orderId): array
    {
        return (new MysqlProvisioningTimeline($this->repository))->forOrder($orderId);
    }

    /** PV-11: finishes a fulfilling order once none of its jobs is open. */
    private function rollUp(string $orderId, string $at): void
    {
        $succeeded = 0;
        $total = 0;
        foreach ($this->repository->fetchAll('SELECT state FROM provisioning_jobs WHERE order_id = :id FOR UPDATE', ['id' => $orderId]) as $row) {
            $state = JobState::from(Row::string($row, 'state'));
            if ($state->isOpen()) {
                return;
            }
            $total++;
            $succeeded += $state === JobState::Succeeded ? 1 : 0;
        }
        if ($total === 0) {
            return;
        }
        $final = match (true) {
            $succeeded === $total => OrderStatus::Fulfilled,
            $succeeded === 0 => OrderStatus::Failed,
            default => OrderStatus::PartiallyFulfilled,
        };
        $this->connection->execute(
            'UPDATE orders SET status = :status, status_changed_at = :at WHERE id = :id AND status = :fulfilling',
            ['status' => OrderStatus::Fulfilling->to($final)->value, 'at' => $at, 'id' => $orderId, 'fulfilling' => OrderStatus::Fulfilling->value],
        );
    }

    public function makeLinePrivate(string $jobId, string $staffId, string $reason, \DateTimeImmutable $now): StaffActionResult
    {
        /** @var StaffActionResult */
        return $this->transactions->transaction(function () use ($jobId, $staffId, $reason, $now): StaffActionResult {
            $found = $this->repository->fetchAll(
                'SELECT j.order_id, j.line_no, o.account_id FROM provisioning_jobs j JOIN orders o ON o.id = j.order_id WHERE j.id = :id',
                ['id' => $jobId],
            )[0] ?? null;
            if ($found === null) {
                return new StaffActionResult(StaffActionResult::JOB_NOT_FOUND);
            }
            $orderId = Row::string($found, 'order_id');
            $lineNo = Row::int($found, 'line_no');
            $accountId = Row::string($found, 'account_id');
            // PV-26 lock order: the order, then the job, so the worker cannot claim the job meanwhile.
            $this->repository->fetchAll('SELECT status FROM orders WHERE id = :id FOR UPDATE', ['id' => $orderId]);
            $job = $this->repository->fetchAll(
                'SELECT state, uncertain, last_code FROM provisioning_jobs WHERE id = :id FOR UPDATE',
                ['id' => $jobId],
            )[0] ?? null;
            if ($job === null) {
                return new StaffActionResult(StaffActionResult::JOB_NOT_FOUND);
            }
            $lastCode = isset($job['last_code']) && is_string($job['last_code']) && $job['last_code'] !== '' ? $job['last_code'] : null;
            $uncertain = Row::int($job, 'uncertain') === 1;
            $result = static fn (string $r): StaffActionResult => new StaffActionResult($r, $orderId, $accountId, $lastCode, $uncertain);
            if (Row::string($job, 'state') !== JobState::NeedsStaff->value) {
                return $result(StaffActionResult::JOB_NOT_WAITING);
            }
            // An attempt that may have reached the registrar may have registered the name public already.
            if ($uncertain) {
                return $result(StaffJobAction::NOT_ALLOWED);
            }
            // PV-318: privacy is checked at the registrar the line moved to, if it moved.
            $line = $this->repository->fetchAll(
                'SELECT ' . MysqlRegistrationStore::CURRENT_REGISTRAR . ' AS registrar, l.whois_privacy, p.order_id AS changed
                 FROM order_lines l LEFT JOIN order_line_privacy_changes p ON p.order_id = l.order_id AND p.line_no = l.line_no
                 WHERE l.order_id = :order AND l.line_no = :line',
                ['order' => $orderId, 'line' => $lineNo],
            )[0] ?? null;
            if ($line === null) {
                return $result(StaffActionResult::JOB_NOT_FOUND);
            }
            $stored = isset($line['whois_privacy']) && is_string($line['whois_privacy']) ? $line['whois_privacy'] : null;
            if (isset($line['changed']) || WhoisPrivacy::ofStored($stored) === WhoisPrivacy::Private) {
                return $result(StaffActionResult::ALREADY_PRIVATE);
            }
            // PV-104, PV-T70: only a free privacy option is ever sent.
            if (!WhoisPrivacy::offered(Row::string($line, 'registrar'), true)) {
                return $result(StaffActionResult::PRIVACY_NOT_OFFERED);
            }
            $at = self::utc($now);
            $this->connection->execute(
                'INSERT INTO order_line_privacy_changes (order_id, line_no, staff_id, reason, created_at) VALUES (:order, :line, :staff, :reason, :at)',
                ['order' => $orderId, 'line' => $lineNo, 'staff' => $staffId, 'reason' => $reason, 'at' => $at],
            );
            $this->event($jobId, 'staff_action', 0, 'make_private', $at);

            return $result(StaffActionResult::ACTED);
        });
    }

    private function event(string $jobId, string $event, int $attempt, ?string $code, string $at): void
    {
        $this->connection->execute(
            'INSERT INTO provisioning_job_events (job_id, at, event, attempt, code) VALUES (:job, :at, :event, :attempt, :code)',
            ['job' => $jobId, 'at' => $at, 'event' => $event, 'attempt' => $attempt, 'code' => $code],
        );
    }

    private static function utc(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format(self::TIME_FORMAT);
    }
}
