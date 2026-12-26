<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

/** What the store did with a request, checked under the domain's order lock (PV-322, PV-325, PV-336). */
final readonly class ContactChangeRequestResult
{
    public const string ADDED = 'added';
    public const string NOT_FOUND = 'domain_not_found';
    public const string UNAVAILABLE = 'contacts_change_unavailable';
    public const string PENDING = 'contacts_change_pending';
    public const string UNCHANGED = 'contacts_unchanged';
    public const string TOO_MANY = 'too_many_requests';
    public const string SUSPENDED = 'domain_suspended';
    /** ED-12: staff linked the domain to this account less than 7 days ago. */
    public const string RECENTLY_LINKED = 'recently_linked';

    public function __construct(
        public string $result,
        public ?string $changeId = null,
        public int $retryAfter = 0,
        public bool $emailChanged = false,
    ) {
    }
}
