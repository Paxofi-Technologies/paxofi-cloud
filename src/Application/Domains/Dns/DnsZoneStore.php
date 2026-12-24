<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

use PaxofiCloud\Domain\Dns\DnsRecord;
use PaxofiCloud\Domain\Dns\RecordType;
use PaxofiCloud\Domain\Provisioning\JobState;

/**
 * Customer zones: the records we hold for each domain, and the change
 * requests that carry them to the DNS servers (DM-1). The records here are
 * the truth; a change request only says which record set to send again.
 */
interface DnsZoneStore
{
    /**
     * The zone's records, oldest first. The caller has already checked that
     * the domain is the account's.
     *
     * @return list<ZoneRecord>
     */
    public function records(string $domainId): array;

    public function status(string $domainId): DnsChangeStatus;

    /**
     * Applies one edit under the domain's order lock: plans it with
     * DnsEditPlan, counts the account's changes in the window (DM-15), then
     * writes the record, gives every record of its set the same TTL and
     * queues one change per record set touched.
     */
    public function apply(DnsEdit $edit, int $maxRecords, int $limit, int $windowSeconds): DnsEditResult;

    /**
     * Applies an email set-up, all of it or nothing (PV-372): under the same
     * lock it plans again with EmailSetupPlan, refuses if that is not the plan
     * the customer saw, counts every record set against the window, then
     * writes the records and queues one change per record set.
     */
    public function applyEmailSetup(EmailSetupEdit $edit, int $maxRecords, int $limit, int $windowSeconds): DnsEditResult;

    /** @return list<ReclaimedDnsChange> */
    public function reclaimExpired(\DateTimeImmutable $now, int $maxAttempts): array;

    /** The oldest due change whose record set has no other change running, now leased. */
    public function claim(\DateTimeImmutable $now, int $leaseSeconds): ?ClaimedDnsChange;

    /**
     * The records of one set as they stand now, read when the change runs.
     *
     * @return list<DnsRecord>
     */
    public function recordSet(string $domainId, string $name, RecordType $type): array;

    /** Records the outcome if the lease is still held; false when another worker has taken it. */
    public function finish(ClaimedDnsChange $change, JobState $state, ?string $code, ?\DateTimeImmutable $nextAttemptAt, \DateTimeImmutable $now): bool;
}
