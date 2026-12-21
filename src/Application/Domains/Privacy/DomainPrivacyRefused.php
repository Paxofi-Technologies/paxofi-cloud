<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Privacy;

/** Why a privacy change request was refused (THREAT-MODEL-PROVISIONING.md PV-113 to PV-117, PV-123). A fixed code. */
final class DomainPrivacyRefused extends \RuntimeException
{
    public const string INVALID = 'malformed_request';
    public const string CONSENT_REQUIRED = 'whois_consent_required';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'throttled';
    public const string NOT_FOUND = PrivacyRequestResult::NOT_FOUND;
    public const string UNAVAILABLE = PrivacyRequestResult::UNAVAILABLE;
    public const string PENDING = PrivacyRequestResult::PENDING;
    public const string UNCHANGED = PrivacyRequestResult::UNCHANGED;
    public const string TOO_MANY = PrivacyRequestResult::TOO_MANY;
    public const string SUSPENDED = PrivacyRequestResult::SUSPENDED;

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct('Domain privacy change refused: ' . $reason);
    }
}
