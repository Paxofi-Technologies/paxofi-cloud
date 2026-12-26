<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferOut;

/** Why a lock or transfer code request was refused (THREAT-MODEL-PROVISIONING.md PV-273 to PV-275). A fixed code. */
final class DomainTransferOutRefused extends \RuntimeException
{
    public const string MALFORMED = 'malformed_request';
    public const string NOT_FOUND = LockRequestResult::NOT_FOUND;
    public const string UNAVAILABLE = LockRequestResult::UNAVAILABLE;
    public const string PENDING = LockRequestResult::PENDING;
    public const string UNCHANGED = LockRequestResult::UNCHANGED;
    public const string TOO_MANY = LockRequestResult::TOO_MANY;
    public const string SUSPENDED = LockRequestResult::SUSPENDED;
    public const string RECENTLY_LINKED = LockRequestResult::RECENTLY_LINKED;
    public const string CONTACT_SUPPORT = LockRequestResult::CONTACT_SUPPORT;
    /** THREAT-MODEL-IDENTITY §6.34, T-70: the account owner's sign-in address changed in the last 48 hours. */
    public const string RECENT_EMAIL_CHANGE = 'recent_email_change';
    /** PV-345, T-81: support turned off the account owner's two-step verification in the last 48 hours. */
    public const string RECENT_RECOVERY = 'recent_sign_in_recovery';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Lock request refused: ' . $reason);
    }
}
