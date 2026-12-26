<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Checkout;

/** Fixed reasons only; the API maps each to a status code. */
final class CheckoutRefused extends \RuntimeException
{
    public const string TOO_MANY = 'too_many_requests';
    public const string CART_EMPTY = 'cart_empty';
    /** Domains and hosting plans together are more than one order holds. */
    public const string CART_TOO_LARGE = 'cart_too_large';
    public const string BILLING_REQUIRED = 'billing_details_required';
    /** CD-30: saved details from before the postcode was required. */
    public const string POSTCODE_REQUIRED = 'billing_postcode_required';
    public const string NOT_OWNER = 'not_account_owner';
    public const string REVIEW_NOT_FOUND = 'review_not_found';
    public const string REVIEW_PENDING = 'review_pending';
    public const string REVIEW_BLOCKED = 'review_blocked';
    public const string TERMS_REQUIRED = 'terms_not_accepted';
    /** PV-383: the customer has not agreed to their contact details going to the registrar and registry. */
    public const string CONTACT_CONSENT_REQUIRED = 'contact_consent_required';
    public const string COUNTRY_CONFIRMATION = 'billing_country_confirmation_required';
    public const string PRICE_CHANGED = 'price_changed';
    public const string KEY_INVALID = 'idempotency_key_invalid';
    public const string KEY_REUSED = 'idempotency_key_reused';
    public const string BUSY = 'checkout_busy';
    /** PV-103: a line marked public needs the customer's consent to publication. */
    public const string WHOIS_CONSENT_REQUIRED = 'whois_consent_required';
    /** PV-104: privacy is not offered for a line, so it can only be bought public. */
    public const string WHOIS_PRIVACY_UNAVAILABLE = 'whois_privacy_unavailable';
    /** PV-T68: the public list names a domain that is not in the review, or names one twice. */
    public const string WHOIS_CHOICE_INVALID = 'whois_choice_invalid';

    public function __construct(public readonly string $reason, public readonly int $retryAfter = 0)
    {
        parent::__construct($reason);
    }
}
