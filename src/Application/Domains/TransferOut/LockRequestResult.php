<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

/** What the store did with a request, checked under the domain's order lock (PV-274, PV-275). */
final readonly class LockRequestResult
{
    public const string ADDED = 'added';
    public const string NOT_FOUND = 'domain_not_found';
    public const string UNAVAILABLE = 'transfer_out_unavailable';
    public const string PENDING = 'transfer_out_pending';
    public const string UNCHANGED = 'lock_unchanged';
    public const string TOO_MANY = 'too_many_requests';

    public function __construct(public string $result, public ?string $requestId = null, public int $retryAfter = 0)
    {
    }
}
