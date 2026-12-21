<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\NameServers;

/** What the store did with a request, checked under the domain's order lock (PV-165, PV-167, PV-169). */
final readonly class NameServerRequestResult
{
    public const string ADDED = 'added';
    public const string NOT_FOUND = 'domain_not_found';
    public const string UNAVAILABLE = 'nameservers_change_unavailable';
    public const string PENDING = 'nameservers_change_pending';
    public const string UNCHANGED = 'nameservers_unchanged';
    public const string TOO_MANY = 'too_many_requests';
    /** PV-336: the domain is on abuse hold. */
    public const string SUSPENDED = 'domain_suspended';

    public function __construct(
        public string $result,
        public ?string $changeId = null,
        public ?string $accountId = null,
        public int $retryAfter = 0,
    ) {
    }
}
