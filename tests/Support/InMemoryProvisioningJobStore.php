<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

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

/** The provisioning job store's rules (PV-1 to PV-12, PV-26) without a database; MysqlProvisioningJobStore is tested against MySQL. */
final class InMemoryProvisioningJobStore implements ProvisioningJobStore
{
    /** @var array<string, array{status: OrderStatus, account: string, flagged: bool, invoice_paid: bool, open_refund: bool, lines: array<int, string>}> */
    public array $orders = [];

    /** @var array<string, array{order_id: string, line_no: int, kind: JobKind, state: JobState, attempts: int, uncertain: bool, approved?: bool, next: ?\DateTimeImmutable, token: ?string, until: ?\DateTimeImmutable, code: ?string, ref: ?string}> */
    public array $jobs = [];

    /** @var list<array{job: string, event: string, attempt: int, code: ?string}> */
    public array $events = [];

    /** @var array<string, array{registrar: string, privacy: WhoisPrivacy}> "order:line" => the line's registrar and privacy (PV-108) */
    public array $lines = [];

    /** @var array<string, array{staff: string, reason: string, at: \DateTimeImmutable}> "order:line" => the staff switch to private */
    public array $privacyChanges = [];

    /** @param array<int, string> $lines line number => kind */
    public function paid(string $orderId, array $lines = [1 => 'domain_register'], bool $flagged = false, bool $invoicePaid = true, bool $openRefund = false): void
    {
        $this->orders[$orderId] = ['status' => OrderStatus::Paid, 'account' => 'acc-' . $orderId, 'flagged' => $flagged, 'invoice_paid' => $invoicePaid, 'open_refund' => $openRefund, 'lines' => $lines];
    }

    public function paidOrders(int $limit): array
    {
        $out = [];
        foreach ($this->orders as $id => $order) {
            if ($order['status'] === OrderStatus::Paid && $order['invoice_paid'] && !$order['open_refund']) {
                $out[] = ['order_id' => $id, 'account_id' => $order['account']];
            }
        }

        return array_slice($out, 0, $limit);
    }

    public function start(string $orderId, \DateTimeImmutable $now): string
    {
        $order = $this->orders[$orderId] ?? null;
        if ($order === null || $order['status'] !== OrderStatus::Paid) {
            return self::GONE;
        }
        if (!$order['invoice_paid'] || $order['open_refund']) {
            return self::WAITING;
        }
        if ($order['flagged']) {
            $this->orders[$orderId]['status'] = OrderStatus::Paid->to(OrderStatus::FraudReview);

            return self::FRAUD_HOLD;
        }
        $this->orders[$orderId]['status'] = OrderStatus::Paid->to(OrderStatus::Fulfilling);
        foreach ($order['lines'] as $line => $kind) {
            $id = $orderId . '-' . $line;
            $this->jobs[$id] = ['order_id' => $orderId, 'line_no' => $line, 'kind' => JobKind::from($kind), 'state' => JobState::Queued, 'attempts' => 0, 'uncertain' => false, 'next' => $now, 'token' => null, 'until' => null, 'code' => null, 'ref' => null];
            $this->events[] = ['job' => $id, 'event' => 'created', 'attempt' => 0, 'code' => null];
        }

        return self::STARTED;
    }

    public function releaseFraudHold(string $orderId, \DateTimeImmutable $now): FraudReleaseResult
    {
        $order = $this->orders[$orderId] ?? null;
        if ($order === null) {
            return new FraudReleaseResult(FraudReleaseResult::NOT_FOUND);
        }
        if ($order['status'] !== OrderStatus::FraudReview) {
            return new FraudReleaseResult(FraudReleaseResult::NOT_HELD, $order['account']);
        }
        if (!$order['invoice_paid']) {
            return new FraudReleaseResult(FraudReleaseResult::NOT_PAID, $order['account']);
        }
        if ($order['open_refund']) {
            return new FraudReleaseResult(FraudReleaseResult::REFUND_OPEN, $order['account']);
        }
        $this->orders[$orderId]['status'] = OrderStatus::FraudReview->to(OrderStatus::Paid)->to(OrderStatus::Fulfilling);
        foreach ($order['lines'] as $line => $kind) {
            $id = $orderId . '-' . $line;
            $this->jobs[$id] = ['order_id' => $orderId, 'line_no' => $line, 'kind' => JobKind::from($kind), 'state' => JobState::Queued, 'attempts' => 0, 'uncertain' => false, 'next' => $now, 'token' => null, 'until' => null, 'code' => null, 'ref' => null];
            $this->events[] = ['job' => $id, 'event' => 'created', 'attempt' => 0, 'code' => null];
        }

        return new FraudReleaseResult(FraudReleaseResult::RELEASED, $order['account'], count($order['lines']));
    }

