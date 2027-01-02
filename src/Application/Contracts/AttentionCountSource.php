<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/**
 * How much waits for staff, for the counts in the staff console menu
 * (identity §6.39). Each method is one aggregate read and returns a number,
 * never a row. Where the rule is "a different person decides", what the
 * member asked for themselves is left out, as the action would refuse them.
 */
interface AttentionCountSource
{
    /** Open tickets: waiting for our answer. */
    public function supportWaiting(): int;

    /** Abuse reports that nobody has taken. */
    public function abuseReportsWaiting(): int;

    /**
     * Orders, each counted once, with work of the kinds asked for: $holdsAndJobs, orders in fraud review
     * (a staff check, PV-287 for transfers in) or with a provisioning job in needs_staff; $outsideRefunds,
     * orders whose payment has a completed outside refund that nobody has asked to record (payments ER-11).
     */
    public function ordersNeedingStaff(bool $holdsAndJobs, bool $outsideRefunds): int;

    /** Refunds this member may approve, or may answer or confirm whether the gateway paid them (PS-2). */
    public function refundsToDecide(string $staffId): int;

    /** Existing-domain proposals by someone else (ED-11, ED-18). */
    public function domainProposalsToDecide(string $staffId): int;

    /** Two-step reset requests by someone else that could still be approved (T-81). */
    public function mfaResetsToApprove(string $staffId, \DateTimeImmutable $requestedAfter): int;

    /** Differences in the open state (RC-9). */
    public function reconciliationOpen(): int;

    /** Requests by someone else to turn a switch on that have not expired. */
    public function switchRequestsToApprove(string $staffId, \DateTimeImmutable $now): int;

    /** Pending grants this member may approve: neither theirs nor asked for by them (SEC-017, §6.32). */
    public function staffGrantsToApprove(string $staffId): int;
}
