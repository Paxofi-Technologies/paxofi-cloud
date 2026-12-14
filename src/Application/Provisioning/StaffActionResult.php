<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

/**
 * What the job store did with a staff action (PV-26): `acted`, or a fixed
 * refusal. The order, account, last code and uncertain flag are those the
 * job had when it was locked, for the audit record (PV-31).
 */
final readonly class StaffActionResult
{
    public const string ACTED = 'acted';
    public const string JOB_NOT_FOUND = 'job_not_found';
    public const string JOB_NOT_WAITING = 'job_not_waiting';
    // PV-108 (2): the line is private already, or its registrar has no free privacy to send.
    public const string ALREADY_PRIVATE = 'already_private';
    public const string PRIVACY_NOT_OFFERED = 'privacy_not_offered';

    public function __construct(
        public string $result,
        public ?string $orderId = null,
        public ?string $accountId = null,
        public ?string $lastCode = null,
        public bool $uncertain = false,
    ) {
    }
}
