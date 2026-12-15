<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\AutoRenew;

/** Turning auto-renew on or off was refused; the reason is a fixed code (PV-236). */
final class DomainAutoRenewRefused extends \RuntimeException
{
    public const string MALFORMED = 'malformed_request';
    public const string NOT_FOUND = 'domain_not_found';
    /** The member may not make payments for the account. */
    public const string NOT_ALLOWED = 'not_permitted';
    public const string TERMS_REQUIRED = 'terms_not_accepted';
    /** The holding registrar has no renew call here, or online renewal is no longer offered for this term. */
    public const string UNAVAILABLE = 'auto_renew_unavailable';
    public const string TOO_MANY = 'too_many_requests';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Auto-renew change refused: ' . $reason);
    }
}
