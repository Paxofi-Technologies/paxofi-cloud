<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Renewal;

/** Fixed reasons only (PV-140 to PV-143); the API maps each to a status code. */
final class DomainRenewalRefused extends \RuntimeException
{
    public const string NOT_FOUND = 'domain_not_found';
    public const string NOT_ALLOWED = 'not_permitted';
    public const string BILLING_REQUIRED = 'billing_details_required';
    public const string UNAVAILABLE = 'renewal_unavailable';
    public const string WINDOW_CLOSED = 'renewal_window_closed';
    public const string TERM_LIMIT = 'renewal_term_limit';
    public const string PENDING = 'renewal_pending';
    public const string TERMS_REQUIRED = 'terms_not_accepted';
    public const string KEY_INVALID = 'idempotency_key_invalid';
    public const string KEY_REUSED = 'idempotency_key_reused';
    public const string BUSY = 'renewal_busy';
    public const string TOO_MANY = 'too_many_requests';
    /** PV-239: an automatic renewal only; the account's available credit does not cover the whole total. */
    public const string INSUFFICIENT_CREDIT = 'insufficient_credit';
    /** PV-306: the daily sync found the domain gone at its registrar; staff must look first. */
    public const string CONTACT_SUPPORT = 'contact_support';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct($reason);
    }
}