    public function reclaimExpired(\DateTimeImmutable $now): array
    {
        $reclaimed = [];
        foreach ($this->jobs as $id => $job) {
            if ($job['state'] !== JobState::Running || $job['until'] === null || $job['until'] >= $now) {
                continue;
            }
            $state = $job['attempts'] >= Backoff::MAX_ATTEMPTS ? JobState::NeedsStaff : JobState::RetryWait;
            $this->jobs[$id] = ['state' => JobState::Running->to($state), 'uncertain' => true, 'code' => 'worker_lost', 'next' => $state === JobState::RetryWait ? $now : null, 'token' => null, 'until' => null] + $job;
            $this->events[] = ['job' => $id, 'event' => 'lease_expired', 'attempt' => $job['attempts'], 'code' => 'worker_lost'];
            $reclaimed[] = new ReclaimedJob($job['order_id'], $job['kind'], $state === JobState::NeedsStaff);
        }

        return $reclaimed;
    }

    public function claim(array $kinds, \DateTimeImmutable $now, int $leaseSeconds): ?ClaimedJob
    {
        // JobKind has one case today, so every job matches $kinds; the worker never calls claim() without a handler.
        $due = array_filter($this->jobs, static fn (array $j): bool => in_array($j['state'], [JobState::Queued, JobState::RetryWait], true)
            && $j['next'] !== null && $j['next'] <= $now);
        uasort($due, static fn (array $a, array $b): int => $a['next'] <=> $b['next']);
        $id = array_key_first($due);
        if ($id === null) {
            return null;
        }
        $job = $this->jobs[$id];
        $token = bin2hex(random_bytes(16));
        $attempt = $job['attempts'] + 1;
        $this->jobs[$id] = ['state' => $job['state']->to(JobState::Running), 'attempts' => $attempt, 'token' => $token, 'until' => $now->modify('+' . $leaseSeconds . ' seconds'), 'next' => null] + $job;
        $this->events[] = ['job' => $id, 'event' => 'claimed', 'attempt' => $attempt, 'code' => null];

        return new ClaimedJob((string) $id, $job['order_id'], $job['line_no'], $job['kind'], $attempt, $job['uncertain'], $token, $job['approved'] ?? false);
    }

    public function finish(ClaimedJob $job, JobState $state, ?string $code, ?string $providerRef, bool $uncertain, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now, bool $attemptUsed = true): bool
    {
        if (!$attemptUsed && $state !== JobState::RetryWait) {
            throw new \InvalidArgumentException('Only a retry can give its attempt back (PV-52).');
        }
        $row = $this->jobs[$job->id] ?? null;
        if ($row === null || $row['state'] !== JobState::Running || $row['token'] !== $job->leaseToken) {
            return false;
        }
        $this->jobs[$job->id] = ['state' => JobState::Running->to($state), 'uncertain' => $uncertain, 'code' => $code, 'ref' => $providerRef ?? $row['ref'], 'next' => $state === JobState::RetryWait ? $nextAttemptAt : null, 'token' => null, 'until' => null, 'attempts' => $attemptUsed ? $row['attempts'] : max(0, $row['attempts'] - 1)] + $row;
        $this->events[] = ['job' => $job->id, 'event' => $state === JobState::RetryWait ? 'retry' : $state->value, 'attempt' => $job->attempt, 'code' => $code];
        $this->rollUp($job->orderId);

        return true;
    }

