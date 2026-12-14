<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\FraudReleaseResult;
use PaxofiCloud\Application\Provisioning\ReclaimedJob;
use PaxofiCloud\Application\Provisioning\StaffActionResult;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Domain\Provisioning\StaffJobAction;

/** Provisioning jobs (THREAT-MODEL-PROVISIONING.md PV-1 to PV-13). */
interface ProvisioningJobStore
{
    public const string STARTED = 'started';
    public const string FRAUD_HOLD = 'fraud_hold';
    public const string WAITING = 'waiting';
    public const string GONE = 'gone';

    /** @return list<array{order_id: string, account_id: string}> orders in 'paid', oldest change first */
    public function paidOrders(int $limit): array;

    /**
     * PV-1 to PV-3, in one transaction with the invoice row locked: a paid
     * order moves to 'fulfilling' with one job per line, or to 'fraud_review'
     * when flagged. 'waiting' while the invoice is not paid or a refund is
     * open; 'gone' when the order is no longer 'paid'.
     *
     * @return self::STARTED|self::FRAUD_HOLD|self::WAITING|self::GONE
     */
    public function start(string $orderId, \DateTimeImmutable $now): string;

    /**
     * PV-61, PV-62, in one transaction with the invoice and then the order
     * locked: an order still in 'fraud_review' whose invoice is paid and has
     * no open refund moves to 'fulfilling' with one queued job per line.
     */
    public function releaseFraudHold(string $orderId, \DateTimeImmutable $now): FraudReleaseResult;

    /**
     * PV-7: running jobs whose lease ran out become retry_wait, due now and
     * uncertain, or needs_staff when no attempt is left. Rolls up nothing:
     * neither state finishes an order.
     *
     * @return list<ReclaimedJob> the jobs reclaimed
     */
    public function reclaimExpired(\DateTimeImmutable $now): array;

    /**
     * PV-6: claims the most overdue queued or retry_wait job of these kinds,
     * sets it running under a fresh lease and commits before returning.
     *
     * @param non-empty-list<JobKind> $kinds
     */
    public function claim(array $kinds, \DateTimeImmutable $now, int $leaseSeconds): ?ClaimedJob;

    /**
     * Records an attempt's result only while the lease token still matches
     * (PV-6), appends the event (PV-12) and finishes the order once none of
     * its jobs is open (PV-11), all in one transaction.
     *
     * $attemptUsed false gives the claimed attempt back (PV-52: deferred without calling the provider).
     *
     * @return bool false when the lease was lost and nothing was written
     */
    public function finish(ClaimedJob $job, JobState $state, ?string $code, ?string $providerRef, bool $uncertain, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now, bool $attemptUsed = true): bool;

    /**
     * PV-26 to PV-31, in one transaction with the order and then the job
     * locked: applies a staff action to a job that is still `needs_staff`,
     * appends a `staff_action` event and, when the job is given up, rolls
     * the order up (PV-11). Nothing changes on a refusal.
     */
    public function staffAction(string $jobId, StaffJobAction $action, bool $confirmed, \DateTimeImmutable $now): StaffActionResult;

    /**
     * PV-108 (2), in one transaction with the order and then the job locked:
     * switches the job's line to private while the job waits for staff and
     * no attempt may have reached the registrar. Inserts the line's one
     * privacy change and a `staff_action` event with code `make_private`.
     * Refused when the line is private already or its registrar has no free
     * privacy (PV-104); nothing changes on a refusal.
     */
    public function makeLinePrivate(string $jobId, string $staffId, string $reason, \DateTimeImmutable $now): StaffActionResult;

    /**
     * The staff view of an order's jobs, by line (PV-13), with the actions
     * each job that needs staff allows (PV-32).
     *
     * @return list<array{
     *     id: string, line_no: int, domain: string, kind: string, state: string, attempts: int, uncertain: bool,
     *     loss_approved: bool, actions: list<string>, next_attempt_at: ?string, last_code: ?string, provider_ref: ?string, created_at: string, state_changed_at: string,
     *     events: list<array{at: string, event: string, attempt: int, code: ?string}>
     * }>
     */
    public function forOrder(string $orderId): array;
}
