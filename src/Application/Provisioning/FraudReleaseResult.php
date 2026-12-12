<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning;

/**
 * What the job store did with a fraud-review release (PV-61, PV-62):
 * `released`, or a fixed refusal. The account is the order's, for the
 * audit record (PV-64); null when the order does not exist.
 */
final readonly class FraudReleaseResult
{
    public const string RELEASED = 'released';
    public const string NOT_FOUND = 'not_found';
    public const string NOT_HELD = 'not_held';
    public const string NOT_PAID = 'not_paid';
    public const string REFUND_OPEN = 'refund_open';

    public function __construct(public string $result, public ?string $accountId = null, public int $jobs = 0)
    {
    }
}
