<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\TransferIn;

/** Fixed reasons only (THREAT-MODEL-PROVISIONING.md PV-258 to PV-264); the API maps each to a status code. */
final class DomainTransferInRefused extends \RuntimeException
{
    public const string INVALID = 'validation_failed';
    public const string NOT_ALLOWED = 'not_permitted';
    public const string BILLING_REQUIRED = 'billing_details_required';
    public const string POSTCODE_REQUIRED = 'billing_postcode_required';
    public const string UNAVAILABLE = 'transfer_unavailable';
    public const string ALREADY_WITH_US = 'already_with_us';
    public const string PENDING = 'transfer_pending';
    /** PV-383: no agreement to contact details going to the registrar and registry. */
    public const string CONTACT_CONSENT_REQUIRED = 'contact_consent_required';
    public const string TERMS_REQUIRED = 'terms_not_accepted';
    public const string CONSENT_REQUIRED = 'whois_consent_required';
    public const string PRIVACY_UNAVAILABLE = 'whois_privacy_unavailable';
    public const string CHOICE_INVALID = 'whois_choice_invalid';
    public const string KEY_INVALID = 'idempotency_key_invalid';
    public const string KEY_REUSED = 'idempotency_key_reused';
    public const string BUSY = 'transfer_busy';
    public const string TOO_MANY = 'too_many_requests';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct($reason);
    }
}