    public function staffAction(string $jobId, StaffJobAction $action, bool $confirmed, \DateTimeImmutable $now): StaffActionResult
    {
        $row = $this->jobs[$jobId] ?? null;
        if ($row === null) {
            return new StaffActionResult(StaffActionResult::JOB_NOT_FOUND);
        }
        $account = $this->orders[$row['order_id']]['account'] ?? 'acc-unknown';
        $result = static fn (string $r): StaffActionResult => new StaffActionResult($r, $row['order_id'], $account, $row['code'], $row['uncertain']);
        if ($row['state'] !== JobState::NeedsStaff) {
            return $result(StaffActionResult::JOB_NOT_WAITING);
        }
        $refusal = $action->refusal($row['code'], $row['uncertain'], $confirmed);
        if ($refusal !== null) {
            return $result($refusal);
        }
        $state = JobState::NeedsStaff->to($action->nextState());
        $this->jobs[$jobId] = $state === JobState::Failed
            ? ['state' => $state, 'code' => StaffJobAction::GAVE_UP_CODE, 'next' => null] + $row
            : ['state' => $state, 'attempts' => 0, 'next' => $now, 'uncertain' => $action === StaffJobAction::RegisterAgain ? false : $row['uncertain'],
                'approved' => ($row['approved'] ?? false) || $action === StaffJobAction::ApprovePrice] + $row;
        $this->events[] = ['job' => $jobId, 'event' => 'staff_action', 'attempt' => 0, 'code' => $action->value];
        if ($state === JobState::Failed) {
            $this->rollUp($row['order_id']);
        }

        return $result(StaffActionResult::ACTED);
    }

    public function makeLinePrivate(string $jobId, string $staffId, string $reason, \DateTimeImmutable $now): StaffActionResult
    {
        $row = $this->jobs[$jobId] ?? null;
        if ($row === null) {
            return new StaffActionResult(StaffActionResult::JOB_NOT_FOUND);
        }
        $account = $this->orders[$row['order_id']]['account'] ?? 'acc-unknown';
        $result = static fn (string $r): StaffActionResult => new StaffActionResult($r, $row['order_id'], $account, $row['code'], $row['uncertain']);
        if ($row['state'] !== JobState::NeedsStaff) {
            return $result(StaffActionResult::JOB_NOT_WAITING);
        }
        if ($row['uncertain']) {
            return $result(StaffJobAction::NOT_ALLOWED);
        }
        $key = $row['order_id'] . ':' . $row['line_no'];
        $line = $this->lines[$key] ?? ['registrar' => 'domainnameapi', 'privacy' => WhoisPrivacy::Public];
        if (isset($this->privacyChanges[$key]) || $line['privacy'] === WhoisPrivacy::Private) {
            return $result(StaffActionResult::ALREADY_PRIVATE);
        }
        if (!WhoisPrivacy::offered($line['registrar'], true)) {
            return $result(StaffActionResult::PRIVACY_NOT_OFFERED);
        }
        $this->privacyChanges[$key] = ['staff' => $staffId, 'reason' => $reason, 'at' => $now];
        $this->events[] = ['job' => $jobId, 'event' => 'staff_action', 'attempt' => 0, 'code' => 'make_private'];

        return $result(StaffActionResult::ACTED);
    }

    private function rollUp(string $orderId): void
    {
        $mine = array_filter($this->jobs, static fn (array $j): bool => $j['order_id'] === $orderId);
        foreach ($mine as $j) {
            if ($j['state']->isOpen()) {
                return;
            }
        }
        $succeeded = count(array_filter($mine, static fn (array $j): bool => $j['state'] === JobState::Succeeded));
        $final = $succeeded === count($mine) ? OrderStatus::Fulfilled : ($succeeded === 0 ? OrderStatus::Failed : OrderStatus::PartiallyFulfilled);
        $this->orders[$orderId]['status'] = $this->orders[$orderId]['status']->to($final);
    }

    public function forOrder(string $orderId): array
    {
        return [];
    }
}
