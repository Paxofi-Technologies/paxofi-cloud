<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Dns;

/**
 * Where a zone's changes stand for the customer: some still waiting for the
 * DNS servers, and whether the newest one did not go through.
 */
final readonly class DnsChangeStatus
{
    public const string FAILED = 'failed';
    public const string NEEDS_STAFF = 'needs_staff';

    /** @param self::FAILED|self::NEEDS_STAFF|null $problem */
    public function __construct(public bool $pending = false, public ?string $problem = null)
    {
    }
}
