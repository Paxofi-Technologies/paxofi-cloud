<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Contacts;

/** Why a contact change was refused (THREAT-MODEL-PROVISIONING.md PV-322 to PV-329). A fixed code; never a contact value. */
final class DomainContactsRefused extends \RuntimeException
{
    public const string MALFORMED = 'malformed_request';
    public const string INVALID = 'validation_failed';
    /** PV-383: no agreement to the new details going to the registrar and registry. */
    public const string CONTACT_CONSENT_REQUIRED = 'contact_consent_required';
    /** PV-322: viewers, billing and technical members cannot. */
    public const string NOT_ALLOWED = 'owner_or_admin_only';
    /** PV-323, T-70: the account owner's sign-in email changed in the last 48 hours. */
    public const string RECENT_EMAIL_CHANGE = 'recent_email_change';
    /** PV-345, T-81: support turned off the account owner's two-step verification in the last 48 hours. */
    public const string RECENT_RECOVERY = 'recent_sign_in_recovery';
    /** PV-328, PV-329: no confirmed call for this registrar, or a .ng name. */
    public const string CONTACT_SUPPORT = 'contact_support';
    public const string NOT_FOUND = ContactChangeRequestResult::NOT_FOUND;
    public const string UNAVAILABLE = ContactChangeRequestResult::UNAVAILABLE;
    public const string PENDING = ContactChangeRequestResult::PENDING;
    public const string UNCHANGED = ContactChangeRequestResult::UNCHANGED;
    public const string TOO_MANY = ContactChangeRequestResult::TOO_MANY;
    public const string SUSPENDED = ContactChangeRequestResult::SUSPENDED;
    public const string RECENTLY_LINKED = ContactChangeRequestResult::RECENTLY_LINKED;

    /** @param array<string, string> $errors field => message, for INVALID only */
    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0, public readonly array $errors = [])
    {
        parent::__construct('Contact change refused: ' . $reason);
    }
}
