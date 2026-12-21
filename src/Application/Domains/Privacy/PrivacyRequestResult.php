<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

/** What the store did with a request, checked under the domain's row lock (PV-113, PV-117). */
final readonly class PrivacyRequestResult
{
    public const string ADDED = 'added';
    public const string NOT_FOUND = 'domain_not_found';
    public const string UNAVAILABLE = 'privacy_change_unavailable';
    public const string PENDING = 'privacy_change_pending';
    public const string UNCHANGED = 'privacy_unchanged';
    public const string TOO_MANY = 'too_many_requests';
    /** PV-336: the domain is on abuse hold. */
    public const string SUSPENDED = 'domain_suspended';

    public function __construct(
        public string $result,
        public ?string $changeId = null,
        public ?string $accountId = null,
        public ?string $orderId = null,
        public int $retryAfter = 0,
    ) {
    }
}
