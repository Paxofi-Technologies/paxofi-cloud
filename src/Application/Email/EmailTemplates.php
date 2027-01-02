<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Email;

use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Abuse\AbuseKind;
use PaxofiCloud\Domain\Support\Department;
use PaxofiCloud\Domain\Support\Priority;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\OrderLevel;
use PaxofiCloud\Application\Operations\Switches\OrderScope;
use PaxofiCloud\Application\Monitoring\CallOutcome;
use PaxofiCloud\Application\Monitoring\MonitoredService;
use PaxofiCloud\Application\Provisioning\Registration\DomainNames;
use PaxofiCloud\Domain\Domains\ExpiryReminder;
use PaxofiCloud\Domain\Hosting\RenewalReminder;
use PaxofiCloud\Domain\Hosting\StopCause;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\PaymentReference;
use PaxofiCloud\Domain\Payments\RefundReason;
use PaxofiCloud\Domain\Providers\ProviderConnection;

/**
 * The transactional email templates, kept in code so they are reviewed like
 * code (threat model E-8):
 *
 * - Links are built only from the configured application URL, never from a
 *   request's Host header (T-26/M-04).
 * - One-time tokens travel in the URL fragment (#token=…), which browsers do
 *   not send to servers, proxies or Referer headers; the page reads it and
 *   POSTs it.
 * - The only customer-supplied value is the first name. It is reduced to
 *   letters, spaces, apostrophes and hyphens (no URLs or markup can survive)
 *   and HTML-escaped (M-05).
 * - Security alerts (threat model §6.15, T-53) add the device, location, IP
 *   and time of the request; each is checked against a strict pattern
 *   (anything else shows as "Unknown") and escaped. Their only link is the
 *   Security page, where the customer signs in as usual.
 */
final readonly class EmailTemplates
{
    public const string VERIFY_EMAIL = 'verify-email';
    public const string ACCOUNT_EXISTS = 'account-exists';
    /** IAM-012: a 30-minute, single-use link to set a new password (threat model §6.5). */
    public const string PASSWORD_RESET = 'password-reset';
    /** §6.34: the confirmation link to the new address, and the undo link to the old one. */
    public const string EMAIL_CHANGE_CONFIRM = 'email-change-confirm';
    public const string EMAIL_CHANGED = 'email-changed';
    public const string MFA_RESET_SCHEDULED = 'mfa-reset-scheduled';
    public const string SIGN_IN_ALERT = 'sign-in-alert';
    public const string NEW_DEVICE_ALERT = 'new-device-alert';
    public const string SIGN_IN_ATTEMPTS_ALERT = 'sign-in-attempts-alert';
    public const string SECURITY_CHANGE = 'security-change';
    public const string STAFF_INVITATION = 'staff-invitation';
    /** §6.30: an operator reset the member's sign-in; a fresh setup link. */
    public const string STAFF_SIGN_IN_RESET = 'staff-sign-in-reset';
    /** §6.36: every staff manager hears that a member's sign-in was reset on the Staff page. */
    public const string STAFF_SIGN_IN_RESET_NOTICE = 'staff-sign-in-reset-notice';
    public const string STAFF_ACTIVATED = 'staff-activated';
    public const string STAFF_ROLES_ADDED = 'staff-roles-added';
    public const string STAFF_SIGN_IN_CODE = 'staff-sign-in-code';
    public const string PROVIDER_CREDENTIAL_CHANGED = 'provider-credential-changed';
    public const string PRICE_SYNC_PROBLEM = 'price-sync-problem';
    public const string STAFF_SECURITY_CHANGE = 'staff-security-change';
    public const string PAYMENT_CREDITED = 'payment-credited';
    public const string PAYMENT_AMOUNT_MISMATCH = 'payment-amount-mismatch';
    public const string BILLING_PAYMENT_REVIEW = 'billing-payment-review';
    public const string CREDIT_ADDED = 'credit-added';
    /** E-19: good news for the account owner. */
    public const string PAYMENT_RECEIVED = 'payment-received';
    public const string DOMAIN_REGISTERED = 'domain-registered';
    public const string HOSTING_READY = 'hosting-ready';
    /** THREAT-MODEL-SUPPORT.md SU-6: a ticket was received, answered or closed; and to staff. */
    public const string SUPPORT_TICKET = 'support-ticket';
    public const string SUPPORT_STAFF = 'support-staff';
    /** THREAT-MODEL-ABUSE-REPORTS.md AB-5, AB-10, AB-11. */
    public const string ABUSE_RECEIPT = 'abuse-receipt';
    public const string ABUSE_STAFF = 'abuse-staff';
    /** THREAT-MODEL-RECONCILIATION.md RC-11. */
    public const string RECONCILIATION_SERIOUS = 'reconciliation-serious';
    public const string BILLING_TOP_UP_LIMIT = 'billing-top-up-limit';
    /** THREAT-MODEL-PAYMENTS.md BT-7, BT-9, BT-10: a bank transfer needs a person. */
    public const string BILLING_TRANSFER_REVIEW = 'billing-transfer-review';
    public const string BILLING_CREDIT_HOLD = 'billing-credit-hold';
    /** THREAT-MODEL-PAYMENTS.md MC-10: a manual bank credit, to the account owner and to Billing. */
    public const string MANUAL_CREDIT = 'manual-credit';
    public const string BILLING_MANUAL_CREDIT = 'billing-manual-credit';
    public const string REFUND_APPROVED = 'refund-approved';
    public const string BILLING_REFUND = 'billing-refund';
    public const string BILLING_EXTERNAL_REFUND = 'billing-external-refund';
    public const string ORDER_CANCELLED_BY_STAFF = 'order-cancelled-by-staff';
    public const string EMAIL_DELIVERY_PROBLEM = 'email-delivery-problem';
    public const string ORDER_NEEDS_STAFF = 'order-needs-staff';
    public const string ORDER_JOBS_WAITING = 'order-jobs-waiting';
    public const string REGISTRAR_UNAVAILABLE = 'registrar-unavailable';
    /** Provisioning PV-319: registrations moved from a registrar that is down to another. */
    public const string REGISTRAR_FAILOVER = 'registrar-failover';
    /** Provisioning PV-306, PV-307: the daily sync found a domain gone at its registrar, or a different expiry there. */
    public const string DOMAIN_NOT_AT_REGISTRAR = 'domain-not-at-registrar';
    public const string DOMAIN_EXPIRY_DIFFERS = 'domain-expiry-differs';
    /** THREAT-MODEL-EXISTING-DOMAINS.md ED-27. */
    public const string DOMAIN_RENEWED_UNPAID = 'domain-renewed-unpaid';
    // THREAT-MODEL-OPERATING-SWITCHES.md OS-11: a switch was asked for, turned on or off, or a request cancelled.
    public const string OPERATING_SWITCH_CHANGED = 'operating-switch-changed';
    /** Service status down alerts (THREAT-MODEL-SERVICE-STATUS.md SS-12). */
    public const string SERVICE_DOWN = 'service-down';
    public const string SERVICE_RECOVERED = 'service-recovered';
    /** Domain expiry reminders to the account owner (THREAT-MODEL-PROVISIONING.md PV-223). */
    public const string DOMAIN_EXPIRY_REMINDER = 'domain-expiry-reminder';
    /** Auto-renew from account credit, to the account owner (THREAT-MODEL-PROVISIONING.md PV-238, PV-241, PV-242). */
    public const string DOMAIN_AUTO_RENEW = 'domain-auto-renew';
    /** THREAT-MODEL-HOSTING.md HO-49: the renewal invoice and its reminders. */
    public const string HOSTING_RENEWAL = 'hosting-renewal';
    /** THREAT-MODEL-HOSTING.md HO-50, HO-52, HO-55, HO-56: suspended, back on, about to end, ended. */
    public const string HOSTING_STATE = 'hosting-state';
    /** HO-51, to staff. */
    public const string HOSTING_CREDIT_RENEWAL = 'hosting-credit-renewal';
    public const string HOSTING_SUSPENSIONS_HELD = 'hosting-suspensions-held';
    /** To staff: a hosting server's token runs out soon (THREAT-MODEL-HOSTING.md HO-78). */
    public const string HOSTING_TOKEN_EXPIRES = 'hosting-token-expires';
    public const string CREDENTIAL_REVIEW_DUE = 'credential-review-due';
    public const string DOMAIN_TRANSFER_CODE = 'domain-transfer-code';
    public const string DOMAIN_TRANSFER_OUT = 'domain-transfer-out';
    /** PV-330: look for the registrar's email and confirm the registrant address. */
    public const string DOMAIN_VERIFICATION_REMINDER = 'domain-verification-reminder';
    /** PV-339: a domain was put on abuse hold, or the hold was lifted. */
    public const string DOMAIN_ABUSE_HOLD = 'domain-abuse-hold';
    /** THREAT-MODEL-EXISTING-DOMAINS.md ED-12, ED-18: staff linked a domain to an account, or took it out. */
    public const string DOMAIN_LINKED = 'domain-linked';
    /** THREAT-MODEL-EXISTING-DOMAINS.md ED-10: to the owner's email at the registrar. */
    public const string DOMAIN_CLAIM_CODE = 'domain-claim-code';
    /** Provisioning PV-388: to a domain's owner contact, who may have no account here. */
    public const string DOMAIN_CONTACT_NOTICE = 'domain-contact-notice';
    /** PV-339: the hold categories in plain words; never the reporter or the evidence. */
    public const array ABUSE_CATEGORIES = [
        'phishing' => 'phishing',
        'malware' => 'malware',
        'botnet' => 'a botnet',
        'spam' => 'spam',
        'illegal_content' => 'illegal content',
        'fraud' => 'fraud',
        'other' => 'a breach of our Acceptable Use Policy',
    ];
    /** What the auto-renew email reports. */
    public const array AUTO_RENEW_OUTCOMES = ['renewed', 'insufficient_credit', 'consent_lapsed'];

    /** What the staff refund email reports (PY-26), with how it reads. */
    public const array REFUND_EVENTS = [
        'requested' => 'was requested and approved by its request (it is within the single-approver limit)',
        'awaiting_approval' => 'was requested and is waiting for a second staff member to approve it',
        'approved' => 'was approved by a second staff member',
        'rejected' => 'was rejected; nothing will be paid',
        'cancelled' => 'was cancelled before a decision; nothing will be paid',
        'retried' => 'is being sent to the gateway again after a failed payout',
        'payout_failed' => 'could not be paid out by the gateway, so the amount stays as the customer\'s account credit; retry it from Refunds if the payout should still be made',
        'record_requested' => 'was made in the gateway\'s dashboard; a staff member asked to record it in PaxofiCloud, and a second staff member with refund approval must approve that on the Refunds page. Approving books it; nothing more is paid',
        'recorded_outside' => 'was made in the gateway\'s dashboard and has now been recorded in PaxofiCloud; nothing more is paid',
        'payout_unanswered' => 'was sent to the gateway 7 days ago and still has no final answer. The amount is held back, so it cannot be spent as credit, and we check once a day until day 30. You can already look it up in the gateway dashboard',
        'payout_needs_decision' => 'has had no final answer from the gateway for 30 days. The amount stays held back. Look the payment up in the gateway dashboard, then say on the Refunds page whether the refund was paid; two staff members must give the same answer',
        'said_paid' => 'has no answer from the gateway, and a staff member found in its dashboard that it was paid. A second staff member with refund approval must check the dashboard and confirm it on the Refunds page',
        'said_not_paid' => 'has no answer from the gateway, and a staff member found in its dashboard that it was not paid. A second staff member with refund approval must check the dashboard and confirm it on the Refunds page',
        'confirmed_paid' => 'was confirmed as paid by two staff members and is now booked as completed',
        'confirmed_not_paid' => 'was confirmed as not paid by two staff members, so it is recorded as failed and the amount is the customer\'s account credit again; it can be sent again from Refunds',
    ];

    /** Roles the founder bootstrap can add (§6.23), with how they read. */
    /**
     * Plain-language names for every staff role (identity §6.23), so a roles
     * notice can name whatever a grant added. EmailTemplatesTest checks every
     * StaffRole has one, so a new role cannot leave the notice unrenderable.
     */
    public const array ROLE_LABELS = [
        'support' => 'Support (customer look-up and replies)',
        'billing' => 'Billing (refund approval and billing suspensions)',
        'provisioning_operator' => 'Provisioning operator (provisioning jobs and operational suspensions)',
        'abuse' => 'Abuse (abuse suspensions and terminations)',
        'catalogue' => 'Catalogue (products, prices and provider costs)',
        'finance' => 'Finance (refund requests and reports)',
        'security_admin' => 'Security admin (staff access and provider credentials)',
        'super_admin' => 'Super admin (every permission)',
    ];

    /** Problems the price-sync alert can report (DR-8, DR-9), with how they read. */
    public const array PRICE_SYNC_PROBLEMS = [
        'credential_refused' => 'The provider refused our API credential, so prices cannot be updated until it is fixed. Check the credential under API providers → Domain registrars; for Namecheap, also check that the server IP address entered there is whitelisted in the Namecheap account.',
        'repeated_failures' => 'The price sync has failed three times in a row. The last good prices are still in use.',
        'quarantined' => 'The new price list looked wrong (many extensions missing or large cost changes), so it was held for review. Nothing was changed.',
    ];

    /** Delivery alerts (email threat model E-17), with how they read; {affected} and {sent} are counts. */
    public const array EMAIL_DELIVERY_PROBLEMS = [
        'hard_bounces' => 'Many of our emails are bouncing because the address does not exist: {affected} of {sent} messages sent in the last 24 hours had a hard bounce. Providers suspend accounts whose bounce rate stays high. Check the Email delivery page for which emails are affected.',
        'complaints' => 'Recipients are marking our emails as spam: {affected} of {sent} messages sent in the last 24 hours drew a complaint. Providers suspend accounts whose complaint rate stays above 0.3 %. Check the Email delivery page for which emails are affected.',
        'quota_exhausted' => 'The provider refused to send because the account is out of email credits or past its daily quota. Mail is retried later and goes through the failover provider if one is set. Check the plan and credits in the provider\'s dashboard.',
        'quota_low' => 'The provider account has only {affected} email credits left. When they run out the provider refuses to send, and sign-in codes and invoices go out only through the failover provider if one is set. Top up or upgrade the plan in the provider\'s dashboard.',
    ];

    /** Report sources the delivery alert can name. */
    private const array EMAIL_SOURCES = ['brevo' => 'Brevo', 'postmark' => 'Postmark', 'resend' => 'Resend'];
    /** Provisioning PV-43: job kinds in plain words. */
    private const array JOB_KINDS = ['domain_register' => 'domain registration', 'domain_renew' => 'domain renewal', 'domain_transfer_in' => 'domain transfer in', 'hosting_create' => 'web hosting', 'hosting_change' => 'change of hosting plan', 'hosting_renew' => 'renewal of web hosting'];
    /** Provisioning PV-55: registrars that have a circuit breaker. */
    private const array REGISTRARS = ['domainnameapi' => 'DomainNameAPI', 'go54' => 'go54 (Whogohost)', OrderScope::GO54_NIGERIAN => 'go54 (Whogohost), Nigerian extensions', 'namecheap' => 'Namecheap', 'dynadot' => 'Dynadot', 'spaceship' => 'Spaceship'];

    /** Changes the security-change email can report, with how they read. */
    public const array SECURITY_CHANGES = [
        'mfa_enabled' => 'Two-step verification was turned on',
        'mfa_disabled' => 'Two-step verification was turned off',
        'recovery_codes_regenerated' => 'New recovery codes were created; the old ones no longer work',
        'session_revoked' => 'Another device was signed out of your account',
        'other_sessions_revoked' => 'All other devices were signed out of your account',
        'password_reset' => 'Your password was reset and every device was signed out of your account',
        // §6.34: sent to the address of the moment; the new address itself is never named here.
        'email_change_requested' => 'A change of the email address you sign in with was asked for. Nothing changes unless the new address is confirmed',
        'email_change_reverted' => 'A change of your sign-in email was undone: your address is back, every device was signed out and your password must be set again',
        // §6.35: support-led two-step recovery.
        'mfa_reset_cancelled' => 'The removal of two-step verification that support scheduled was cancelled. Nothing changed',
        'mfa_reset_completed' => 'Two-step verification was removed after the 24-hour wait, and every other device was signed out. Turn it on again from Security',
        // Provisioning PV-174: names no domain or host.
        'domain_nameservers_changed' => 'A change of name servers was asked for on one of your domains',
        // Provisioning PV-322: names no domain and no contact.
        'domain_contact_changed' => 'A change of the owner contact details was asked for on one of your domains',
        // Provisioning PV-279: names no domain; the code itself goes only to the account owner.
        'domain_unlock_requested' => 'One of your domains was asked to be unlocked so it can be transferred to another registrar',
        'domain_transfer_code_requested' => 'The transfer code for one of your domains was asked for; we email it to the account owner only',
    ];

    /** §6.25: staff session changes; the member's own action, or a security administrator's. */
    public const array STAFF_CHANGES = [
        'session_revoked' => 'A device was signed out of your admin account',
        'other_sessions_revoked' => 'All other devices were signed out of your admin account',
        'sessions_ended_by_manager' => 'A security administrator signed your admin account out on every device',
        'recovery_code_used' => 'One of your admin recovery codes was used to confirm a change',
        'recovery_codes_regenerated' => 'New admin recovery codes were created; the old ones no longer work',
    ];

    /** Order alerts that can also be about a domain without an order (ED-16). */
    private const array DOMAIN_ALERTS = [
        'privacy_change' => 'A WHOIS privacy change',
        'nameserver_change' => 'A name server change',
        'restore_request' => 'A request to restore the expired domain',
        'lock_request' => 'A domain lock or transfer code request',
        'contact_change' => 'A change of the owner contact details',
        'dns_change' => 'A DNS record change',
    ];

    private const string DISPLAY_TIMEZONE = 'Africa/Lagos';

    /** E-20: how to reach the company, at the foot of every email (CEO, 27 Dec 2026). */
    private const string SUPPORT_EMAIL = 'support@paxofi.com';
    private const string BILLING_EMAIL = 'billing@paxofi.com';
    private const string GENERAL_EMAIL = 'hello-cloud@paxofi.com';
    private const string PHONE = '+234 916 243 2664';
    private const string COMPANY = 'PaxofiCloud, a service of Paxofi Technologies LTD';
    private const string ADDRESS = '33, Oyebamiji Street, Oke Aro, Ogun State, Nigeria';

    private string $appUrl;

    /** Staff invitations link to the admin origin (§6.17); null when the admin console is not configured. */
    private ?string $adminUrl;

    /** E-20: the site the logo is loaded from; our own site unless set. */
    private string $logoSite;

    public function __construct(string $appUrl, private string $productName = 'PaxofiCloud', ?string $adminUrl = null, ?string $logoSite = null)
    {
        $this->appUrl = self::url($appUrl, 'APP_URL');
        $this->adminUrl = $adminUrl === null || $adminUrl === '' ? null : self::url($adminUrl, 'ADMIN_URL');
        $this->logoSite = $logoSite === null || $logoSite === '' ? $this->appUrl : self::url($logoSite, 'EMAIL_LOGO_SITE');
    }

    /** @return list<string> */
    public static function names(): array
    {
        return [self::PAYMENT_RECEIVED, self::DOMAIN_REGISTERED, self::HOSTING_READY, self::SUPPORT_TICKET, self::SUPPORT_STAFF, self::ABUSE_RECEIPT, self::ABUSE_STAFF, self::RECONCILIATION_SERIOUS, self::VERIFY_EMAIL, self::ACCOUNT_EXISTS, self::PASSWORD_RESET, self::EMAIL_CHANGE_CONFIRM, self::EMAIL_CHANGED, self::MFA_RESET_SCHEDULED, self::SIGN_IN_ALERT, self::NEW_DEVICE_ALERT, self::SIGN_IN_ATTEMPTS_ALERT, self::SECURITY_CHANGE, self::STAFF_INVITATION, self::STAFF_SIGN_IN_RESET, self::STAFF_SIGN_IN_RESET_NOTICE, self::STAFF_ACTIVATED, self::STAFF_ROLES_ADDED, self::STAFF_SIGN_IN_CODE, self::PROVIDER_CREDENTIAL_CHANGED, self::PRICE_SYNC_PROBLEM, self::STAFF_SECURITY_CHANGE, self::PAYMENT_CREDITED, self::PAYMENT_AMOUNT_MISMATCH, self::BILLING_PAYMENT_REVIEW, self::CREDIT_ADDED, self::BILLING_TOP_UP_LIMIT, self::BILLING_TRANSFER_REVIEW, self::BILLING_CREDIT_HOLD, self::MANUAL_CREDIT, self::BILLING_MANUAL_CREDIT, self::REFUND_APPROVED, self::BILLING_REFUND, self::BILLING_EXTERNAL_REFUND, self::ORDER_CANCELLED_BY_STAFF, self::EMAIL_DELIVERY_PROBLEM, self::ORDER_NEEDS_STAFF, self::ORDER_JOBS_WAITING, self::REGISTRAR_UNAVAILABLE, self::REGISTRAR_FAILOVER, self::DOMAIN_NOT_AT_REGISTRAR, self::DOMAIN_EXPIRY_DIFFERS, self::DOMAIN_RENEWED_UNPAID, self::OPERATING_SWITCH_CHANGED, self::SERVICE_DOWN, self::SERVICE_RECOVERED, self::HOSTING_RENEWAL, self::HOSTING_STATE, self::HOSTING_CREDIT_RENEWAL, self::HOSTING_SUSPENSIONS_HELD, self::HOSTING_TOKEN_EXPIRES, self::CREDENTIAL_REVIEW_DUE, self::DOMAIN_EXPIRY_REMINDER, self::DOMAIN_AUTO_RENEW, self::DOMAIN_TRANSFER_CODE, self::DOMAIN_TRANSFER_OUT, self::DOMAIN_ABUSE_HOLD, self::DOMAIN_LINKED, self::DOMAIN_CLAIM_CODE, self::DOMAIN_CONTACT_NOTICE, self::DOMAIN_VERIFICATION_REMINDER];
    }

    /** @param array<string, string> $parameters */
    public function render(EmailAddress $to, string $template, array $parameters, string $idempotencyKey): EmailMessage
    {
        $name = self::firstName($parameters['name'] ?? '');

        return self::signed(match ($template) {
            self::VERIFY_EMAIL => $this->verifyEmail($to, $name, self::token($parameters), $idempotencyKey),
            self::ACCOUNT_EXISTS => $this->accountExists($to, $name, $idempotencyKey),
            self::PASSWORD_RESET => $this->passwordReset($to, $name, self::token($parameters), $idempotencyKey),
            self::EMAIL_CHANGE_CONFIRM => $this->emailChangeConfirm($to, $name, self::token($parameters), $idempotencyKey),
            self::EMAIL_CHANGED => $this->emailChanged($to, $name, self::token($parameters), $parameters, $idempotencyKey),
            self::MFA_RESET_SCHEDULED => $this->mfaResetScheduled($to, $name, self::token($parameters), $parameters, $idempotencyKey),
            self::STAFF_INVITATION => $this->staffInvitation($to, $name, self::token($parameters), $idempotencyKey),
            self::STAFF_SIGN_IN_RESET => $this->staffSignInReset($to, $name, self::token($parameters), ($parameters['by'] ?? '') === 'admin' ? 'An admin' : 'An operator', $idempotencyKey),
            self::STAFF_SIGN_IN_RESET_NOTICE => $this->staffSignInResetNotice($to, $name, self::personName($parameters['staff_name'] ?? ''), self::personName($parameters['by_name'] ?? ''), $idempotencyKey),
            self::STAFF_ACTIVATED => $this->staffActivated($to, $name, self::personName($parameters['staff_name'] ?? ''), $idempotencyKey),
            self::STAFF_ROLES_ADDED => $this->staffRolesAdded($to, $name, $parameters['roles'] ?? '', $idempotencyKey),
            self::STAFF_SIGN_IN_CODE => $this->staffSignInCode($to, $name, $parameters, $idempotencyKey),
            self::PROVIDER_CREDENTIAL_CHANGED => $this->providerCredentialChanged($to, $name, $parameters, $idempotencyKey),
            self::PRICE_SYNC_PROBLEM => $this->priceSyncProblem($to, $name, $parameters, $idempotencyKey),
            self::EMAIL_DELIVERY_PROBLEM => $this->emailDeliveryProblem($to, $name, $parameters, $idempotencyKey),
            self::ORDER_NEEDS_STAFF => $this->orderNeedsStaff($to, $name, $parameters, $idempotencyKey),
            self::ORDER_JOBS_WAITING => $this->orderJobsWaiting($to, $name, $parameters, $idempotencyKey),
            self::REGISTRAR_UNAVAILABLE => $this->registrarUnavailable($to, $name, $parameters, $idempotencyKey),
            self::REGISTRAR_FAILOVER => $this->registrarFailover($to, $name, $parameters, $idempotencyKey),
            self::DOMAIN_NOT_AT_REGISTRAR, self::DOMAIN_EXPIRY_DIFFERS, self::DOMAIN_RENEWED_UNPAID => $this->domainRegistryAlert($template, $to, $name, $parameters, $idempotencyKey),
            self::OPERATING_SWITCH_CHANGED => $this->operatingSwitchChanged($to, $name, $parameters, $idempotencyKey),
            self::SERVICE_DOWN => $this->serviceDown($to, $name, $parameters, $idempotencyKey),
            self::SERVICE_RECOVERED => $this->serviceRecovered($to, $name, $parameters, $idempotencyKey),
            self::DOMAIN_EXPIRY_REMINDER => $this->domainExpiryReminder($to, $name, $parameters, $idempotencyKey),
            self::HOSTING_RENEWAL => $this->hostingRenewal($to, $name, $parameters, $idempotencyKey),
            self::HOSTING_STATE => $this->hostingState($to, $name, $parameters, $idempotencyKey),
            self::HOSTING_CREDIT_RENEWAL => $this->hostingCreditRenewal($to, $name, $parameters, $idempotencyKey),
            self::HOSTING_SUSPENSIONS_HELD => $this->hostingSuspensionsHeld($to, $name, $parameters, $idempotencyKey),
            self::HOSTING_TOKEN_EXPIRES => $this->hostingTokenExpires($to, $name, $parameters, $idempotencyKey),
            self::CREDENTIAL_REVIEW_DUE => $this->credentialReviewDue($to, $name, $parameters, $idempotencyKey),
            self::DOMAIN_AUTO_RENEW => $this->domainAutoRenew($to, $name, $parameters, $idempotencyKey),
            self::DOMAIN_TRANSFER_CODE => $this->domainTransferCode($to, $name, $parameters, $idempotencyKey),
            self::DOMAIN_TRANSFER_OUT => $this->domainTransferOut($to, $name, $parameters, $idempotencyKey),
            self::DOMAIN_LINKED => $this->domainLinked($to, $name, $parameters, $idempotencyKey),
            self::DOMAIN_CLAIM_CODE => $this->domainClaimCode($to, $name, $parameters, $idempotencyKey),
            self::DOMAIN_CONTACT_NOTICE => $this->domainContactNotice($to, $parameters, $idempotencyKey),
            self::DOMAIN_ABUSE_HOLD => $this->domainAbuseHold($to, $name, $parameters, $idempotencyKey),
            self::DOMAIN_VERIFICATION_REMINDER => $this->domainVerificationReminder($to, $name, $parameters, $idempotencyKey),
            self::STAFF_SECURITY_CHANGE => $this->staffSecurityChange($to, $name, $parameters, $idempotencyKey),
            self::PAYMENT_CREDITED => $this->paymentCredited($to, $name, $parameters, $idempotencyKey),
            self::PAYMENT_AMOUNT_MISMATCH => $this->paymentAmountMismatch($to, $name, $parameters, $idempotencyKey),
            self::BILLING_PAYMENT_REVIEW => $this->billingPaymentReview($to, $name, $parameters, $idempotencyKey),
            self::CREDIT_ADDED => $this->creditAdded($to, $name, $parameters, $idempotencyKey),
            self::PAYMENT_RECEIVED => $this->paymentReceived($to, $name, $parameters, $idempotencyKey),
            self::DOMAIN_REGISTERED => $this->domainRegistered($to, $name, $parameters, $idempotencyKey),
            self::HOSTING_READY => $this->hostingReady($to, $name, $parameters, $idempotencyKey),
            self::SUPPORT_TICKET => $this->supportTicket($to, $name, $parameters, $idempotencyKey),
            self::SUPPORT_STAFF => $this->supportStaff($to, $name, $parameters, $idempotencyKey),
            self::ABUSE_RECEIPT => $this->abuseReceipt($to, $parameters, $idempotencyKey),
            self::ABUSE_STAFF => $this->abuseStaff($to, $name, $parameters, $idempotencyKey),
            self::RECONCILIATION_SERIOUS => $this->reconciliationSerious($to, $name, $parameters, $idempotencyKey),
            self::BILLING_TOP_UP_LIMIT => $this->billingTopUpLimit($to, $name, $parameters, $idempotencyKey),
            self::BILLING_TRANSFER_REVIEW => $this->billingTransferReview($to, $name, $parameters, $idempotencyKey),
            self::BILLING_CREDIT_HOLD => $this->billingCreditHold($to, $name, $parameters, $idempotencyKey),
            self::MANUAL_CREDIT => $this->manualCredit($to, $name, $parameters, $idempotencyKey),
            self::BILLING_MANUAL_CREDIT => $this->billingManualCredit($to, $name, $parameters, $idempotencyKey),
            self::REFUND_APPROVED => $this->refundApproved($to, $name, $parameters, $idempotencyKey),
            self::BILLING_REFUND => $this->billingRefund($to, $name, $parameters, $idempotencyKey),
            self::BILLING_EXTERNAL_REFUND => $this->billingExternalRefund($to, $name, $parameters, $idempotencyKey),
            self::ORDER_CANCELLED_BY_STAFF => $this->orderCancelledByStaff($to, $name, $parameters, $idempotencyKey),
            self::SIGN_IN_ALERT, self::NEW_DEVICE_ALERT, self::SIGN_IN_ATTEMPTS_ALERT, self::SECURITY_CHANGE => $this->securityAlert($to, $template, $name, $parameters, $idempotencyKey),
            default => throw new \InvalidArgumentException(sprintf('Unknown email template "%s".', $template)),
        });
    }

    private function verifyEmail(EmailAddress $to, string $name, string $token, string $key): EmailMessage
    {
        $link = $this->appUrl . '/verify-email#token=' . $token;
        $text = <<<TXT
            Hi {$name},

            Confirm your email address to finish setting up your {$this->productName} account:

            {$link}

            This link works once and expires in 24 hours. If you did not create an account, ignore this email.

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Confirm your email address', $text, $this->html(
            'Confirm your email address',
            sprintf('Hi %s,', self::e($name)),
            sprintf('Confirm your email address to finish setting up your %s account.', self::e($this->productName)),
            'Confirm email address',
            $link,
            'This link works once and expires in 24 hours. If you did not create an account, ignore this email.',
        ), self::VERIFY_EMAIL, $key);
    }

    private function staffSignInReset(EmailAddress $to, string $name, string $token, string $by, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff sign-in reset links cannot be sent.');
        }
        $link = $this->adminUrl . '/enrol#token=' . $token;
        $text = <<<TXT
            Hi {$name},

            {$by} reset your {$this->productName} admin sign-in. Your password, authenticator app, recovery codes and passkeys no longer work, and you have been signed out everywhere. Your roles are unchanged. Set up your sign-in again: choose a password and add an authenticator app:

            {$link}

            This link expires in 24 hours. If you did not ask for this reset, tell the security team now.

            {$this->productName}
            TXT;

        return new EmailMessage($to, "Your {$this->productName} admin sign-in was reset", $text, $this->html(
            "Your {$this->productName} admin sign-in was reset",
            sprintf('Hi %s,', self::e($name)),
            sprintf('%s reset your %s admin sign-in. Your password, authenticator app, recovery codes and passkeys no longer work, and you have been signed out everywhere. Your roles are unchanged. Set up your sign-in again: choose a password and add an authenticator app.', self::e($by), self::e($this->productName)),
            'Set up sign-in',
            $link,
            'This link expires in 24 hours. If you did not ask for this reset, tell the security team now.',
        ), self::STAFF_SIGN_IN_RESET, $key);
    }

    private function staffInvitation(EmailAddress $to, string $name, string $token, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff invitations cannot be sent.');
        }
        $link = $this->adminUrl . '/enrol#token=' . $token;
        $text = <<<TXT
            Hi {$name},

            You have been invited to the {$this->productName} admin console. Set up your sign-in: choose a password and add an authenticator app (such as Google Authenticator or Microsoft Authenticator):

            {$link}

            This link expires in 24 hours. If you did not expect this invitation, ignore this email and tell the security team.

            {$this->productName}
            TXT;

        return new EmailMessage($to, "Your {$this->productName} admin invitation", $text, $this->html(
            "Your {$this->productName} admin invitation",
            sprintf('Hi %s,', self::e($name)),
            sprintf('You have been invited to the %s admin console. Set up your sign-in: choose a password and add an authenticator app (such as Google Authenticator or Microsoft Authenticator).', self::e($this->productName)),
            'Set up sign-in',
            $link,
            'This link expires in 24 hours. If you did not expect this invitation, ignore this email and tell the security team.',
        ), self::STAFF_INVITATION, $key);
    }

    /**
     * Provider connections PC-7: every staff manager hears that a provider
     * credential was replaced. Names the provider and time only, never a value.
     *
     * @param array<string, string> $parameters
     */
    private function providerCredentialChanged(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $provider = ProviderConnection::tryFrom($parameters['provider'] ?? '')?->label() ?? 'A provider';
        $time = self::time($parameters['time'] ?? '');
        $link = $this->adminUrl . '/providers';
        $text = <<<TXT
            Hi {$name},

            The API credential for {$provider} was replaced in the {$this->productName} admin console at {$time}.

            If you did not expect this, check the provider connections page now and re-enter the correct credential:

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'A provider credential was changed', $text, $this->html(
            'A provider credential was changed',
            sprintf('Hi %s,', self::e($name)),
            sprintf('The API credential for %s was replaced in the %s admin console at %s.', self::e($provider), self::e($this->productName), self::e($time)),
            'Review provider connections',
            $link,
            'If you did not expect this, check the provider connections page now and re-enter the correct credential.',
        ), self::PROVIDER_CREDENTIAL_CHANGED, $key);
    }

    /**
     * Tells staff managers that a provider price sync needs attention. Names
     * the provider, the problem (a fixed code) and the time; nothing else.
     *
     * @param array<string, string> $parameters
     */
    private function priceSyncProblem(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $provider = ProviderConnection::tryFrom($parameters['provider'] ?? '')?->label() ?? 'A provider';
        $problem = self::PRICE_SYNC_PROBLEMS[$parameters['problem'] ?? ''] ?? throw new \InvalidArgumentException('Unknown price sync problem.');
        $time = self::time($parameters['time'] ?? '');
        $link = $this->adminUrl . '/providers';
        $text = <<<TXT
            Hi {$name},

            Price sync for {$provider} needs attention ({$time}):

            {$problem}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Price sync needs attention: ' . $provider, $text, $this->html(
            'Price sync needs attention',
            sprintf('Hi %s,', self::e($name)),
            sprintf('Price sync for %s needs attention (%s). %s', self::e($provider), self::e($time), self::e($problem)),
            'Review provider connections',
            $link,
            'Customers keep seeing the last good prices until this is resolved.',
        ), self::PRICE_SYNC_PROBLEM, $key);
    }

    /** @param array<string, string> $parameters */
    private function emailDeliveryProblem(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $source = self::EMAIL_SOURCES[$parameters['source'] ?? ''] ?? throw new \InvalidArgumentException('Unknown email source.');
        $problem = self::EMAIL_DELIVERY_PROBLEMS[$parameters['problem'] ?? ''] ?? throw new \InvalidArgumentException('Unknown email delivery problem.');
        foreach (['affected', 'sent'] as $count) {
            if (preg_match('/^\d{1,9}$/', $parameters[$count] ?? '') !== 1) {
                throw new \InvalidArgumentException('Counts must be whole numbers.');
            }
        }
        $problem = strtr($problem, ['{affected}' => $parameters['affected'], '{sent}' => $parameters['sent']]);
        $time = self::time($parameters['time'] ?? '');
        $link = $this->adminUrl . '/email-delivery';
        $text = <<<TXT
            Hi {$name},

            Email delivery through {$source} needs attention ({$time}):

            {$problem}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Email delivery needs attention: ' . $source, $text, $this->html(
            'Email delivery needs attention',
            sprintf('Hi %s,', self::e($name)),
            sprintf('Email delivery through %s needs attention (%s). %s', self::e($source), self::e($time), self::e($problem)),
            'Review email delivery',
            $link,
            'You get this alert at most once a day for each problem.',
        ), self::EMAIL_DELIVERY_PROBLEM, $key);
    }

    /**
     * Provisioning PV-43: an order needs a person. The order number, fixed
     * codes and a link only; never the domain, the customer or amounts.
     *
     * @param array<string, string> $parameters
     */
    private function orderNeedsStaff(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $order = $parameters['order'] ?? '';
        $code = $parameters['code'] ?? '';
        $isDomain = DomainNames::isValid($order);
        if ((preg_match('/^PXO-[0-9]{4}-[0-9]{6,}$/', $order) !== 1 && !$isDomain) || preg_match('/^[a-z][a-z_]{0,31}$/', $code) !== 1) {
            throw new \InvalidArgumentException('Order alerts take an order number and a fixed code.');
        }
        $uncertain = ($parameters['uncertain'] ?? '0') === '1';
        $what = match ($parameters['alert'] ?? '') {
            'job' => sprintf(
                'A %s on order %s needs staff (code %s).',
                self::JOB_KINDS[$parameters['kind'] ?? ''] ?? throw new \InvalidArgumentException('Unknown job kind.'),
                $order,
                $code,
            ),
            'compensation' => sprintf('The automatic refund of undelivered lines on order %s needs staff (code %s). Refund it by hand if it is due.', $order, $code),
            'fraud_hold' => sprintf('Order %s was paid but is held for review before delivery (code %s). Open it to see why it was flagged, then release it for delivery or cancel and refund it in full.', $order, $code),
            // THREAT-MODEL-PROVISIONING.md PV-119: the order and the code only.
            'privacy_change' => sprintf('A WHOIS privacy change for a domain on order %s needs staff (code %s). Open the order to see the domain and check it at the registrar.', $order, $code),
            // PV-172: the order and the code only.
            'nameserver_change' => sprintf('A name server change for a domain on order %s needs staff (code %s). Open the order to see the domain and check it at the registrar.', $order, $code),
            // PV-231, PV-232: the order and the code only.
            'restore_request' => sprintf('A customer asked us to restore an expired domain on order %s (code %s). Open the order to see the domain, check the restore cost at the registrar and reply to the customer with the price.', $order, $code),
            // Domain management DM-4: the order and the code only.
            // PV-286: the order and the code only; staff never unlock or read a code.
            'lock_request' => sprintf('A domain lock or transfer code request for a domain on order %s needs staff (code %s). Open the order to see the domain and check it at the registrar; the customer asks again once it is fixed.', $order, $code),
            // PV-325, PV-327: the order and the code only; never the contact.
            'contact_change' => sprintf('A change of the owner contact details for a domain on order %s needs staff (code %s). Open the order to see the domain and check it at the registrar; the customer asks again once it is fixed.', $order, $code),
            // THREAT-MODEL-HOSTING.md HO-45: the order and the code only.
            'hosting_renewal' => sprintf('The hosting sold on order %s has to be renewed, but no renewal invoice could be made (code %s). %s We try again tomorrow, and the hosting is not suspended for this.', $order, $code, match ($code) {
                'no_renewal_price' => 'Check that its plan still has a renewal price and a cost for this period on Hosting plans.',
                'no_billing_details' => 'The account has no billing details in the currency it was sold in.',
                default => 'The account has no active owner to invoice.',
            }),
            // THREAT-MODEL-HOSTING.md HO-64: the order and the code only.
            'hosting_state' => sprintf('The hosting sold on order %s could not be suspended or brought back on its server (code %s). %s We keep trying. Search for the domain on Hosting accounts to see which it is.', $order, $code, match ($code) {
                'suspended_by_hand' => 'The account was suspended on the server itself for another reason, so we leave it as it is. Check why in WHM.',
                'account_differs' => 'The server does not have the account we expect. Check it in WHM.',
                'server_refused' => 'The server refused the call. Check our key on that server.',
                default => 'The server does not answer.',
            }),
            // THREAT-MODEL-HOSTING.md HO-89: the order and the code only.
            'hosting_deletion' => sprintf('The ended hosting sold on order %s was approved for deletion, but something was not as expected (code %s). %s No other account is deleted today. "Ready to delete" on Hosting accounts shows which it is.', $order, $code, match ($code) {
                'backup_missing' => 'The server names no backup of it on another machine from after it was suspended, so nothing was sent.',
                'account_missing' => 'The server says it has no such account, though we did not delete it. Check it in WHM; nothing was sent.',
                'account_differs' => 'The account on the server has another domain, or belongs to another kind of server. Nothing was sent.',
                'not_suspended_by_us' => 'The account on the server is not suspended, or was suspended for a reason that is not ours. Nothing was sent.',
                'still_there' => 'The server was asked to delete it, but still has it. Check it in WHM before anybody approves it again.',
                'unconfirmed' => 'The server was asked to delete it, and we cannot see yet whether it did. It is not asked again; we keep looking.',
                'server_refused' => 'The server refused our call. Check the token for deleting on that server; nothing was sent.',
                default => 'The server does not answer, so nothing was sent.',
            }),
            'dns_change' => sprintf('A DNS record change for a domain on order %s needs staff (code %s). In the staff console, open the order, then DNS records beside the domain, to see why and send it again.', $order, $code),
            default => throw new \InvalidArgumentException('Unknown order alert.'),
        };
        if ($isDomain) {
            return $this->existingDomainNeedsStaff($to, $name, $order, $code, $parameters, $key);
        }
        if ($uncertain) {
            $what .= ' It may already have been bought: check the registrar account before acting.';
        }
        $time = self::time($parameters['time'] ?? '');
        $link = $this->adminUrl . '/orders';
        $text = <<<TXT
            Hi {$name},

            {$what}

            Open Orders, tick "Needs attention only" or search for {$order} ({$time}):
            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Order ' . $order . ' needs staff', $text, $this->html(
            'An order needs staff',
            sprintf('Hi %s,', self::e($name)),
            sprintf('%s Open Orders and search for %s (%s).', self::e($what), self::e($order), self::e($time)),
            'Open Orders',
            $link,
            'You get this alert at most once a day for each order.',
        ), self::ORDER_NEEDS_STAFF, $key);
    }

    /**
     * ED-16: the same alert for a domain that was never ordered here.
     *
     * @param array<string, string> $parameters
     */
    private function existingDomainNeedsStaff(EmailAddress $to, string $name, string $domain, string $code, array $parameters, string $key): EmailMessage
    {
        $kind = self::DOMAIN_ALERTS[$parameters['alert'] ?? ''] ?? throw new \InvalidArgumentException('This alert needs an order.');
        $what = sprintf('%s for %s needs staff (code %s). It has no order here: it was already in our registrar account. Check it at the registrar.', $kind, $domain, $code);
        $time = self::time($parameters['time'] ?? '');
        $link = $this->adminUrl . '/existing-domains';
        $text = <<<TXT
            Hi {$name},

            {$what}

            Open Existing domains and search for {$domain} ({$time}):
            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $domain . ' needs staff', $text, $this->html(
            'A domain needs staff',
            sprintf('Hi %s,', self::e($name)),
            sprintf('%s (%s)', self::e($what), self::e($time)),
            'Open Existing domains',
            $link,
            'You get this alert at most once a day for each domain.',
        ), self::ORDER_NEEDS_STAFF, $key);
    }

    /**
     * Provisioning PV-45: the daily summary of jobs that wait for staff.
     *
     * @param array<string, string> $parameters
     */
    private function orderJobsWaiting(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $parameters += ['held' => '0', 'unread' => '0', 'flagged' => '0', 'stale_zones' => '0'];
        foreach (['waiting', 'uncertain', 'held', 'unread', 'flagged', 'stale_zones'] as $count) {
            if (preg_match('/^\d{1,9}$/', $parameters[$count] ?? '') !== 1) {
                throw new \InvalidArgumentException('Counts must be whole numbers.');
            }
        }
        $waiting = (int) $parameters['waiting'];
        $held = (int) $parameters['held'];
        $unread = (int) $parameters['unread'];
        $flagged = (int) $parameters['flagged'];
        $staleZones = (int) $parameters['stale_zones'];
        if ($waiting === 0 && $held === 0 && $unread === 0 && $flagged === 0 && $staleZones === 0) {
            throw new \InvalidArgumentException('A summary needs something waiting.');
        }
        $lines = [];
        if ($waiting > 0) {
            $lines[] = sprintf(
                '%d provisioning %s waiting for staff, the oldest since %s.',
                $waiting,
                $waiting === 1 ? 'job is' : 'jobs are',
                self::time($parameters['since'] ?? ''),
            );
            if ($parameters['uncertain'] !== '0') {
                $lines[] = sprintf('%s of them may already have been bought: check the registrar account before acting.', $parameters['uncertain']);
            }
        }
        if ($held > 0) {
            // PV-70: held orders, counted only.
            $lines[] = sprintf('%d paid %s held for review: release or cancel and refund.', $held, $held === 1 ? 'order is' : 'orders are');
        }
        if ($unread > 0) {
            // PV-308: counted only; the registrar connection is the usual cause.
            $lines[] = sprintf(
                '%d %s not been read from %s registrar for three days or more: check the registrar connections in Providers.',
                $unread,
                $unread === 1 ? 'domain has' : 'domains have',
                $unread === 1 ? 'its' : 'their',
            );
        }
        if ($flagged > 0) {
            // PV-354: counted only; the customer sees the warning on their DNS page.
            $lines[] = sprintf('%d DNS %s at a PaxofiCloud name that is not in use.', $flagged, $flagged === 1 ? 'record points' : 'records point');
        }
        if ($staleZones > 0) {
            // PV-354: usually DNS writes are off or the DNS servers are not answering.
            $lines[] = sprintf(
                '%d DNS %s of domains that left us more than 30 days ago could not be removed: check DNS writes and the DNS servers.',
                $staleZones,
                $staleZones === 1 ? 'zone' : 'zones',
            );
        }
        $summary = implode(' ', $lines);
        $link = $this->adminUrl . '/orders';
        $text = <<<TXT
            Hi {$name},

            {$summary}

            Open Orders and tick "Needs attention only":
            {$link}

            {$this->productName}
            TXT;

        [$subject, $heading] = match (true) {
            $waiting > 0 => ['Provisioning jobs waiting for staff: ' . $waiting, 'Provisioning jobs are waiting'],
            $held > 0 => ['Orders held for review: ' . $held, 'Orders are held for review'],
            $unread > 0 => ['Domains not read from their registrar: ' . $unread, 'Domains could not be read'],
            default => ['DNS clean-up needs a look: ' . ($flagged + $staleZones), 'DNS clean-up needs a look'],
        };

        return new EmailMessage($to, $subject, $text, $this->html(
            $heading,
            sprintf('Hi %s,', self::e($name)),
            self::e($summary) . ' Open Orders and tick "Needs attention only".',
            'Open Orders',
            $link,
            'You get this summary once a day while any job waits, any order is held or any domain cannot be read.',
        ), self::ORDER_JOBS_WAITING, $key);
    }

    /**
     * Provisioning PV-55: a registrar's circuit breaker opened. The registrar,
     * the pause and the time; jobs retry by themselves.
     *
     * @param array<string, string> $parameters
     */
    private function registrarUnavailable(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $registrar = self::REGISTRARS[$parameters['registrar'] ?? ''] ?? throw new \InvalidArgumentException('Unknown registrar.');
        if (preg_match('/^[1-9]\d{0,3}$/', $parameters['minutes'] ?? '') !== 1) {
            throw new \InvalidArgumentException('Minutes must be a whole number.');
        }
        $minutes = (int) $parameters['minutes'];
        $pause = sprintf('%d %s', $minutes, $minutes === 1 ? 'minute' : 'minutes');
        $time = self::time($parameters['time'] ?? '');
        $what = sprintf(
            '%s has failed 5 times in a row, so registrations through it are paused for %s (%s). Waiting jobs will try again by themselves and keep their attempts. If it keeps failing, check the registrar\'s status and our account there.',
            $registrar,
            $pause,
            $time,
        );
        $link = $this->adminUrl . '/orders';
        $text = <<<TXT
            Hi {$name},

            {$what}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Registrations paused: ' . $registrar, $text, $this->html(
            'Registrations are paused',
            sprintf('Hi %s,', self::e($name)),
            self::e($what),
            'Open Orders',
            $link,
            'You get this alert at most once a day for each registrar.',
        ), self::REGISTRAR_UNAVAILABLE, $key);
    }

    /**
     * Provisioning PV-319: the first registration of the day moved away from a
     * registrar that is down. Both registrars and the time; nothing about the order.
     *
     * @param array<string, string> $parameters
     */
    private function registrarFailover(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $from = self::REGISTRARS[$parameters['from'] ?? ''] ?? throw new \InvalidArgumentException('Unknown registrar.');
        $toRegistrar = self::REGISTRARS[$parameters['to'] ?? ''] ?? throw new \InvalidArgumentException('Unknown registrar.');
        if ($from === $toRegistrar) {
            throw new \InvalidArgumentException('A failover is between two registrars.');
        }
        $time = self::time($parameters['time'] ?? '');
        $what = sprintf(
            '%s is not answering, so a paid registration was moved to %s (%s), which costs no more than the customer paid. Further moves today are recorded in the audit log without another email. Renewals, transfers and locks still wait for %s.',
            $from,
            $toRegistrar,
            $time,
            $from,
        );
        $link = $this->adminUrl . '/orders';
        $text = <<<TXT
            Hi {$name},

            {$what}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Registrations moved from ' . $from . ' to ' . $toRegistrar, $text, $this->html(
            'Registrations moved to another registrar',
            sprintf('Hi %s,', self::e($name)),
            self::e($what),
            'Open Orders',
            $link,
            'You get this alert at most once a day for each registrar that is down.',
        ), self::REGISTRAR_FAILOVER, $key);
    }

    /**
     * Provisioning PV-306, PV-307: what the daily sync found about one domain.
     * The domain, its registrar and dates only; nothing from the registrar's reply.
     *
     * @param array<string, string> $parameters
     */
    private function domainRegistryAlert(string $template, EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $domain = $parameters['domain'] ?? '';
        if (!DomainNames::isValid($domain)) {
            throw new \InvalidArgumentException('Unreadable domain alert.');
        }
        $registrar = self::REGISTRARS[$parameters['registrar'] ?? ''] ?? throw new \InvalidArgumentException('Unknown registrar.');
        if ($template === self::DOMAIN_NOT_AT_REGISTRAR) {
            $subject = "{$domain} is no longer in our {$registrar} account";
            $what = "The daily check asked {$registrar} about {$domain} twice, at least 12 hours apart, and both times it was not in our account. The customer's Renew and transfer actions now ask them to contact support. Check the domain at {$registrar} before telling the customer anything. If a later check finds it again, this clears by itself.";
        } else {
            $ours = self::day($parameters['ours'] ?? '');
            $theirs = self::day($parameters['registry'] ?? '');
            if ($ours === null || $theirs === null) {
                throw new \InvalidArgumentException('Unreadable expiry dates.');
            }
            $subject = $template === self::DOMAIN_RENEWED_UNPAID ? "Renewed without payment: {$domain}" : "Expiry differs at {$registrar}: {$domain}";
            $what = $template === self::DOMAIN_RENEWED_UNPAID
                ? "{$domain} was renewed at {$registrar}: it expired on {$ours} and now expires on {$theirs}. No paid renewal in PaxofiCloud explains it, so Paxofi may have paid for it. The customer was not charged. Check it at {$registrar}, make sure automatic renewal is off there, and decide with the customer."
                : "{$registrar} says {$domain} expires on {$theirs}; we hold {$ours}. The two daily checks in a row agreed. Nothing was changed: a later date at the registrar is never recorded as a renewal. Check the domain at {$registrar} and correct our record if needed.";
        }
        $link = $this->adminUrl . ($template === self::DOMAIN_RENEWED_UNPAID ? '/existing-domains' : '/orders');
        $text = <<<TXT
            Hi {$name},

            {$what}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html(
            match ($template) {
                self::DOMAIN_NOT_AT_REGISTRAR => 'A domain is not at its registrar',
                self::DOMAIN_RENEWED_UNPAID => 'A domain was renewed without payment',
                default => 'A domain\'s expiry differs at its registrar',
            },
            sprintf('Hi %s,', self::e($name)),
            self::e($what),
            $template === self::DOMAIN_RENEWED_UNPAID ? 'Open Existing domains' : 'Open Orders',
            $link,
            'You get this alert once for each domain and finding.',
        ), $template, $key);
    }

    /** A `Y-m-d` date as shown in emails, or null. */
    private static function day(string $value): ?string
    {
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, new \DateTimeZone('UTC'));

        return $date === false || $date->format('Y-m-d') !== $value ? null : $date->format('j M Y');
    }

    /**
     * OS-11: an operating switch changed. Switch key, registrar, action and time only; never the reason or a person.
     *
     * @param array<string, string> $parameters
     */
    private function operatingSwitchChanged(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $switch = OperatingSwitch::tryFrom($parameters['switch'] ?? '') ?? throw new \InvalidArgumentException('Unknown switch.');
        $scope = $parameters['scope'] ?? '';
        if ($scope !== '' && preg_match('/^[a-z0-9-]{2,20}$/', $scope) !== 1) {
            throw new \InvalidArgumentException('Unknown registrar.');
        }
        $actions = [
            'requested' => ['asked to be turned ON', 'A second person must approve it within 24 hours before it takes effect.'],
            'turned_on' => ['turned ON', 'It was approved by a second person and is now in effect.'],
            'turned_off' => ['turned OFF', 'It took effect at once.'],
            'request_cancelled' => ['request to turn on was withdrawn', 'Nothing changed.'],
        ];
        if ($switch->hasLevels()) {
            // OS-14, OS-16: this switch has a setting, not on or off.
            $level = OrderLevel::tryFrom($parameters['level'] ?? '');
            $setting = $level === null ? '' : $level->label();
            $actions = $level === null
                ? ['request_cancelled' => ['request to change the setting was withdrawn', 'Nothing changed.']]
                : [
                    'requested' => ['asked to be set to ' . $setting, 'A second person must approve it within 24 hours before it takes effect.'],
                    'approved' => ['set to ' . $setting, 'It was approved by a second person and is now in effect.'],
                    'set' => ['set to ' . $setting, 'It took effect at once.'],
                ];
        }
        $action = $parameters['action'] ?? '';
        [$verb, $after] = $actions[$action] ?? throw new \InvalidArgumentException('Unknown action.');
        $what = sprintf('%s%s was %s (%s). %s', $switch->label(), $scope === '' ? '' : ' at ' . (self::REGISTRARS[$scope] ?? $scope), $verb, self::time($parameters['time'] ?? ''), $after);
        if ($action === 'request_cancelled') {
            $what = sprintf('The %s for %s%s (%s). %s', $verb, $switch->label(), $scope === '' ? '' : ' at ' . (self::REGISTRARS[$scope] ?? $scope), self::time($parameters['time'] ?? ''), $after);
        }
        $link = $this->adminUrl . '/switches';
        $text = <<<TXT
            Hi {$name},

            {$what}

            If you did not expect this, check the switch page and the audit log now.

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Operating switch changed: ' . $switch->label(), $text, $this->html(
            'An operating switch changed',
            sprintf('Hi %s,', self::e($name)),
            self::e($what . ' If you did not expect this, check the switch page and the audit log now.'),
            'Open switches',
            $link,
            'Every staff member who can change switches gets this email.',
        ), self::OPERATING_SWITCH_CHANGED, $key);
    }

    /**
     * SS-12: a monitored service has failed 3 or more times in a row. Service key, failure class,
     * HTTP code, count and time only.
     *
     * @param array<string, string> $parameters
     */
    private function serviceDown(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $service = MonitoredService::tryFrom($parameters['service'] ?? '') ?? throw new \InvalidArgumentException('Unknown service.');
        $outcome = match ($parameters['outcome'] ?? '') {
            CallOutcome::ServerError->value => 'the service answered with a server error',
            CallOutcome::NoResponse->value => 'no answer came back (network, DNS, TLS or timeout)',
            CallOutcome::OldData->value => $service === MonitoredService::DnsBackup ? 'the last good backup was more than 26 hours old, or there was none' : 'the server answered with old data, so it no longer receives changes',
            default => throw new \InvalidArgumentException('Unknown failure class.'),
        };
        if (preg_match('/^(0|[1-5]\d\d)$/', $parameters['code'] ?? '') !== 1 || preg_match('/^[1-9]\d{0,5}$/', $parameters['failures'] ?? '') !== 1) {
            throw new \InvalidArgumentException('Code and failures must be whole numbers.');
        }
        if ($parameters['code'] !== '0') {
            $outcome .= sprintf(' (HTTP %s)', $parameters['code']);
        }
        $time = self::time($parameters['time'] ?? '');
        // SS-14: our own servers are checked once a minute, and no provider's status page covers them.
        $advice = match (true) {
            $service === MonitoredService::DnsBackup => '%s needs attention: the last %s checks in a row failed, and on the last one %s (%s). Customers\' domains keep working, but a lost DNS server could not be restored to today\'s records. Check the backup on the DNS primary server.',
            $service->group() === 'dns' => '%s looks down: the last %s checks in a row failed, and on the last one %s (%s). Customers\' domains keep working while at least one of our other DNS servers answers. Look at all three on the Service status page, then check this server at the hosting provider.',
            default => '%s looks down: the last %s calls to it in a row failed, and on the last one %s (%s). Features that use it may fail until it answers again. Check the provider\'s status page, and use Check now on the Service status page to test the connection.',
        };
        $what = sprintf(
            $advice,
            $service->label(),
            $parameters['failures'],
            $outcome,
            $time,
        );
        $link = $this->adminUrl . '/service-status';
        $text = <<<TXT
            Hi {$name},

            {$what}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Service down: ' . $service->label(), $text, $this->html(
            'A service looks down',
            sprintf('Hi %s,', self::e($name)),
            self::e($what),
            'Open Service status',
            $link,
            'You get one alert per outage, at most once every 6 hours for each service, and a note when it answers again.',
        ), self::SERVICE_DOWN, $key);
    }

    /**
     * SS-11: a service we alerted on answers normally again.
     *
     * @param array<string, string> $parameters
     */
    private function serviceRecovered(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $service = MonitoredService::tryFrom($parameters['service'] ?? '') ?? throw new \InvalidArgumentException('Unknown service.');
        $since = self::time($parameters['since'] ?? '');
        $time = self::time($parameters['time'] ?? '');
        $what = sprintf($service === MonitoredService::DnsBackup ? '%s is up to date again (%s). We first saw it out of date at %s.' : '%s is answering again (%s). We first saw it down at %s.', $service->label(), $time, $since);
        $link = $this->adminUrl . '/service-status';
        $text = <<<TXT
            Hi {$name},

            {$what}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Service back up: ' . $service->label(), $text, $this->html(
            'A service is back up',
            sprintf('Hi %s,', self::e($name)),
            self::e($what),
            'Open Service status',
            $link,
            'This follows the down alert you had for this service.',
        ), self::SERVICE_RECOVERED, $key);
    }

    /** Founder bootstrap notice (§6.23): which roles were added, by the operator command, and where to review them. */
    private function staffRolesAdded(EmailAddress $to, string $name, string $roles, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $labels = [];
        foreach (explode(',', $roles) as $role) {
            $labels[] = self::ROLE_LABELS[$role] ?? throw new \InvalidArgumentException('Unknown staff role.');
        }
        $list = implode(', ', $labels);
        $link = $this->adminUrl . '/staff';
        $text = <<<TXT
            Hi {$name},

            The founder set-up command added these roles to your {$this->productName} staff account: {$list}.

            If you did not run it, review staff access now:

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Roles were added to your staff account', $text, $this->html(
            'Roles were added to your staff account',
            sprintf('Hi %s,', self::e($name)),
            sprintf('The founder set-up command added these roles to your %s staff account: %s.', self::e($this->productName), self::e($list)),
            'Review staff',
            $link,
            'If you did not run it, review staff access now.',
        ), self::STAFF_ROLES_ADDED, $key);
    }

    /** §6.18: tells the other staff managers that someone finished enrolment, so a stolen invitation is noticed. */
    private function staffSignInResetNotice(EmailAddress $to, string $name, string $staffName, string $byName, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $link = $this->adminUrl . '/staff';
        $subject = 'A staff member\'s sign-in was reset';
        $lead = "{$byName} reset the {$this->productName} admin sign-in of {$staffName}. They were signed out everywhere and got a link by email to set it up again. Their roles are unchanged.";
        $footer = 'If nobody on your team asked for this, talk to both of them now.';
        $text = "Hi {$name},\n\n{$lead}\n\n{$footer}\n\nReview staff: {$link}\n\n{$this->productName}\n";

        return new EmailMessage($to, $subject, $text, $this->html($subject, sprintf('Hi %s,', self::e($name)), self::e($lead), 'Review staff', $link, $footer), self::STAFF_SIGN_IN_RESET_NOTICE, $key);
    }

    private function staffActivated(EmailAddress $to, string $name, string $staffName, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $link = $this->adminUrl . '/staff';
        $text = <<<TXT
            Hi {$name},

            {$staffName} finished setting up their sign-in and can now sign in to the {$this->productName} admin console.

            If you did not expect this, disable this staff member now:

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'A new staff member can now sign in', $text, $this->html(
            'A new staff member can now sign in',
            sprintf('Hi %s,', self::e($name)),
            sprintf('%s finished setting up their sign-in and can now sign in to the %s admin console.', self::e($staffName), self::e($this->productName)),
            'Review staff',
            $link,
            'If you did not expect this, disable this staff member now.',
        ), self::STAFF_ACTIVATED, $key);
    }

    /**
     * §6.20: the third sign-in step. The email names the device, location and
     * IP signing in and where the code may be typed, so a member being phished
     * through a look-alike page has a chance to notice (R-5). No link.
     *
     * @param array<string, string> $parameters
     */
    private function staffSignInCode(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff sign-in codes cannot be sent.');
        }
        $code = $parameters['code'] ?? '';
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            throw new \InvalidArgumentException('Template parameter "code" is missing or malformed.');
        }
        $host = (string) parse_url($this->adminUrl, PHP_URL_HOST);
        $product = $this->productName;
        $details = [
            'Device' => self::device($parameters['device'] ?? ''),
            'Location' => self::location($parameters['location'] ?? ''),
            'IP address' => self::ip($parameters['ip'] ?? ''),
            'Time' => self::time($parameters['time'] ?? ''),
        ];
        $lines = '';
        foreach ($details as $label => $value) {
            $lines .= "{$label}: {$value}\n";
        }
        $lead = "Someone signed in to the {$product} admin console with your password and authenticator code. Your sign-in code is:";
        $warning = "Only type this code on {$host}. It expires in 10 minutes. If this was not you, do not use the code: someone knows your password and has your authenticator. Tell the security team now.";
        $text = "Hi {$name},\n\n{$lead}\n\n{$code}\n\n{$lines}\n{$warning}\n\n{$product}\n";

        return new EmailMessage($to, "Your {$product} admin sign-in code", $text, $this->html(
            "Your {$product} admin sign-in code",
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            '',
            '',
            $warning,
            $details,
            $code,
        ), self::STAFF_SIGN_IN_CODE, $key);
    }

    /**
     * §6.25: a staff member's sessions were ended, by themselves or by a
     * security administrator. Details describe the device that made the change.
     *
     * @param array<string, string> $parameters
     */
    private function staffSecurityChange(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $change = $parameters['change'] ?? '';
        $lead = (self::STAFF_CHANGES[$change] ?? throw new \InvalidArgumentException('Template parameter "change" is missing or unknown.')) . '.';
        $product = $this->productName;
        $subject = "Admin security settings changed on your {$product} staff account";
        $byManager = $change === 'sessions_ended_by_manager';
        $footer = $byManager
            ? 'Sign in again when you need to. If you did not expect this, contact your security administrator.'
            : 'If you made this change, you do not need to do anything. If you did not, someone may have your password and authenticator: tell the security team now.';
        $details = [
            ($byManager ? 'Done from' : 'Device') => self::device($parameters['device'] ?? ''),
            'Location' => self::location($parameters['location'] ?? ''),
            'IP address' => self::ip($parameters['ip'] ?? ''),
            'Time' => self::time($parameters['time'] ?? ''),
        ];
        $link = $this->adminUrl . '/account';
        $lines = '';
        foreach ($details as $label => $value) {
            $lines .= "{$label}: {$value}\n";
        }
        $text = "Hi {$name},\n\n{$lead}\n\n{$lines}\n{$footer}\n\nReview your sign-in: {$link}\n\n{$product}\n";

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Review your sign-in',
            $link,
            $footer,
            $details,
        ), self::STAFF_SECURITY_CHANGE, $key);
    }

    /** A full name reduced to letters, spaces, apostrophes and hyphens (it came from an invitation form). */
    private static function personName(string $raw): string
    {
        $clean = trim((string) preg_replace("/[^\\p{L}' -]+/u", '', $raw));
        $clean = trim((string) preg_replace('/\\s+/u', ' ', $clean));

        return $clean === '' || mb_strlen($clean) > 100 ? 'A new staff member' : $clean;
    }

    private static function url(string $url, string $name): string
    {
        $url = rtrim($url, '/');
        $parts = parse_url($url);
        $local = is_array($parts) && ($parts['scheme'] ?? '') === 'http' && in_array($parts['host'] ?? '', ['127.0.0.1', 'localhost'], true);
        if (!is_array($parts) || (($parts['scheme'] ?? '') !== 'https' && !$local) || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException($name . ' must be an https URL (http only for localhost).');
        }

        return $url;
    }

    private function passwordReset(EmailAddress $to, string $name, string $token, string $key): EmailMessage
    {
        // T-26: the link is built from APP_URL, never from the request's Host.
        // The token sits in the fragment, so it reaches no server log or Referer (T-25).
        $link = $this->appUrl . '/reset-password#token=' . $token;
        $text = <<<TXT
            Hi {$name},

            Someone asked to reset the password of your {$this->productName} account. To choose a new password, open this link:

            {$link}

            This link works once and expires in 30 minutes. Resetting your password signs you out everywhere. If you use two-step verification, you will still need your authenticator app or a recovery code to sign in.

            If you did not ask for this, ignore this email; your password has not changed.

            {$this->productName}
            TXT;

        return new EmailMessage($to, "Reset your {$this->productName} password", $text, $this->html(
            "Reset your {$this->productName} password",
            sprintf('Hi %s,', self::e($name)),
            sprintf('Someone asked to reset the password of your %s account. To choose a new password, use the button below.', self::e($this->productName)),
            'Choose a new password',
            $link,
            'This link works once and expires in 30 minutes. Resetting your password signs you out everywhere. If you use two-step verification, you will still need your authenticator app or a recovery code to sign in. If you did not ask for this, ignore this email; your password has not changed.',
        ), self::PASSWORD_RESET, $key);
    }

    /**
     * §6.35 (T-77, T-79): support was asked to remove two-step verification. Says when, and carries the
     * cancel link (fragment, POST on a button press). Names no staff member and no ticket.
     *
     * @param array<string, string> $parameters
     */
    private function mfaResetScheduled(EmailAddress $to, string $name, string $token, array $parameters, string $key): EmailMessage
    {
        $link = $this->appUrl . '/cancel-mfa-reset#token=' . $token;
        $when = self::time($parameters['effective_at'] ?? '');
        if ($when === 'Unknown') {
            throw new \InvalidArgumentException('Template parameter "effective_at" is missing or malformed.');
        }
        $text = <<<TXT
            Hi {$name},

            Our support team was asked to turn off two-step verification on your {$this->productName} account, because the authenticator app and the recovery codes were reported lost.

            It will be turned off at the next sign-in with your password after {$when}. Until then nothing changes.

            If you did not ask for this, cancel it now:

            {$link}

            You can also cancel it from the Security page if you can still sign in. Cancelling only keeps your account as it is.

            {$this->productName}
            TXT;

        return new EmailMessage($to, "Two-step verification will be turned off on your {$this->productName} account", $text, $this->html(
            'Two-step verification will be turned off',
            sprintf('Hi %s,', self::e($name)),
            sprintf('Our support team was asked to turn off two-step verification on your %s account, because the authenticator app and the recovery codes were reported lost. It will be turned off at the next sign-in with your password after %s. Until then nothing changes.', self::e($this->productName), self::e($when)),
            'Cancel this',
            $link,
            'If you did not ask for this, cancel it now. You can also cancel it from the Security page if you can still sign in.',
        ), self::MFA_RESET_SCHEDULED, $key);
    }

    private function emailChangeConfirm(EmailAddress $to, string $name, string $token, string $key): EmailMessage
    {
        // T-26, T-73: built from APP_URL; the token sits in the fragment and is consumed by POST.
        $link = $this->appUrl . '/confirm-email-change#token=' . $token;
        $text = <<<TXT
            Hi {$name},

            Someone asked to use this address to sign in to a {$this->productName} account. To confirm, open this link:

            {$link}

            This link works once and expires in 24 hours. Until you confirm, nothing changes.

            If you did not ask for this, ignore this email.

            {$this->productName}
            TXT;

        return new EmailMessage($to, "Confirm your new {$this->productName} email address", $text, $this->html(
            "Confirm your new {$this->productName} email address",
            sprintf('Hi %s,', self::e($name)),
            sprintf('Someone asked to use this address to sign in to a %s account. To confirm, use the button below.', self::e($this->productName)),
            'Confirm this address',
            $link,
            'This link works once and expires in 24 hours. Until you confirm, nothing changes. If you did not ask for this, ignore this email.',
        ), self::EMAIL_CHANGE_CONFIRM, $key);
    }

    /**
     * §6.34: to the OLD address once the change is done, with a 48-hour undo
     * link. The new address appears only masked, checked against a strict shape.
     *
     * @param array<string, string> $parameters
     */
    private function emailChanged(EmailAddress $to, string $name, string $token, array $parameters, string $key): EmailMessage
    {
        $link = $this->appUrl . '/revert-email-change#token=' . $token;
        $masked = $parameters['new_email'] ?? '';
        if (preg_match('/^[a-z0-9*]\*\*\*@[a-z0-9*]\*\*\*\.[a-z0-9-]{1,63}$/D', $masked) !== 1) {
            throw new \InvalidArgumentException('Template parameter "new_email" is missing or not masked.');
        }
        $details = [
            'New address' => $masked,
            'Device' => self::device($parameters['device'] ?? ''),
            'Location' => self::location($parameters['location'] ?? ''),
            'IP address' => self::ip($parameters['ip'] ?? ''),
            'Time' => self::time($parameters['time'] ?? ''),
        ];
        $lines = '';
        foreach ($details as $label => $value) {
            $lines .= "{$label}: {$value}\n";
        }
        $product = $this->productName;
        $lead = "The email address you sign in to {$product} with was changed. From now on, sign-in and security emails go to the new address.";
        $footer = 'If you made this change, you do not need to do anything. If you did not, undo it now: this link works once for 48 hours. Undoing puts this address back, signs out every device and asks you to set a new password.';
        $text = "Hi {$name},\n\n{$lead}\n\n{$lines}\n{$footer}\n\nUndo this change: {$link}\n\n{$product}\n";

        return new EmailMessage($to, "Your {$product} sign-in email was changed", $text, $this->html(
            "Your {$product} sign-in email was changed",
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Undo this change',
            $link,
            $footer,
            $details,
        ), self::EMAIL_CHANGED, $key);
    }

    private function accountExists(EmailAddress $to, string $name, string $key): EmailMessage
    {
        $signIn = $this->appUrl . '/sign-in';
        $reset = $this->appUrl . '/reset-password';
        $text = <<<TXT
            Hi {$name},

            Someone tried to create a {$this->productName} account with this email address, but you already have one.

            Sign in: {$signIn}
            Forgot your password? {$reset}

            If this was not you, you can ignore this email; your account has not changed.

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'You already have an account', $text, $this->html(
            'You already have an account',
            sprintf('Hi %s,', self::e($name)),
            sprintf('Someone tried to create a %s account with this email address, but you already have one.', self::e($this->productName)),
            'Sign in',
            $signIn,
            'If this was not you, you can ignore this email; your account has not changed.',
        ), self::ACCOUNT_EXISTS, $key);
    }

    /** @param array<string, string> $parameters */
    private function securityAlert(EmailAddress $to, string $template, string $name, array $parameters, string $key): EmailMessage
    {
        $product = $this->productName;
        [$subject, $lead, $footer] = match ($template) {
            self::SIGN_IN_ALERT => [
                "You signed in to {$product}",
                "Your {$product} account was just signed in to.",
                'If this was you, you do not need to do anything. If it was not, change your password and turn on two-step verification now.',
            ],
            self::NEW_DEVICE_ALERT => [
                "New device signed in to your {$product} account",
                "Your {$product} account was signed in to from a device or browser we have not seen before.",
                'If this was you, you do not need to do anything. If it was not, someone may know your password: change it and turn on two-step verification now.',
            ],
            self::SIGN_IN_ATTEMPTS_ALERT => [
                "Unsuccessful sign-in attempts on your {$product} account",
                sprintf('There were %s unsuccessful attempts to sign in to your %s account in the last hour. The latest one is below.', self::count($parameters['attempts'] ?? ''), $product),
                'Your account is safe as long as your password is not known. If you do not recognise these attempts, change your password and turn on two-step verification.',
            ],
            default => [
                "Security settings changed on your {$product} account",
                (self::SECURITY_CHANGES[$parameters['change'] ?? ''] ?? throw new \InvalidArgumentException('Template parameter "change" is missing or unknown.')) . '.',
                'If you made this change, you do not need to do anything. If you did not, change your password now and contact support.',
            ],
        };
        $details = [
            'Device' => self::device($parameters['device'] ?? ''),
            'Location' => self::location($parameters['location'] ?? ''),
            'IP address' => self::ip($parameters['ip'] ?? ''),
            'Time' => self::time($parameters['time'] ?? ''),
        ];
        $link = $this->appUrl . '/security';
        $lines = '';
        foreach ($details as $label => $value) {
            $lines .= "{$label}: {$value}\n";
        }
        $text = "Hi {$name},\n\n{$lead}\n\n{$lines}\n{$footer}\n\nReview your security settings: {$link}\n\n{$product}\n";

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Review security settings',
            $link,
            $footer,
            $details,
        ), $template, $key);
    }

    /**
     * PY-12: a payment arrived for an invoice that was no longer unpaid
     * (already paid, expired or cancelled), so it was kept as account credit.
     * Names the amount, the invoice number and our reference; links to the
     * Billing page, where the customer signs in as usual.
     *
     * @param array<string, string> $parameters
     */
    private function paymentCredited(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $amount = self::money($parameters['paid_minor'] ?? '', $parameters['paid_currency'] ?? '');
        $invoice = self::invoiceNumber($parameters['invoice'] ?? '');
        $reference = self::paymentReference($parameters['reference'] ?? '');
        $link = $this->appUrl . '/billing';
        $lead = "We received your payment of {$amount} (reference {$reference}) for invoice {$invoice}, but that invoice had already been paid or closed, so the money was added to your {$this->productName} account credit.";
        $footer = 'Nothing is lost. If you would rather have it refunded, contact our support team and quote the reference above.';
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$footer}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Your payment was added to your account credit', $text, $this->html(
            'Your payment was added to your account credit',
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'View billing',
            $link,
            $footer,
        ), self::PAYMENT_CREDITED, $key);
    }

    /**
     * PY-8: the gateway collected a different amount or currency than the
     * invoice asked for, so the invoice is still unpaid. Billing follows up.
     *
     * @param array<string, string> $parameters
     */
    private function paymentAmountMismatch(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $paid = self::money($parameters['paid_minor'] ?? '', $parameters['paid_currency'] ?? '');
        $expected = self::money($parameters['expected_minor'] ?? '', $parameters['expected_currency'] ?? '');
        $invoice = self::paidNumber($parameters['invoice'] ?? '');
        $topUp = str_starts_with($invoice, 'PXT-');
        $reference = self::paymentReference($parameters['reference'] ?? '');
        $link = $this->appUrl . '/billing';
        $lead = $topUp
            ? "We received a payment of {$paid} (reference {$reference}) to top up your account ({$invoice}), but it should have been {$expected}, so we have not added it to your credit yet."
            : "We received a payment of {$paid} (reference {$reference}) for invoice {$invoice}, but the invoice is for {$expected}, so we could not mark it as paid.";
        $footer = 'Your money is safe. Our billing team will contact you to apply or refund it; you can also contact support and quote the reference above.';
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$footer}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'We need to check a payment', $text, $this->html(
            'We need to check a payment',
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'View billing',
            $link,
            $footer,
        ), self::PAYMENT_AMOUNT_MISMATCH, $key);
    }

    /**
     * PY-12, PT-26: tells Billing (or the staff managers when nobody holds
     * Billing) about a credited or mismatched payment. Fixed codes, the
     * invoice number, our reference and amounts only; no customer details.
     *
     * @param array<string, string> $parameters
     */
    private function billingPaymentReview(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $invoice = self::paidNumber($parameters['invoice'] ?? '');
        $topUp = str_starts_with($invoice, 'PXT-');
        $what = match ($parameters['kind'] ?? '') {
            'credited' => 'was credited to the customer\'s account because the invoice was no longer unpaid (already paid, expired or cancelled). The customer was told they can ask for a refund.',
            'mismatch' => $topUp
                ? 'to top up did not match the amount or currency asked for, so no credit was added and the money is in unallocated receipts. Contact the customer to apply or refund it.'
                : 'did not match the invoice amount or currency, so the invoice is still unpaid and the money is in unallocated receipts. Contact the customer to apply or refund it.',
            // PS-1: the gateway gave no answer, so nothing is known about the money.
            'unanswered' => 'could not be confirmed: the gateway has given no answer we can use so far. The payment stays open and we ask again once a day for 7 days. If the customer says they paid, look the reference up in the gateway dashboard.',
            'unanswered_closed' => 'was closed without an answer: the gateway gave none we can use in 7 more days of checks. Look the reference up in the gateway dashboard. If it was paid there, contact the customer and refund it there.',
            default => throw new \InvalidArgumentException('Unknown payment review kind.'),
        };
        $gateway = Gateway::tryFrom($parameters['gateway'] ?? '')?->label() ?? throw new \InvalidArgumentException('Unknown gateway.');
        $paid = self::money($parameters['paid_minor'] ?? '', $parameters['paid_currency'] ?? '');
        $expected = self::money($parameters['expected_minor'] ?? '', $parameters['expected_currency'] ?? '');
        $reference = self::paymentReference($parameters['reference'] ?? '');
        $link = $this->adminUrl . '/audit-log';
        $subject = $topUp ? 'Top-up' : 'Invoice';
        $lead = "A {$gateway} payment {$what}";
        $received = str_starts_with($parameters['kind'], 'unanswered') ? 'not known' : $paid;
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$subject}: {$invoice}
            Reference: {$reference}
            Received: {$received}
            {$subject} amount: {$expected}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Payment needs review: ' . $invoice, $text, $this->html(
            'Payment needs review',
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Open the audit log',
            $link,
            'Search the audit log for the reference to see the payment events.',
            [$subject => $invoice, 'Reference' => $reference, 'Received' => $received, $subject . ' amount' => $expected],
        ), self::BILLING_PAYMENT_REVIEW, $key);
    }

    /**
     * TF-8: the receipt for money added to account credit. It says that it is
     * not a tax invoice: tax is on the invoices the credit later pays.
     *
     * @param array<string, string> $parameters
     */
    private function creditAdded(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $currency = $parameters['paid_currency'] ?? '';
        $added = self::money($parameters['credit_minor'] ?? '', $currency);
        $fee = self::money($parameters['fee_minor'] ?? '', $currency);
        $paid = self::money($parameters['paid_minor'] ?? '', $currency);
        $number = self::paidNumber($parameters['invoice'] ?? '');
        $reference = self::paymentReference($parameters['reference'] ?? '');
        $gateway = Gateway::tryFrom($parameters['gateway'] ?? '')?->label() ?? throw new \InvalidArgumentException('Unknown gateway.');
        $link = $this->appUrl . '/billing';
        $rows = ['Receipt' => $number, 'Added to your credit' => $added];
        if (($parameters['fee_minor'] ?? '') !== '0') {
            $rows['Payment processing fee'] = $fee;
        }
        $rows += ['Paid with ' . $gateway => $paid, 'Payment reference' => $reference];
        $lines = implode("\n", array_map(static fn (string $label, string $value): string => $label . ': ' . $value, array_keys($rows), $rows));
        $lead = "We received your payment and added {$added} to your {$this->productName} account credit.";
        $footer = 'This is a payment receipt, not a tax invoice. You get an invoice for each service you pay for with your credit.';
        $text = "Hi {$name},\n\n{$lead}\n\n{$lines}\n\n{$footer}\n\n{$link}\n\n{$this->productName}";

        return new EmailMessage($to, 'Payment receipt: ' . $added . ' added to your credit', $text, $this->html(
            'Your credit was topped up',
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'View billing',
            $link,
            $footer,
            $rows,
        ), self::CREDIT_ADDED, $key);
    }

    /**
     * E-19: a gateway payment settled an invoice in full.
     *
     * @param array<string, string> $parameters invoice, reference, gateway, invoice_minor, fee_minor, paid_minor, paid_currency
     */
    private function paymentReceived(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $currency = $parameters['paid_currency'] ?? '';
        $invoice = self::invoiceNumber($parameters['invoice'] ?? '');
        $paid = self::money($parameters['paid_minor'] ?? '', $currency);
        $gateway = Gateway::tryFrom($parameters['gateway'] ?? '')?->label() ?? throw new \InvalidArgumentException('Unknown gateway.');
        $rows = ['Invoice' => $invoice];
        if (($parameters['fee_minor'] ?? '') !== '0') {
            $rows += ['Invoice total' => self::money($parameters['invoice_minor'] ?? '', $currency), 'Payment processing fee' => self::money($parameters['fee_minor'] ?? '', $currency)];
        }
        $rows += ['Paid with ' . $gateway => $paid, 'Payment reference' => self::paymentReference($parameters['reference'] ?? '')];

        return $this->goodNews($to, $name, self::PAYMENT_RECEIVED, $key, "Payment received for invoice {$invoice}", "Thank you. We received your payment of {$paid}, and invoice {$invoice} is paid in full.", $rows, '/billing', 'View billing', 'You can see and print the invoice on the Billing page.', 'Payment received');
    }

    /**
     * E-19: a domain the customer ordered is registered.
     *
     * @param array<string, string> $parameters domain, expires_at
     */
    private function domainRegistered(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        if (!DomainNames::isValid($domain)) {
            throw new \InvalidArgumentException('Unreadable domain email.');
        }
        $until = self::dayOf($parameters['expires_at'] ?? '');

        return $this->goodNews($to, $name, self::DOMAIN_REGISTERED, $key, "Your domain {$domain} is registered", "Good news: {$domain} is registered and in your {$this->productName} account.", ['Domain' => $domain, 'Registered until' => $until], '/my-domains', 'Go to My domains', 'We remind you by email before it is time to renew. A new domain can take a few hours to work everywhere.');
    }

    /**
     * E-19: a hosting account is active. Never a password, server or user name.
     *
     * @param array<string, string> $parameters domain, plan, paid_until
     */
    private function hostingReady(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $plan = $parameters['plan'] ?? '';
        if (!DomainNames::isValid($domain) || preg_match("/^[\\p{L}\\p{N}][\\p{L}\\p{N} .,&()+'\\/-]{0,59}$/uD", $plan) !== 1) {
            throw new \InvalidArgumentException('Unreadable hosting email.');
        }
        $until = self::dayOf($parameters['paid_until'] ?? '');

        return $this->goodNews($to, $name, self::HOSTING_READY, $key, "Your hosting for {$domain} is ready", "Good news: your {$plan} hosting for {$domain} is ready. Open My hosting to add your website and create mailboxes.", ['Domain' => $domain, 'Plan' => $plan, 'Paid until' => $until], '/my-hosting', 'Go to My hosting', 'You open cPanel from My hosting while you are signed in, so there is no password to keep and we never email one. If your website does not show at the domain yet, My hosting tells you what to set.');
    }

    private static function dayOf(string $time): string
    {
        $at = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $time, new \DateTimeZone('UTC'));
        if ($at === false) {
            throw new \InvalidArgumentException('Unreadable date.');
        }

        return $at->setTimezone(new \DateTimeZone(self::DISPLAY_TIMEZONE))->format('j M Y');
    }

    /** @param array<string, string> $rows */
    private function goodNews(EmailAddress $to, string $name, string $template, string $key, string $subject, string $lead, array $rows, string $path, string $button, string $footer, ?string $title = null): EmailMessage
    {
        $link = $this->appUrl . $path;
        $lines = implode("\n", array_map(static fn (string $label, string $value): string => $label . ': ' . $value, array_keys($rows), $rows));
        $text = "Hi {$name},\n\n{$lead}\n\n{$lines}\n\n{$footer}\n\n{$link}\n\n{$this->productName}";

        return new EmailMessage($to, $subject, $text, $this->html($title ?? $subject, sprintf('Hi %s,', self::e($name)), self::e($lead), $button, $link, $footer, $rows), $template, $key);
    }

    /**
     * THREAT-MODEL-SUPPORT.md SU-6: the reference and what happened, never a word of the ticket.
     *
     * @param array<string, string> $parameters event, reference
     */
    private function supportTicket(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $reference = self::ticketReference($parameters);
        [$subject, $lead] = match ($parameters['event'] ?? '') {
            'received' => ["We received your support ticket {$reference}", 'Thank you for writing to us. We have your ticket and will answer it on your Support page. We email you when we do.'],
            'answered' => ["We answered your support ticket {$reference}", 'There is an answer to your support ticket. Open your Support page to read it and to write back.'],
            'closed' => ["We closed your support ticket {$reference}", 'We closed your support ticket. If you still need help, write in it again and it opens again.'],
            default => throw new \InvalidArgumentException('Unknown support ticket event.'),
        };

        return $this->goodNews($to, $name, self::SUPPORT_TICKET, $key, $subject, $lead, ['Ticket' => $reference], '/support', 'Open support', 'Please write on the Support page; an answer to this email does not reach your ticket. We never ask for your password, card number or a transfer code.');
    }

    /**
     * SU-6 to SU-8, to staff: never a word of the ticket or who wrote it.
     *
     * @param array<string, string> $parameters event, reference, department, priority
     */
    private function supportStaff(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $reference = self::ticketReference($parameters);
        $department = Department::tryFrom($parameters['department'] ?? '') ?? throw new \InvalidArgumentException('Unknown department.');
        $priority = Priority::tryFrom($parameters['priority'] ?? '') ?? throw new \InvalidArgumentException('Unknown priority.');
        [$subject, $lead] = match ($parameters['event'] ?? '') {
            'opened' => ["New support ticket {$reference}", 'A customer opened a support ticket.'],
            'replied' => ["A customer wrote again in ticket {$reference}", 'A customer wrote again in a support ticket, and it waits for us.'],
            'overdue' => ["Support ticket {$reference} is past its target", 'A support ticket has had no first answer in time. Please answer it now.'],
            default => throw new \InvalidArgumentException('Unknown support ticket event.'),
        };
        $rows = ['Ticket' => $reference, 'Department' => ucfirst($department->value), 'Priority' => ucfirst($priority->value)];
        $lines = implode("\n", array_map(static fn (string $label, string $value): string => $label . ': ' . $value, array_keys($rows), $rows));
        $footer = 'You get this email because you are responsible for the ticket, belong to its department or manage staff.';
        $link = $this->adminUrl . '/support';

        return new EmailMessage(
            $to,
            $subject,
            "Hi {$name},\n\n{$lead}\n\n{$lines}\n\n{$link}\n\n{$footer}\n\n{$this->productName}",
            $this->html($subject, sprintf('Hi %s,', self::e($name)), self::e($lead), 'Open support tickets', $link, $footer, $rows),
            self::SUPPORT_STAFF,
            $key,
        );
    }

    /**
     * THREAT-MODEL-ABUSE-REPORTS.md AB-5: anybody can type this address in a public form, so it holds nothing of what
     * they wrote, not even a name.
     *
     * @param array<string, string> $parameters reference
     */
    private function abuseReceipt(EmailAddress $to, array $parameters, string $key): EmailMessage
    {
        $reference = self::abuseReference($parameters);
        $subject = "We received your abuse report {$reference}";
        $lead = 'Thank you. We have your report, and a person will look into it. We do not always write back, and we cannot always say what we did.';

        return $this->goodNews($to, 'there', self::ABUSE_RECEIPT, $key, $subject, $lead, ['Report' => $reference], '/report-abuse', 'About abuse reports', 'If you did not send a report, somebody typed your address by mistake and you can ignore this email.');
    }

    /**
     * AB-10, AB-11, to staff: never what was reported or who reported it.
     *
     * @param array<string, string> $parameters event, and reference and kind, or number
     */
    private function abuseStaff(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        if (($parameters['event'] ?? '') === 'arrived') {
            $reference = self::abuseReference($parameters);
            $kind = AbuseKind::tryFrom($parameters['kind'] ?? '') ?? throw new \InvalidArgumentException('Unknown kind of report.');
            $subject = "New abuse report {$reference}";
            $lead = 'Somebody reported abuse. Please open the report and take it.';
            $rows = ['Report' => $reference, 'Kind' => $kind->label()];
        } else {
            $number = $parameters['number'] ?? '';
            if (($parameters['event'] ?? '') !== 'missed' || preg_match('/^[1-9][0-9]{0,6}$/D', $number) !== 1) {
                throw new \InvalidArgumentException('Unknown abuse report event.');
            }
            $subject = $number === '1' ? 'An abuse report is past its target' : "{$number} abuse reports are past their target";
            $lead = 'Nobody has taken ' . ($number === '1' ? 'it' : 'them') . ' in time. Please look now.';
            $rows = ['Waiting too long' => $number];
        }
        $lines = implode("\n", array_map(static fn (string $label, string $value): string => $label . ': ' . $value, array_keys($rows), $rows));
        $footer = 'You get this email because you handle abuse reports or manage staff.';
        $link = $this->adminUrl . '/abuse-reports';

        return new EmailMessage(
            $to,
            $subject,
            "Hi {$name},\n\n{$lead}\n\n{$lines}\n\n{$link}\n\n{$footer}\n\n{$this->productName}",
            $this->html($subject, sprintf('Hi %s,', self::e($name)), self::e($lead), 'Open abuse reports', $link, $footer, $rows),
            self::ABUSE_STAFF,
            $key,
        );
    }

    /** @param array<string, string> $parameters */
    private static function abuseReference(array $parameters): string
    {
        $reference = $parameters['reference'] ?? '';

        return preg_match('/^A-[2-9A-Z]{8}$/D', $reference) === 1 ? $reference : throw new \InvalidArgumentException('Unreadable report reference.');
    }

    /** @param array<string, string> $parameters */
    private function reconciliationSerious(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $number = $parameters['number'] ?? '';
        if (preg_match('/^[1-9][0-9]{0,5}$/D', $number) !== 1) {
            throw new \InvalidArgumentException('Malformed number of differences.');
        }
        $what = match (Area::tryFrom($parameters['area'] ?? '')) {
            Area::Payments => 'payments',
            Area::Domains => 'domains',
            Area::Hosting => 'hosting',
            null => throw new \InvalidArgumentException('Unknown area.'),
        };
        $subject = "Our {$what} records need a look";
        $lead = ($number === '1' ? 'The nightly comparison found 1 new serious difference' : "The nightly comparison found {$number} new serious differences")
            . " between our {$what} records and the company we use for them. Nothing was changed. Please look at it today.";
        $footer = 'You get this email because you look after these records or manage staff.';
        $link = $this->adminUrl . '/reconciliation';

        return new EmailMessage(
            $to,
            $subject,
            "Hi {$name},\n\n{$lead}\n\n{$link}\n\n{$footer}\n\n{$this->productName}",
            $this->html($subject, sprintf('Hi %s,', self::e($name)), self::e($lead), 'Open Reconciliation', $link, $footer),
            self::RECONCILIATION_SERIOUS,
            $key,
        );
    }

    /** @param array<string, string> $parameters */
    private static function ticketReference(array $parameters): string
    {
        $reference = $parameters['reference'] ?? '';

        return preg_match('/^S-[2-9A-Z]{8}$/D', $reference) === 1 ? $reference : throw new \InvalidArgumentException('Unreadable ticket reference.');
    }

    /**
     * Payments TF-11: a member of staff put a customer's credit on hold, or
     * lifted the hold. Never the note.
     *
     * @param array<string, string> $parameters event, account, actor_name
     */
    private function billingCreditHold(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $account = $parameters['account'] ?? '';
        if (preg_match('/^[0-9a-f]{32}$/D', $account) !== 1) {
            throw new \InvalidArgumentException('Template parameter "account" is missing or malformed.');
        }
        $actor = trim($parameters['actor_name'] ?? '');
        $actor = $actor === '' ? 'not recorded' : self::personName($actor);
        [$subject, $lead] = match ($parameters['event'] ?? '') {
            'held' => ['A customer\'s credit was put on hold', 'A customer\'s account credit was put on hold. Until another staff member lifts the hold, it cannot be spent, topped up or refunded.'],
            'lifted' => ['A hold on a customer\'s credit was lifted', 'The hold on a customer\'s account credit was lifted. The credit can be spent again, and refunds that were waiting will be paid out.'],
            default => throw new \InvalidArgumentException('Unknown credit hold event.'),
        };
        $link = $this->adminUrl . '/customer-credit';
        $text = "Hi {$name},\n\n{$lead}\n\nAccount: {$account}\nStaff member: {$actor}\n\nThe reason is on the Customer credit page; search for the account above.\n\n{$link}\n\n{$this->productName}";

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Open customer credit',
            $link,
            'You get this email because you hold the Billing role or manage staff.',
            ['Account' => $account, 'Staff member' => $actor],
        ), self::BILLING_CREDIT_HOLD, $key);
    }

    /**
     * MC-10: money paid into a Paxofi bank account was added to the customer's
     * credit, or taken back. The number, amount and day only.
     *
     * @param array<string, string> $parameters event, number, amount_minor, currency, received_on
     */
    private function manualCredit(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $number = self::manualNumber($parameters['number'] ?? '');
        $amount = self::money($parameters['amount_minor'] ?? '', $parameters['currency'] ?? '');
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $parameters['received_on'] ?? '');
        if ($day === false || $day->format('Y-m-d') !== ($parameters['received_on'] ?? '')) {
            throw new \InvalidArgumentException('Template parameter "received_on" is missing or malformed.');
        }
        $received = $day->format('j F Y');
        [$subject, $heading, $lead, $footer] = match ($parameters['event'] ?? '') {
            'added' => [
                'Payment receipt: ' . $amount . ' added to your credit',
                'Your bank payment was added',
                "We found your bank payment of {$amount} from {$received} and added it to your {$this->productName} account credit.",
                'This is a payment receipt, not a tax invoice. You get an invoice for each service you pay for with your credit.',
            ],
            'taken_back' => [
                $amount . ' was taken back from your credit',
                'A bank payment was taken back',
                "We took back {$amount} that we had added to your {$this->productName} account credit for a bank payment from {$received}.",
                'If you did not expect this, reply to this email or open a support ticket and quote the receipt number.',
            ],
            default => throw new \InvalidArgumentException('Unknown manual credit event.'),
        };
        $link = $this->appUrl . '/billing';
        $rows = ['Receipt' => $number, 'Amount' => $amount, 'Paid by bank transfer on' => $received];
        $lines = implode("\n", array_map(static fn (string $label, string $value): string => $label . ': ' . $value, array_keys($rows), $rows));
        $text = "Hi {$name},\n\n{$lead}\n\n{$lines}\n\n{$footer}\n\n{$link}\n\n{$this->productName}";

        return new EmailMessage($to, $subject, $text, $this->html($heading, sprintf('Hi %s,', self::e($name)), self::e($lead), 'View billing', $link, $footer, $rows), self::MANUAL_CREDIT, $key);
    }

    /**
     * MC-10: a step on a manual bank credit, for Billing and the staff
     * managers. Never the sender's name, the bank reference or a note.
     *
     * @param array<string, string> $parameters event, number, account, amount_minor, currency, actor_name
     */
    private function billingManualCredit(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $account = $parameters['account'] ?? '';
        if (preg_match('/^[0-9a-f]{32}$/D', $account) !== 1) {
            throw new \InvalidArgumentException('Template parameter "account" is missing or malformed.');
        }
        $number = self::manualNumber($parameters['number'] ?? '');
        $amount = self::money($parameters['amount_minor'] ?? '', $parameters['currency'] ?? '');
        $actor = trim($parameters['actor_name'] ?? '');
        $actor = $actor === '' ? 'not recorded' : self::personName($actor);
        [$subject, $lead] = match ($parameters['event'] ?? '') {
            'requested' => ["Manual credit {$number} waits for approval", 'A staff member recorded a bank payment as account credit. Another member with refund approval must find it in our own bank statement before it is added.'],
            'approved' => ["Manual credit {$number} was added", 'A bank payment recorded by staff was approved and added to the customer\'s account credit.'],
            'rejected' => ["Manual credit {$number} was rejected", 'A bank payment recorded by staff was rejected. Nothing was added to the customer\'s credit.'],
            'cancelled' => ["Manual credit {$number} was cancelled", 'The staff member who recorded a bank payment cancelled it. Nothing was added to the customer\'s credit.'],
            'reversal_requested' => ["Taking back manual credit {$number} waits for approval", 'A staff member asked to take back a manual credit. Another member with refund approval must approve it.'],
            'reversed' => ["Manual credit {$number} was taken back", 'A manual credit was taken back from the customer\'s account credit.'],
            'reversal_rejected' => ["Taking back manual credit {$number} was rejected", 'A request to take back a manual credit was rejected. The credit stays added.'],
            'reversal_cancelled' => ["Taking back manual credit {$number} was cancelled", 'The staff member who asked to take back a manual credit cancelled it. The credit stays added.'],
            default => throw new \InvalidArgumentException('Unknown manual credit event.'),
        };
        $link = $this->adminUrl . '/customer-credit';
        $rows = ['Number' => $number, 'Amount' => $amount, 'Account' => $account, 'Staff member' => $actor];
        $lines = implode("\n", array_map(static fn (string $label, string $value): string => $label . ': ' . $value, array_keys($rows), $rows));
        $text = "Hi {$name},\n\n{$lead}\n\n{$lines}\n\nThe details are on the Customer credit page.\n\n{$link}\n\n{$this->productName}";

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Open customer credit',
            $link,
            'You get this email because you hold the Billing role or manage staff.',
            $rows,
        ), self::BILLING_MANUAL_CREDIT, $key);
    }

    /**
     * PT-92: an account reached the hourly limit of top-ups. The account ID
     * only, never a name, address or card detail.
     *
     * @param array<string, string> $parameters
     */
    private function billingTopUpLimit(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $account = $parameters['account'] ?? '';
        if (preg_match('/^[0-9a-f]{32}$/D', $account) !== 1) {
            throw new \InvalidArgumentException('Template parameter "account" is missing or malformed.');
        }
        $link = $this->adminUrl . '/audit-log';
        $lead = 'A customer account started as many top-ups of its credit in one hour as we allow, and the next one was refused. This can be a customer having trouble paying, or someone trying stolen cards.';
        $footer = 'Look at the payments of this account in the audit log and in the Paystack or Flutterwave dashboard. You get this at most once a day for an account.';
        $text = "Hi {$name},\n\n{$lead}\n\nAccount: {$account}\n\n{$footer}\n\n{$link}\n\n{$this->productName}";

        return new EmailMessage($to, 'Many top-ups from one account', $text, $this->html(
            'Many top-ups from one account',
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Open the audit log',
            $link,
            $footer,
            ['Account' => $account],
        ), self::BILLING_TOP_UP_LIMIT, $key);
    }

    /**
     * Payments BT-7, BT-9, BT-10: a bank transfer needs Billing. IDs, Paystack's
     * reference and a fixed reason only; never the sender's name, bank or
     * account number, and never an amount.
     *
     * @param array<string, string> $parameters kind, and transfer, reference and reason, or account
     */
    private function billingTransferReview(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $kind = $parameters['kind'] ?? '';
        $link = $this->adminUrl . '/audit-log';
        if ($kind === 'over_limit') {
            $account = $parameters['account'] ?? '';
            if (preg_match('/^[0-9a-f]{32}$/D', $account) !== 1) {
                throw new \InvalidArgumentException('Template parameter "account" is missing or malformed.');
            }
            $subject = 'A bank transfer went past the top-up limits';
            $lead = 'A customer sent more by bank transfer than one top-up or a day\'s top-ups may add, or their credit is now above the limit. The money arrived, so it was added to their credit.';
            $footer = 'Look at the account\'s payments in the audit log and in the Paystack dashboard. You get this at most once a day for an account.';
            $rows = ['Account' => $account];
        } else {
            $transfer = $parameters['transfer'] ?? '';
            $reference = $parameters['reference'] ?? '';
            $reason = $parameters['reason'] ?? '';
            if (preg_match('/^[0-9a-f]{32}$/D', $transfer) !== 1 || preg_match('/^[A-Za-z0-9][A-Za-z0-9._=-]{0,99}$/D', $reference) !== 1 || preg_match('/^[a-z_]{1,32}$/D', $reason) !== 1) {
                throw new \InvalidArgumentException('Template parameters "transfer", "reference" and "reason" are required.');
            }
            [$subject, $lead, $footer] = match ($kind) {
                'unplaced' => [
                    'A bank transfer could not be added to credit',
                    'Paystack confirmed a payment that we could not match to a customer\'s transfer account, so nothing was added to anyone\'s credit. The money is in our Paystack balance.',
                    'Find the payment by its Paystack reference in the Paystack dashboard. If it belongs to a customer, contact them; otherwise return it from the Paystack dashboard.',
                ],
                'unresolved' => [
                    'A bank transfer was never confirmed',
                    'We were told about a bank transfer, but Paystack did not confirm it as a successful transfer within a day, so nothing was added to credit.',
                    'Find the payment by its Paystack reference in the Paystack dashboard and check what happened to it.',
                ],
                default => throw new \InvalidArgumentException('Unknown transfer review kind.'),
            };
            $rows = ['Paystack reference' => $reference, 'Reason' => $reason, 'Transfer ID' => $transfer];
        }
        $lines = implode("\n", array_map(static fn (string $label, string $value): string => $label . ': ' . $value, array_keys($rows), $rows));
        $text = "Hi {$name},\n\n{$lead}\n\n{$lines}\n\n{$footer}\n\n{$link}\n\n{$this->productName}";

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Open the audit log',
            $link,
            $footer,
            $rows,
        ), self::BILLING_TRANSFER_REVIEW, $key);
    }

    /**
     * Payments SC-3: our team cancelled the customer's unpaid order. Only the order and invoice numbers;
     * never the staff reason (PT-76).
     *
     * @param array<string, string> $parameters
     */
    private function orderCancelledByStaff(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $order = $parameters['order'] ?? '';
        if (preg_match('/^PXO-[0-9]{4}-[0-9]{6,12}$/D', $order) !== 1) {
            throw new \InvalidArgumentException('Template parameter "order" is missing or malformed.');
        }
        $invoice = self::invoiceNumber($parameters['invoice'] ?? '');
        $link = $this->appUrl . '/billing';
        $lead = "Our team cancelled your order {$order}. Its invoice {$invoice} is cancelled too, so nothing is owed on it. If a payment for it still reaches us, it is added to your {$this->productName} account credit.";
        $footer = 'If you did not expect this, contact our support team and quote the order number.';
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$footer}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Your order ' . $order . ' was cancelled', $text, $this->html(
            'Your order ' . $order . ' was cancelled',
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'View billing',
            $link,
            $footer,
            ['Order' => $order, 'Invoice' => $invoice],
        ), self::ORDER_CANCELLED_BY_STAFF, $key);
    }

    /**
     * PY-26: the account owner hears that a refund was approved: the amount,
     * the invoice, the credit note when one was issued, and where the money
     * goes. Never the staff member's internal note.
     *
     * @param array<string, string> $parameters
     */
    private function refundApproved(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $amount = self::money($parameters['amount_minor'] ?? '', $parameters['currency'] ?? '');
        $invoice = self::paidNumber($parameters['invoice'] ?? '');
        $what = self::paidFor($invoice);
        $creditNote = $parameters['credit_note'] ?? '';
        $creditNote = $creditNote === '' ? null : self::creditNoteNumber($creditNote);
        $where = match ($parameters['destination'] ?? '') {
            'gateway' => 'It will be paid back to the card or account you paid with. Banks usually take 3 to 15 working days to show it.',
            'credit' => "It has been added to your {$this->productName} account credit.",
            default => throw new \InvalidArgumentException('Unknown refund destination.'),
        };
        $link = $this->appUrl . '/billing';
        $lead = "We have approved a refund of {$amount} for {$what} {$invoice}." . ($creditNote === null ? '' : " Credit note {$creditNote} records it.") . ' ' . $where;
        $footer = "If you did not expect this refund, contact our support team and quote the {$what} number.";
        $details = [ucfirst($what) => $invoice, 'Refund' => $amount];
        if ($creditNote !== null) {
            $details['Credit note'] = $creditNote;
        }
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$footer}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Your refund for ' . $what . ' ' . $invoice, $text, $this->html(
            'Your refund for ' . $what . ' ' . $invoice,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'View billing',
            $link,
            $footer,
            $details,
        ), self::REFUND_APPROVED, $key);
    }

    /**
     * PY-26: Billing and the staff managers hear about every refund request
     * and decision. Fixed codes, the invoice number and amounts only.
     *
     * @param array<string, string> $parameters
     */
    private function billingRefund(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $event = $parameters['event'] ?? '';
        $happened = self::REFUND_EVENTS[$event] ?? throw new \InvalidArgumentException('Unknown refund event.');
        $amount = self::money($parameters['amount_minor'] ?? '', $parameters['currency'] ?? '');
        $invoice = self::paidNumber($parameters['invoice'] ?? '');
        $what = self::paidFor($invoice);
        $label = ucfirst($what);
        $destination = match ($parameters['destination'] ?? '') {
            'gateway' => 'Back to the original payment',
            'credit' => 'Account credit',
            default => throw new \InvalidArgumentException('Unknown refund destination.'),
        };
        $reason = RefundReason::tryFrom($parameters['reason'] ?? '')?->label() ?? throw new \InvalidArgumentException('Unknown refund reason.');
        $actor = trim($parameters['actor_name'] ?? '');
        $actor = $actor === '' ? (str_starts_with($event, 'payout_') ? 'none (the payments worker)'
            : (($parameters['automatic'] ?? '') === '1' ? (($parameters['reason'] ?? '') === RefundReason::PlanChange->value ? 'none (the customer moved to a smaller plan)' : 'none (automatic refund of lines that could not be delivered)') : 'not recorded')) : self::personName($actor);
        $link = $this->adminUrl . '/refunds';
        $lead = "A refund of {$amount} for {$what} {$invoice} {$happened}. Staff member: {$actor}.";
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$label}: {$invoice}
            Amount: {$amount}
            Destination: {$destination}
            Reason: {$reason}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Refund ' . str_replace('_', ' ', $event) . ': ' . $invoice, $text, $this->html(
            'Refund ' . str_replace('_', ' ', $event),
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Open refunds',
            $link,
            'You get this email because you hold the Billing role or manage staff.',
            [$label => $invoice, 'Amount' => $amount, 'Destination' => $destination, 'Reason' => $reason],
        ), self::BILLING_REFUND, $key);
    }

    /**
     * Payments §13 (ER-4): a refund made in a gateway dashboard, outside
     * PaxofiCloud. `kind` is `detected` (looked up on the gateway: amount,
     * status and gateway refund ID) or `unverified` (Flutterwave, which cannot
     * be looked up: no amount). Nothing about the customer but the invoice.
     *
     * @param array<string, string> $parameters
     */
    private function billingExternalRefund(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $gateway = Gateway::tryFrom($parameters['gateway'] ?? '')?->label() ?? throw new \InvalidArgumentException('Unknown gateway.');
        $invoice = self::paidNumber($parameters['invoice'] ?? '');
        $what = self::paidFor($invoice);
        $topUp = $what === 'top-up';
        $link = $this->adminUrl . ($topUp ? '/customer-credit' : '/orders');
        $facts = [ucfirst($what) => $invoice, 'Gateway' => $gateway];
        $title = 'Refund made outside PaxofiCloud';
        $footer = 'You get this email because you hold the Billing role or manage staff. Make refunds in PaxofiCloud, not from the gateway dashboard.';
        switch ($parameters['kind'] ?? '') {
            case 'detected':
                $amount = self::money($parameters['amount_minor'] ?? '', $parameters['currency'] ?? '');
                $status = match ($parameters['status'] ?? '') {
                    'pending' => 'still processing',
                    'completed' => 'completed',
                    'failed' => 'failed',
                    default => throw new \InvalidArgumentException('Unknown refund status.'),
                };
                $refundId = $parameters['gateway_refund_id'] ?? '';
                if (preg_match('/^[1-9][0-9]{0,19}$/D', $refundId) !== 1) {
                    throw new \InvalidArgumentException('Template parameter "gateway_refund_id" is missing or malformed.');
                }
                $lead = "A refund of {$amount} for {$what} {$invoice} was made in the {$gateway} dashboard, outside PaxofiCloud ({$gateway} says it is {$status}). " . ($topUp
                    ? 'The customer can no longer spend that part of their credit. Record it on the Customer credit page, so that the books agree.'
                    : 'The invoice, ledger and credit notes have not changed: record it by hand. It now counts against what can be refunded here.');
                $facts += ['Amount' => $amount, 'Gateway status' => $status, 'Gateway refund ID' => $refundId];
                break;
            case 'unverified':
                $lead = "{$gateway} reported a refund on a payment for {$what} {$invoice} that PaxofiCloud did not make. {$gateway} refunds cannot be looked up automatically: check the {$gateway} dashboard and record it by hand.";
                break;
            case 'reopened':
                // PS-2: one of our own refunds.
                $amount = self::money($parameters['amount_minor'] ?? '', $parameters['currency'] ?? '');
                $title = 'Failed refund was paid';
                $footer = 'You get this email because you hold the Billing role or manage staff.';
                $link = $this->adminUrl . '/refunds';
                $lead = "Our refund of {$amount} for {$what} {$invoice} was recorded as failed, but {$gateway} now says it was paid. The amount is held back again and the refund is being checked and booked. If the customer has already spent it as credit, their credit is overspent: contact them.";
                $facts += ['Amount' => $amount];
                break;
            default:
                throw new \InvalidArgumentException('Unknown outside refund kind.');
        }
        $lines = '';
        foreach ($facts as $label => $value) {
            $lines .= $label . ': ' . $value . "\n";
        }
        $text = "Hi {$name},\n\n{$lead}\n\n{$lines}\n{$link}\n\n{$this->productName}";

        return new EmailMessage($to, $title . ': ' . $invoice, $text, $this->html(
            $title,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            str_ends_with($link, '/refunds') ? 'Open refunds' : ($topUp ? 'Open customer credit' : 'Open orders'),
            $link,
            $footer,
            $facts,
        ), self::BILLING_EXTERNAL_REFUND, $key);
    }

    private static function creditNoteNumber(string $value): string
    {
        if (preg_match('/^CN-[0-9]{4}-[0-9]{6,12}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('Template parameter "credit_note" is missing or malformed.');
        }

        return $value;
    }

    /** Minor units and a currency code in, "NGN 12,500.00" out; anything else is refused. */
    private static function money(string $minor, string $currency): string
    {
        if (preg_match('/^(0|[1-9][0-9]{0,15})$/', $minor) !== 1 || !in_array($currency, ['NGN', 'USD'], true)) {
            throw new \InvalidArgumentException('Template amount is missing or malformed.');
        }
        $units = (int) $minor;

        return $currency . ' ' . number_format(intdiv($units, 100)) . '.' . str_pad((string) ($units % 100), 2, '0', STR_PAD_LEFT);
    }

    private static function invoiceNumber(string $value): string
    {
        if (preg_match('/^PXC-[0-9]{4}-[0-9]{6,12}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('Template parameter "invoice" is missing or malformed.');
        }

        return $value;
    }

    /** What a payment was for: an invoice (PXC) or a top-up of account credit (PXT). */
    private static function manualNumber(string $value): string
    {
        if (preg_match('/^PXM-[0-9]{4}-[0-9]{6,12}$/D', $value) !== 1) {
            throw new \InvalidArgumentException('Template parameter "number" is missing or malformed.');
        }

        return $value;
    }

    private static function paidNumber(string $value): string
    {
        return preg_match('/^PXT-[0-9]{4}-[0-9]{6,12}$/D', $value) === 1 ? $value : self::invoiceNumber($value);
    }

    /** What a payment was for, from its number. */
    private static function paidFor(string $number): string
    {
        return str_starts_with($number, 'PXT-') ? 'top-up' : 'invoice';
    }

    private static function paymentReference(string $value): string
    {
        if (preg_match(PaymentReference::PATTERN, $value) !== 1) {
            throw new \InvalidArgumentException('Template parameter "reference" is missing or malformed.');
        }

        return $value;
    }

    /**
     * The one look of every email (E-20): tables and inline styles only, because mail programs drop the rest.
     * The mark is a picture of ours, the same for everyone; the name beside it is text, so the logo still reads
     * when pictures are blocked.
     *
     * @param array<string, string> $details label => value, escaped here
     */
    private function html(string $title, string $greeting, string $lead, string $button, string $link, string $footer, array $details = [], string $code = ''): string
    {
        $href = self::e($link);
        $action = $button === ''
            ? ''
            : '<table role="presentation" cellpadding="0" cellspacing="0" style="margin:28px 0 0"><tr><td style="background:#0B1F3A;border-radius:8px"><a href="' . $href . '" style="display:inline-block;padding:14px 28px;color:#ffffff;font-size:15px;font-weight:600;text-decoration:none">' . self::e($button) . '</a></td></tr></table>'
                . '<p style="margin:20px 0 0;font-size:12px;line-height:18px;color:#5B677A;word-break:break-all">Or paste this link into your browser:<br>' . $href . '</p>';
        $codeBlock = $code === '' ? '' : '<p style="margin:24px 0 0;padding:20px;background:#F5F8FF;border-radius:10px;font-size:32px;line-height:40px;font-weight:bold;letter-spacing:8px;text-align:center;font-family:Consolas,Menlo,monospace">' . self::e($code) . '</p>';
        $rows = '';
        foreach ($details as $label => $value) {
            $line = $rows === '' ? '' : 'border-top:1px solid #DCE6FF;';
            $rows .= '<tr><td style="' . $line . 'padding:12px 12px 12px 0;color:#5B677A;vertical-align:top;width:42%">' . self::e($label) . '</td><td style="' . $line . 'padding:12px 0;font-weight:600;text-align:right;vertical-align:top;word-break:break-word">' . self::e($value) . '</td></tr>';
        }
        $table = $rows === '' ? '' : '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="margin:24px 0 0;background:#F5F8FF;border-radius:10px;font-size:14px;line-height:20px"><tr><td style="padding:6px 20px"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="font-size:14px;line-height:20px">' . $rows . '</table></td></tr></table>';
        $name = $this->productName === 'PaxofiCloud' ? 'Paxofi<span style="font-weight:500;color:#1F56E0"> Cloud</span>' : self::e($this->productName);
        $mail = static fn (string $label, string $address): string => '<tr><td style="padding:3px 16px 3px 0">' . $label . '</td><td style="padding:3px 0"><a href="mailto:' . $address . '" style="color:#1F56E0;text-decoration:none">' . $address . '</a></td></tr>';

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="color-scheme" content="light"><title>' . self::e($title) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#F3F6FB">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#F3F6FB;font-family:Inter,\'Segoe UI\',Roboto,Arial,sans-serif;color:#0B1F3A"><tr><td align="center" style="padding:24px 12px">'
            . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;text-align:left">'
            // The line of the brand: blue, ending in the teal of the logo.
            . '<tr><td><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td height="6" style="height:6px;line-height:6px;font-size:0;background:#2F6BFF;border-radius:12px 0 0 0">&nbsp;</td><td width="72" height="6" style="width:72px;height:6px;line-height:6px;font-size:0;background:#00BFA6;border-radius:0 12px 0 0">&nbsp;</td></tr></table></td></tr>'
            . '<tr><td style="background:#ffffff;border-radius:0 0 12px 12px;padding:32px 28px 36px">'
            . '<table role="presentation" cellpadding="0" cellspacing="0"><tr><td style="padding-right:10px"><img src="' . self::e($this->logoSite) . '/email/logo-mark.png" width="32" height="32" alt="" style="display:block;border:0"></td><td style="font-size:19px;line-height:32px;font-weight:bold">' . $name . '</td></tr></table>'
            . '<h1 style="margin:32px 0 0;font-size:24px;line-height:32px;font-weight:bold;letter-spacing:-0.3px">' . self::e($title) . '</h1>'
            . '<p style="margin:20px 0 0;font-size:15px;line-height:24px">' . $greeting . '</p><p style="margin:12px 0 0;font-size:15px;line-height:24px;color:#1B2433">' . $lead . '</p>' . $codeBlock . $table
            . $action
            . '<p style="margin:28px 0 0;padding:20px 0 0;border-top:1px solid #E6EBF3;font-size:13px;line-height:20px;color:#5B677A">' . self::e($footer) . '</p>'
            . '</td></tr>'
            . '<tr><td style="padding:24px 28px 8px;font-size:13px;line-height:20px;color:#5B677A">'
            . '<p style="margin:0 0 8px;font-weight:600;color:#0B1F3A">We are here to help</p>'
            . '<table role="presentation" cellpadding="0" cellspacing="0" style="font-size:13px;line-height:20px">'
            . $mail('Support', self::SUPPORT_EMAIL) . $mail('Billing', self::BILLING_EMAIL) . $mail('General', self::GENERAL_EMAIL)
            . '<tr><td style="padding:3px 16px 3px 0">Phone</td><td style="padding:3px 0"><a href="tel:' . str_replace(' ', '', self::PHONE) . '" style="color:#1F56E0;text-decoration:none">' . self::PHONE . '</a></td></tr></table>'
            . '<p style="margin:16px 0 0;font-size:12px;line-height:18px">' . self::COMPANY . '<br>' . self::ADDRESS . '</p>'
            . '</td></tr></table></td></tr></table></body></html>';
    }

    /** E-20: the same contact details at the end of the plain text. */
    private static function signed(EmailMessage $message): EmailMessage
    {
        $contact = "\n\n--\nSupport: " . self::SUPPORT_EMAIL . "\nBilling: " . self::BILLING_EMAIL . "\nGeneral: " . self::GENERAL_EMAIL . "\nPhone: " . self::PHONE . "\n" . self::COMPANY . "\n" . self::ADDRESS;

        return new EmailMessage($message->to, $message->subject, $message->textBody . $contact, $message->htmlBody, $message->tag, $message->idempotencyKey);
    }

    private static function firstName(string $raw): string
    {
        $clean = trim((string) preg_replace("/[^\\p{L}' -]+/u", '', $raw));
        $clean = trim((string) preg_replace('/\s+/u', ' ', $clean));

        return $clean === '' || mb_strlen($clean) > 50 ? 'there' : $clean;
    }

    /** @param array<string, string> $parameters */
    private static function token(array $parameters): string
    {
        $token = $parameters['token'] ?? '';
        if (preg_match('/^[A-Za-z0-9_-]{32,128}$/', $token) !== 1) {
            throw new \InvalidArgumentException('Template parameter "token" is missing or malformed.');
        }

        return $token;
    }

    /** e.g. "Chrome 129 on Windows (desktop)" — see DeviceSummary::label(). */
    private static function device(string $value): string
    {
        return preg_match('/^[A-Za-z0-9 .()\/_-]{1,100}$/', $value) === 1 ? $value : 'Unknown';
    }

    /** e.g. "Ikeja, Lagos, Nigeria"; Cloudflare's own approximation. */
    private static function location(string $value): string
    {
        // A dot followed by a letter looks like a domain; mail clients would turn it into a link (T-53).
        return preg_match("/^[\\p{L}\\p{M}\\p{N} ,.'()-]{1,200}\$/u", $value) === 1 && preg_match('/\\.\\p{L}/u', $value) !== 1
            ? $value . ' (approximate)'
            : 'Unknown';
    }

    /**
     * PV-223: the owner hears before and at a domain's expiry. The name is
     * checked again, the only link is our fixed My domains page, and nothing
     * here can sign anyone in. An unreadable stage, name or date fails.
     *
     * @param array<string, string> $parameters
     */
    private function domainExpiryReminder(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $stage = $parameters['stage'] ?? '';
        $expires = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $parameters['expires_at'] ?? '', new \DateTimeZone('UTC'));
        $grace = $parameters['grace_days'] ?? '';
        if (!DomainNames::isValid($domain) || !ExpiryReminder::isStage($stage) || $expires === false || preg_match('/^[0-9]{1,3}$/', $grace) !== 1) {
            throw new \InvalidArgumentException('Unreadable domain expiry reminder.');
        }
        $date = $expires->setTimezone(new \DateTimeZone(self::DISPLAY_TIMEZONE))->format('j M Y');
        [$subject, $lead] = match ($stage) {
            ExpiryReminder::EXPIRED => [
                "{$domain} has expired",
                "Your domain {$domain} expired on {$date}. It may stop working, and after the grace period of up to {$grace} days it can no longer be renewed in the usual way. Renew it now to keep it.",
            ],
            ExpiryReminder::D1 => ["{$domain} expires tomorrow", "Your domain {$domain} expires on {$date}. Renew it today so your website and email keep working."],
            default => [
                "{$domain} expires on {$date}",
                "Your domain {$domain} expires on {$date}, in about " . ExpiryReminder::STAGES[$stage] . ' days. Renew it before then so your website and email keep working.',
            ],
        };
        $link = $this->appUrl . '/my-domains';
        $footer = "Already renewed? You can ignore this email. We never ask for your password or card details by email; sign in to {$this->productName} yourself to renew.";
        $text = <<<TXT
            Hi {$name},

            {$lead}

            Renew from My domains:

            {$link}

            {$footer}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Go to My domains',
            $link,
            $footer,
            ['Domain' => $domain, 'Expiry date' => $date],
        ), self::DOMAIN_EXPIRY_REMINDER, $key);
    }

    /**
     * PV-241, PV-242, PV-238: what an automatic renewal from account credit
     * did. The domain, order number and amount are checked again; the only
     * link is our fixed My domains page, and nothing here can sign anyone in
     * or take a payment.
     *
     * @param array<string, string> $parameters
     */
    private function domainAutoRenew(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $outcome = $parameters['outcome'] ?? '';
        if (!DomainNames::isValid($domain) || !in_array($outcome, self::AUTO_RENEW_OUTCOMES, true)) {
            throw new \InvalidArgumentException('Unreadable auto-renew email.');
        }
        $details = ['Domain' => $domain];
        if ($outcome === 'renewed') {
            $order = $parameters['order'] ?? '';
            if (preg_match('/^PXO-[0-9]{4}-[0-9]{6,12}$/D', $order) !== 1) {
                throw new \InvalidArgumentException('Template parameter "order" is missing or malformed.');
            }
            $amount = self::money($parameters['amount_minor'] ?? '', $parameters['currency'] ?? '');
            $details += ['Order' => $order, 'Paid from credit' => $amount];
            $subject = "We are renewing {$domain} from your account credit";
            $lead = "Auto-renew is on for {$domain}, so we placed renewal order {$order} for one year and paid {$amount} from your {$this->productName} account credit. My domains shows when the renewal is complete.";
            $footer = "You can turn auto-renew off for this domain on My domains at any time. We never ask for your password or card details by email.";
        } elseif ($outcome === 'insufficient_credit') {
            $subject = "We could not auto-renew {$domain}";
            $lead = "Auto-renew is on for {$domain}, but your {$this->productName} account credit could not cover the renewal, so nothing was charged. Renew it yourself from My domains so your website and email keep working.";
            $footer = "We try again each day while the domain can still be renewed, but we will not email you about this again for this term. We never ask for your password or card details by email; sign in to {$this->productName} yourself to renew.";
        } else {
            $subject = "Auto-renew for {$domain} needs to be turned on again";
            $lead = "The person who turned on auto-renew for {$domain} can no longer make payments for your account, so we did not renew it. An owner, admin or billing member can turn auto-renew on again from My domains, or renew it by hand.";
            $footer = "Nothing was charged. We never ask for your password or card details by email; sign in to {$this->productName} yourself.";
        }
        $link = $this->appUrl . '/my-domains';
        $text = <<<TXT
            Hi {$name},

            {$lead}

            My domains:

            {$link}

            {$footer}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Go to My domains',
            $link,
            $footer,
            $details,
        ), self::DOMAIN_AUTO_RENEW, $key);
    }

    /**
     * HO-49: a renewal invoice and its reminders. The only link is our own
     * Billing page: never a payment link, so a copy that has one is false.
     *
     * @param array<string, string> $parameters
     */
    private function hostingRenewal(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $plan = $parameters['plan'] ?? '';
        $until = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $parameters['paid_until'] ?? '', new \DateTimeZone('UTC'));
        if (!DomainNames::isValid($domain) || $until === false || preg_match("/^[\\p{L}\\p{N}][\\p{L}\\p{N} .,&()+'\\/-]{0,59}$/uD", $plan) !== 1) {
            throw new \InvalidArgumentException('Unreadable hosting renewal email.');
        }
        $invoice = self::invoiceNumber($parameters['invoice'] ?? '');
        $currency = $parameters['currency'] ?? '';
        $total = self::money($parameters['total_minor'] ?? '', $currency);
        $price = self::money($parameters['price_minor'] ?? '', $currency);
        $last = self::money($parameters['last_price_minor'] ?? '', $currency);
        $day = static fn (int $after): string => $until->setTimezone(new \DateTimeZone(self::DISPLAY_TIMEZONE))->modify(sprintf('%+d days', $after))->format('j M Y');
        $extra = self::extraDays($parameters);
        [$end, $suspend, $over] = [$day(0), $day(RenewalReminder::SUSPEND_DAYS + $extra), $day(RenewalReminder::END_DAYS + $extra)];
        $ask = "Pay invoice {$invoice} ({$total}, tax included) from Billing";
        [$subject, $lead] = match ($parameters['stage'] ?? '') {
            RenewalReminder::INVOICE => ["Your hosting for {$domain} renews on {$end}", "The {$plan} hosting for {$domain} is paid until {$end}. {$ask} to keep it running. Paying early loses you nothing: the next period starts when this one ends."],
            RenewalReminder::D7 => ["Your hosting for {$domain} is paid until {$end}", "The {$plan} hosting for {$domain} is paid until {$end}. {$ask} before then to keep it running."],
            RenewalReminder::D1 => ["Your hosting for {$domain} needs to be paid by {$end}", "The {$plan} hosting for {$domain} is paid until {$end}, and the next period is not paid yet. {$ask} to keep it running."],
            RenewalReminder::DUE => ["Your hosting for {$domain} is due now", "The paid period of the {$plan} hosting for {$domain} ends on {$end}. {$ask}. If it is not paid, the hosting is suspended on {$suspend}: the website and mailboxes stop working, and nothing is deleted."],
            RenewalReminder::LATE => ["Your hosting for {$domain} will be suspended on {$suspend}", "The {$plan} hosting for {$domain} was paid until {$end}. {$ask} by {$suspend}. After that it is suspended: the website and mailboxes stop working, and nothing is deleted."],
            RenewalReminder::LAST => ["Last reminder: your hosting for {$domain} ends on {$over}", "The {$plan} hosting for {$domain} was paid until {$end}. {$ask} before {$over} to keep it. On that day the hosting ends and the invoice can no longer be paid."],
            default => throw new \InvalidArgumentException('Unreadable hosting renewal email.'),
        };
        $details = ['Domain' => $domain, 'Plan' => $plan, 'Invoice' => $invoice, 'To pay' => $total, 'Paid until' => $end];
        if ($price !== $last) {
            // HO-45: a different price is said, not left for the customer to notice.
            $lead .= " The price of this period is {$price} before tax; the last one was {$last}.";
            $details += ['Price before tax' => $price, 'Last price before tax' => $last];
        }
        if ($parameters['stage'] === RenewalReminder::INVOICE && ($parameters['from_credit'] ?? '0') === '1') {
            // HO-46: the first try is a week before the period ends.
            $lead .= ' Renewal from account credit is on, so you need not do anything if your credit covers this invoice: we pay it from there on ' . $day(-7) . '.';
        }
        $link = $this->appUrl . '/billing';
        $footer = "Already paid? You can ignore this email. By paying you accept our current Terms of Service. We never send a payment link or bank account details by email; sign in to {$this->productName} yourself and open Billing.";
        $text = <<<TXT
            Hi {$name},

            {$lead}

            Billing:

            {$link}

            {$footer}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Go to Billing',
            $link,
            $footer,
            $details,
        ), self::HOSTING_RENEWAL, $key);
    }

    /**
     * HO-50, HO-52, HO-55, HO-56: hosting was suspended for an unpaid renewal,
     * is back on, is about to end, or has ended.
     *
     * @param array<string, string> $parameters
     */
    private function hostingState(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $plan = $parameters['plan'] ?? '';
        $until = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $parameters['paid_until'] ?? '', new \DateTimeZone('UTC'));
        if (!DomainNames::isValid($domain) || $until === false || preg_match("/^[\\p{L}\\p{N}][\\p{L}\\p{N} .,&()+'\\/-]{0,59}$/uD", $plan) !== 1) {
            throw new \InvalidArgumentException('Unreadable hosting email.');
        }
        $day = static fn (int $after): string => $until->setTimezone(new \DateTimeZone(self::DISPLAY_TIMEZONE))->modify('+' . $after . ' days')->format('j M Y');
        $extra = self::extraDays($parameters);
        [$end, $over] = [$day(0), $day(RenewalReminder::END_DAYS + $extra)];
        $details = ['Domain' => $domain, 'Plan' => $plan];
        [$path, $button] = ['/my-hosting', 'Go to My hosting'];
        $keptUntil = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $parameters['kept_until'] ?? '', new \DateTimeZone('UTC'));
        $keptDay = $keptUntil === false ? null : $keptUntil->setTimezone(new \DateTimeZone(self::DISPLAY_TIMEZONE))->format('j M Y');
        $return = ($parameters['comeback'] ?? '0') === '1' ? 'If you want this hosting back, choose "Get this hosting back" on My hosting before then and pay the invoice.' : 'If you want this hosting back or need a copy of your files, contact our support team before then.';
        // An email queued by the version before this one has no date.
        $kept = $keptDay === null ? 'The files and mailboxes are kept on the server for a short time. If you want this hosting back, contact our support team as soon as you can.'
            : "We keep the files, mailboxes and databases until {$keptDay}. After that we delete them for good. {$return}";
        switch ($parameters['stage'] ?? '') {
            case 'suspended':
                $invoice = self::invoiceNumber($parameters['invoice'] ?? '');
                $total = self::money($parameters['total_minor'] ?? '', $parameters['currency'] ?? '');
                $subject = "Your hosting for {$domain} is suspended";
                $lead = "The {$plan} hosting for {$domain} was paid until {$end} and invoice {$invoice} is still unpaid, so it is suspended. The website and mailboxes do not work now; nothing has been deleted. Pay invoice {$invoice} ({$total}, tax included) from Billing and it comes back by itself, usually within a few minutes. The time it was suspended is added to your next period. If it is not paid before {$over}, the hosting ends.";
                $details += ['Invoice' => $invoice, 'To pay' => $total];
                [$path, $button] = ['/billing', 'Go to Billing'];
                break;
            case 'back':
                $subject = "Your hosting for {$domain} is back on";
                $lead = "The {$plan} hosting for {$domain} is running again: the website and mailboxes work as before. " . (($parameters['overdue'] ?? '0') === '1' ? "It was paid until {$end}, so please check Billing for an unpaid renewal invoice." : "It is paid until {$end}.");
                $details += ['Paid until' => $end];
                break;
            case 'stopped':
                $cause = StopCause::tryFrom($parameters['cause'] ?? '') ?? throw new \InvalidArgumentException('Unreadable hosting email.');
                $subject = "Your hosting for {$domain} is suspended: contact support";
                $lead = "We suspended the {$plan} hosting for {$domain} because {$cause->words()}. The website and mailboxes do not work now; nothing has been deleted. Contact our support team and quote the domain name. If you think this is a mistake, tell us why: a person reviews every case.";
                break;
            case 'more_time':
                $invoice = self::invoiceNumber($parameters['invoice'] ?? '');
                $total = self::money($parameters['total_minor'] ?? '', $parameters['currency'] ?? '');
                $by = $day(RenewalReminder::SUSPEND_DAYS + $extra);
                $subject = "More time to pay for your hosting for {$domain}";
                $lead = "We gave you more time to pay invoice {$invoice} ({$total}, tax included) for the {$plan} hosting for {$domain}. " . (($parameters['runs'] ?? '0') === '1'
                    ? "Pay it before {$by} to keep the hosting running; if it was suspended for this invoice, it comes back by itself, usually within a few minutes. The next period still starts on {$end}, when the last one ended."
                    : "The hosting stays suspended for now. You can pay the invoice until {$over}; after that the hosting ends.");
                $details += ['Invoice' => $invoice, 'To pay' => $total];
                [$path, $button] = ['/billing', 'Go to Billing'];
                break;
            case 'ending':
                $subject = "Your hosting for {$domain} ends on {$end}";
                $lead = "Renewal is turned off for the {$plan} hosting for {$domain}, so it ends on {$end} and nothing more is charged. The website and mailboxes stop working then. Save a copy of anything you need before that day. If you want to keep the hosting, turn renewal on again on My hosting before it ends.";
                $details += ['Ends on' => $end];
                break;
            case 'ended':
                $subject = "Your hosting for {$domain} has ended";
                $lead = "The {$plan} hosting for {$domain} was paid until {$end} and the renewal was not paid within " . (RenewalReminder::END_DAYS + $extra) . " days, so it has ended. The invoice is closed and there is nothing to pay. {$kept}";
                break;
            case 'ended_off':
                $subject = "Your hosting for {$domain} has ended";
                $lead = "The paid period of the {$plan} hosting for {$domain} is over and renewal was turned off, so it has ended. There is nothing to pay. {$kept}";
                break;
            case 'deleting':
                if ($keptDay === null) {
                    throw new \InvalidArgumentException('Unreadable hosting email.');
                }
                $subject = "Last warning: the files of {$domain} will be deleted";
                $lead = "The {$plan} hosting for {$domain} has ended. From {$keptDay} we delete its files, mailboxes and databases for good, and nobody can bring them back after that. {$return} If you no longer need them, you do not have to do anything.";
                $details += ['Kept until' => $keptDay];
                break;
            case 'deleted':
                // HO-91: the one email afterwards.
                $subject = "The files of {$domain} have been deleted";
                $lead = "As we wrote before, we have now deleted the files, mailboxes and databases of the {$plan} hosting for {$domain}, which has ended. There is nothing to pay. " . (($parameters['points_here'] ?? '0') === '1' ? "The DNS records of {$domain} still point to our server: change them where the domain is managed if you use it somewhere else. " : '') . "You can order hosting for {$domain} again at any time.";
                break;
            default:
                throw new \InvalidArgumentException('Unreadable hosting email.');
        }
        $link = $this->appUrl . $path;
        $footer = "We never send a payment link or bank account details by email; sign in to {$this->productName} yourself.";
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$button}:

            {$link}

            {$footer}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html($subject, sprintf('Hi %s,', self::e($name)), self::e($lead), $button, $link, $footer, $details), self::HOSTING_STATE, $key);
    }

    /**
     * How many more days staff gave for this renewal (THREAT-MODEL-HOSTING.md HO-72).
     *
     * @param array<string, string> $parameters
     */
    private static function extraDays(array $parameters): int
    {
        $days = $parameters['extra_days'] ?? '0';
        if (preg_match('/^\d{1,2}$/D', $days) !== 1 || (int) $days > RenewalReminder::MAX_EXTRA_DAYS) {
            throw new \InvalidArgumentException('Unreadable hosting email.');
        }

        return (int) $days;
    }

    /**
     * What came of paying a hosting renewal from account credit (THREAT-MODEL-HOSTING.md HO-46).
     *
     * @param array<string, string> $parameters domain, plan, outcome, invoice, total_minor, currency
     */
    private function hostingCreditRenewal(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $plan = $parameters['plan'] ?? '';
        if (!DomainNames::isValid($domain) || preg_match("/^[\\p{L}\\p{N}][\\p{L}\\p{N} .,&()+'\\/-]{0,59}$/uD", $plan) !== 1) {
            throw new \InvalidArgumentException('Unreadable hosting credit renewal email.');
        }
        $invoice = self::invoiceNumber($parameters['invoice'] ?? '');
        $total = self::money($parameters['total_minor'] ?? '', $parameters['currency'] ?? '');
        [$subject, $lead, $path, $button] = match ($parameters['outcome'] ?? '') {
            'renewed' => ["We renewed your hosting for {$domain} from your account credit", "Renewal from account credit is on for the {$plan} hosting for {$domain}, so we paid invoice {$invoice} ({$total}, tax included) from your {$this->productName} account credit. My hosting shows the new date within a few minutes, and you can turn this off there at any time.", '/my-hosting', 'Go to My hosting'],
            'insufficient_credit' => ["Your account credit does not cover the hosting for {$domain}", "Renewal from account credit is on for the {$plan} hosting for {$domain}, but your credit does not cover invoice {$invoice} ({$total}, tax included), so nothing was charged. Pay it from Billing to keep the hosting running. We try your credit again each day while the invoice can be paid, but we will not email you about this again for this invoice.", '/billing', 'Go to Billing'],
            'consent_lapsed' => ["Your hosting for {$domain} was not renewed from account credit", "The person who turned on renewal from account credit for {$domain} can no longer make payments for your account, so nothing was charged. Pay invoice {$invoice} ({$total}, tax included) from Billing. An owner, admin or billing member can turn renewal from account credit on again on My hosting.", '/billing', 'Go to Billing'],
            default => throw new \InvalidArgumentException('Unreadable hosting credit renewal email.'),
        };
        $link = $this->appUrl . $path;
        $footer = "We never send a payment link or bank account details by email; sign in to {$this->productName} yourself.";
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$button}:

            {$link}

            {$footer}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html($subject, sprintf('Hi %s,', self::e($name)), self::e($lead), $button, $link, $footer, ['Domain' => $domain, 'Plan' => $plan, 'Invoice' => $invoice, 'Total' => $total]), self::HOSTING_CREDIT_RENEWAL, $key);
    }

    /** @param array<string, string> $parameters server, expires_on, days (0 once it has run out) */
    private function hostingTokenExpires(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $server = $parameters['server'] ?? '';
        $expires = $parameters['expires_on'] ?? '';
        $days = $parameters['days'] ?? '';
        if (preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]{0,39}$/uD', $server) !== 1 || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $expires) !== 1 || preg_match('/^\d{1,3}$/D', $days) !== 1) {
            throw new \InvalidArgumentException('Unreadable hosting token alert.');
        }
        $date = (new \DateTimeImmutable($expires))->format('j F Y');
        $over = $days === '0';
        $subject = $over ? "The key of hosting server {$server} has run out" : "The key of hosting server {$server} runs out soon";
        $when = $over ? "ran out on {$date}" : ($days === '1' ? "runs out tomorrow, on {$date}" : "runs out in {$days} days, on {$date}");
        $what = ($parameters['use'] ?? 'all') === 'delete' ? "The API token PaxofiCloud uses to delete ended accounts on hosting server {$server} {$when}. " . ($over ? 'Until it is replaced' : 'After that') . ', no ended account can be deleted there. Nothing else stops. Create a new token in WHM and enter it under API providers, Server providers.' : "The API token PaxofiCloud uses on hosting server {$server} {$when}. " . ($over ? 'Until it is replaced' : 'After that') . ', no hosting account on this server can be created, opened, changed, suspended or brought back. Websites and email keep working. Create a new token in WHM and enter it under API providers, Server providers.';
        $link = $this->adminUrl . '/api-providers/server-providers';
        $text = <<<TXT
            Hi {$name},

            {$what}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html($subject, sprintf('Hi %s,', self::e($name)), self::e($what), 'Open Server providers', $link, 'You get this alert at most once a day for each server.'), self::HOSTING_TOKEN_EXPIRES, $key);
    }

    /** @param array<string, string> $parameters provider, review_on, days (-1 once it has passed); never the key */
    private function credentialReviewDue(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $provider = ProviderConnection::tryFrom($parameters['provider'] ?? '');
        $review = $parameters['review_on'] ?? '';
        $days = $parameters['days'] ?? '';
        if ($provider === null || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $review) !== 1 || preg_match('/^(?:-1|\d{1,3})$/D', $days) !== 1) {
            throw new \InvalidArgumentException('Unreadable credential review alert.');
        }
        $label = preg_replace('/ \([^)]*\)$/D', '', $provider->label()) ?? $provider->label();
        $date = (new \DateTimeImmutable($review))->format('j F Y');
        $subject = $days === '-1' ? "The {$label} key is past its review date" : "Replace the {$label} key by {$date}";
        $when = match ($days) {
            '-1' => "should have been replaced by {$date}",
            '0' => "should be replaced today, {$date}",
            '1' => "should be replaced by tomorrow, {$date}",
            default => "should be replaced within {$days} days, by {$date}",
        };
        $what = "The key PaxofiCloud uses for {$label} {$when}. Create a new key at the provider and enter it under API providers. Once it works, cancel the old key at the provider. If the provider has set an expiry date on the old key, our work with {$label} stops on that day.";
        [$page, $button] = match ($provider->category()) {
            'domains' => ['domain-registrars', 'Open Domain registrars'],
            'payments' => ['payment-gateways', 'Open Payment gateways'],
            default => ['server-providers', 'Open Server providers'],
        };
        $link = $this->adminUrl . '/api-providers/' . $page;
        $text = <<<TXT
            Hi {$name},

            {$what}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html($subject, sprintf('Hi %s,', self::e($name)), self::e($what), $button, $link, 'You get this alert at most once a day for each key.'), self::CREDENTIAL_REVIEW_DUE, $key);
    }

    /**
     * HO-51: counts only, never a customer or a domain.
     *
     * @param array<string, string> $parameters
     */
    private function hostingSuspensionsHeld(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        if ($this->adminUrl === null) {
            throw new \InvalidArgumentException('ADMIN_URL is not configured, so staff alerts cannot be sent.');
        }
        $wanted = $parameters['wanted'] ?? '';
        $running = $parameters['running'] ?? '';
        if (preg_match('/^[1-9]\d{0,6}$/D', $wanted) !== 1 || preg_match('/^\d{1,7}$/D', $running) !== 1) {
            throw new \InvalidArgumentException('Unreadable hosting suspension alert.');
        }
        $time = self::time($parameters['time'] ?? '');
        $what = "{$wanted} of {$running} running hosting services were due to be suspended for non-payment today, which is unusually many ({$time}). None of them was suspended. Check first that payments are being recorded and that the renewal invoices are right. If the list is right, release it on Hosting accounts; otherwise do nothing and tell engineering.";
        $link = $this->adminUrl . '/hosting-accounts';
        $text = <<<TXT
            Hi {$name},

            {$what}

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, 'Hosting suspensions are waiting for your check', $text, $this->html(
            'Hosting suspensions are waiting for your check',
            sprintf('Hi %s,', self::e($name)),
            self::e($what),
            'Open Hosting accounts',
            $link,
            'You get this alert at most once a day.',
        ), self::HOSTING_SUSPENSIONS_HELD, $key);
    }

    /**
     * PV-278: the transfer code, to the account owner only. Built in memory by
     * the mail worker from the sealed outbox payload; never logged or stored.
     *
     * @param array<string, string> $parameters
     */
    private function domainTransferCode(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $code = $parameters['code'] ?? '';
        if (!DomainNames::isValid($domain) || preg_match('/^[\x21-\x7E]{6,64}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('Unreadable transfer code email.');
        }
        $subject = "The transfer code for {$domain}";
        $lead = "Someone in your {$this->productName} account asked for the transfer code (also called the EPP or authorisation code) of {$domain}, so it can be moved to another registrar. Give it only to the registrar you are moving the domain to.";
        $footer = "If you did not expect this, do not share the code: lock the domain again on My domains and change your password. The domain also needs to be unlocked on My domains before it can be transferred. We never ask for this code by email or phone.";
        $link = $this->appUrl . '/my-domains';
        $text = <<<TXT
            Hi {$name},

            {$lead}

            Domain: {$domain}
            Transfer code: {$code}

            {$footer}

            My domains:

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Go to My domains',
            $link,
            $footer,
            ['Domain' => $domain, 'Transfer code' => $code],
        ), self::DOMAIN_TRANSFER_CODE, $key);
    }

    /**
     * PV-281: a transfer out of one of the account's domains started or finished.
     *
     * @param array<string, string> $parameters
     */
    private function domainTransferOut(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $outcome = $parameters['outcome'] ?? '';
        if (!DomainNames::isValid($domain) || !in_array($outcome, ['started', 'left'], true)) {
            throw new \InvalidArgumentException('Unreadable transfer out email.');
        }
        if ($outcome === 'started') {
            $subject = "{$domain} is being transferred to another registrar";
            $lead = "A transfer of {$domain} to another registrar has started. The domain keeps working while the transfer runs, and it usually finishes within 5 days.";
            $footer = "If you did not ask for this, lock the domain on My domains straight away and change your password: a locked domain cannot be transferred.";
        } else {
            $subject = "{$domain} has moved to another registrar";
            // PV-351: our DNS records for the domain are removed once the registry no longer uses our name servers, or after 30 days.
            $lead = "{$domain} has been transferred to another registrar and is no longer managed in your {$this->productName} account. Renewals and changes are now made at the new registrar. If the domain still uses our name servers, move it to the new registrar's name servers within 30 days: after that we remove its DNS records and it stops resolving.";
            $footer = "If you did not ask for this, contact the new registrar and our support straight away.";
        }
        $link = $this->appUrl . '/my-domains';
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$footer}

            My domains:

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Go to My domains',
            $link,
            $footer,
            ['Domain' => $domain],
        ), self::DOMAIN_TRANSFER_OUT, $key);
    }

    /**
     * PV-330: the registrar emails the registrant to confirm their address;
     * we only remind the owner to look for it, name the registrar and the
     * deadline, and never link to anything that stands in for theirs.
     *
     * @param array<string, string> $parameters
     */
    private function domainVerificationReminder(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $stage = $parameters['stage'] ?? '';
        $registrar = self::REGISTRARS[$parameters['registrar'] ?? ''] ?? null;
        $deadline = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $parameters['deadline'] ?? '', new \DateTimeZone('UTC'));
        if (!DomainNames::isValid($domain) || !in_array($stage, ['d1', 'd7'], true) || $registrar === null || $deadline === false) {
            throw new \InvalidArgumentException('Unreadable verification reminder.');
        }
        $date = $deadline->setTimezone(new \DateTimeZone(self::DISPLAY_TIMEZONE))->format('j M Y');
        $subject = $stage === 'd1' ? "Confirm your email address for {$domain}" : "Reminder: confirm your email address for {$domain} by {$date}";
        $lead = "{$registrar}, the registrar for {$domain}, has emailed the domain's contact address asking you to confirm it. This is required by ICANN, the body that oversees domain names. Look for an email from {$registrar} (check your spam folder too) and click its link before {$date}, or the domain will be suspended and your website and email will stop working.";
        $footer = "If you have already confirmed it, you can ignore this email. We never ask for your password by email, and this email has no confirmation link of its own: only the link in {$registrar}'s email counts.";
        $link = $this->appUrl . '/my-domains';
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$footer}

            My domains:

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Go to My domains',
            $link,
            $footer,
            ['Domain' => $domain, 'Registrar' => $registrar, 'Confirm by' => $date],
        ), self::DOMAIN_VERIFICATION_REMINDER, $key);
    }

    /**
     * PV-339: one of the account's domains was put on abuse hold, or the hold
     * was lifted. The category in plain words, never the reporter, the
     * evidence or the staff member's written reason.
     *
     * @param array<string, string> $parameters
     */
    private function domainAbuseHold(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $outcome = $parameters['outcome'] ?? '';
        $category = self::ABUSE_CATEGORIES[$parameters['category'] ?? ''] ?? null;
        if (!DomainNames::isValid($domain) || $category === null || !in_array($outcome, ['placed', 'lifted'], true)) {
            throw new \InvalidArgumentException('Unreadable abuse hold email.');
        }
        if ($outcome === 'placed') {
            $subject = "{$domain} is suspended: contact support";
            $lead = "We received a report that {$domain} is being used for {$category}, and we have suspended it while we look into it. While it is suspended, the domain cannot be unlocked, transferred, or have its name servers or privacy changed. You can still renew it, so it will not expire while we investigate.";
            $footer = "Please contact our support team and quote the domain name. If you believe the report is wrong, tell us why: a person reviews every case.";
        } else {
            $subject = "{$domain} is no longer suspended";
            $lead = "We have finished looking into the report about {$domain} and lifted the suspension. You can manage the domain as usual again.";
            $footer = "If you have questions about this, contact our support team and quote the domain name.";
        }
        $link = $this->appUrl . '/my-domains';
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$footer}

            My domains:

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Go to My domains',
            $link,
            $footer,
            ['Domain' => $domain],
        ), self::DOMAIN_ABUSE_HOLD, $key);
    }

    /**
     * ED-12, ED-18: a domain we already held was put in an account, or taken
     * out of it. The registrar's owner is never told whose account it is.
     *
     * @param array<string, string> $parameters
     */
    private function domainLinked(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        if (!DomainNames::isValid($domain)) {
            throw new \InvalidArgumentException('Unreadable domain link email.');
        }
        // ED-12: only a link by staff is held.
        $until = in_array($parameters['to'] ?? '', ['account', 'registrant'], true) ? self::time($parameters['held_until'] ?? '') : '';
        [$subject, $lead, $footer] = match ($parameters['to'] ?? '') {
            'account' => [
                "{$domain} is now in your {$this->productName} account",
                "Our team has added {$domain}, which you already have with Paxofi, to your account. From now on you see when it expires, renew it and pay for it there, under My domains. Nothing about the domain itself has changed: your website and email keep working as before. Automatic renewal is off until you turn it on. To keep the domain safe, it cannot be unlocked, transferred away or given new contact details until {$until}.",
                'If this domain is not yours, or you did not ask for this, contact our support team straight away and quote the domain name.',
            ],
            'registrant' => [
                "{$domain} was added to a {$this->productName} account",
                "You are getting this because your email address is the owner contact of {$domain}, a domain registered through Paxofi. Our team checked who it belongs to and added it to a {$this->productName} account, where it can be renewed and managed. Nothing about the domain itself has changed.",
                "If you did this or know who did, there is nothing to do. If this was not you, contact our support team before {$until} and quote the domain name: until then the domain cannot be unlocked, transferred away or given new contact details.",
            ],
            'matched' => [
                "{$domain} is now in your {$this->productName} account",
                "You already have {$domain} with Paxofi, and its owner email is the one you confirmed, so we have added it to your account. From now on you see when it expires, renew it and pay for it there, under My domains. Nothing about the domain itself has changed: your website and email keep working as before. Automatic renewal is off until you turn it on.",
                'If this domain is not yours, contact our support team and quote the domain name.',
            ],
            'claimed' => [
                "{$domain} is now in your {$this->productName} account",
                "You entered the code we sent to the owner of {$domain}, so we have added it to your account. From now on you see when it expires, renew it and pay for it there, under My domains. Nothing about the domain itself has changed: your website and email keep working as before. Automatic renewal is off until you turn it on.",
                'If you did not ask for this, contact our support team straight away and quote the domain name.',
            ],
            'claimed_registrant' => [
                "{$domain} was added to a {$this->productName} account",
                "You are getting this because your email address is the owner contact of {$domain}, a domain registered through Paxofi. Someone entered the code we sent to this address, so we added the domain to their {$this->productName} account, where it can be renewed and managed. Nothing about the domain itself has changed.",
                'If you gave them the code, there is nothing to do. If this was not you, contact our support team straight away and quote the domain name.',
            ],
            'removed' => [
                "{$domain} was removed from your {$this->productName} account",
                "Our team has taken {$domain} out of your account. Nothing about the domain itself has changed: your website and email keep working as before.",
                'If you think this is a mistake, contact our support team and quote the domain name.',
            ],
            default => throw new \InvalidArgumentException('Unreadable domain link email.'),
        };
        $link = $this->appUrl . '/my-domains';
        $text = <<<TXT
            Hi {$name},

            {$lead}

            {$footer}

            {$this->productName}:

            {$link}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            'Go to ' . $this->productName,
            $link,
            $footer,
            ['Domain' => $domain],
        ), self::DOMAIN_LINKED, $key);
    }

    /**
     * PV-388: to the domain's owner contact, before and after a change. Says
     * nothing about who asked, the account or the details.
     *
     * @param array<string, string> $parameters
     */
    private function domainContactNotice(EmailAddress $to, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $why = match ($parameters['to'] ?? '') {
            'current' => 'your email address is the owner contact of',
            'new' => 'your email address was given as the new owner contact of',
            default => throw new \InvalidArgumentException('Unreadable domain contact email.'),
        };
        if (!DomainNames::isValid($domain)) {
            throw new \InvalidArgumentException('Unreadable domain contact email.');
        }
        $subject = "A change of owner contact for {$domain}";
        $lead = "You are getting this because {$why} {$domain}, a domain managed with {$this->productName}. A change of the domain's owner contact details was asked for.";
        $footer = 'If you expected this, there is nothing to do. If you did not, contact our support team straight away and quote the domain name.';
        $text = <<<TXT
            Hi there,

            {$lead}

            {$footer}

            {$this->productName}:

            {$this->appUrl}

            {$this->productName}
            TXT;

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            'Hi there,',
            self::e($lead),
            'Go to ' . $this->productName,
            $this->appUrl,
            $footer,
            ['Domain' => $domain],
        ), self::DOMAIN_CONTACT_NOTICE, $key);
    }

    /**
     * ED-10: the code goes to the owner's address, never to the customer who asked, and does not say who that is.
     *
     * @param array<string, string> $parameters domain, code
     */
    private function domainClaimCode(EmailAddress $to, string $name, array $parameters, string $key): EmailMessage
    {
        $domain = $parameters['domain'] ?? '';
        $code = $parameters['code'] ?? '';
        if (!DomainNames::isValid($domain) || preg_match('/^\d{6}$/D', $code) !== 1) {
            throw new \InvalidArgumentException('Unreadable domain claim email.');
        }
        $subject = "Your code to add {$domain} to {$this->productName}";
        $lead = "Someone asked to add {$domain}, which is registered through Paxofi, to their {$this->productName} account. You are getting this because your email address is the owner contact of that domain. If it was you, type this code on the page where you asked:";
        $warning = 'The code works for 15 minutes. Whoever types it can manage the domain, so never give it to anyone you do not trust with it; our team never asks for it. If this was not you, ignore this email and nothing happens.';
        $text = "Hi {$name},\n\n{$lead}\n\n{$code}\n\n{$warning}\n\n{$this->productName}\n";

        return new EmailMessage($to, $subject, $text, $this->html(
            $subject,
            sprintf('Hi %s,', self::e($name)),
            self::e($lead),
            '',
            '',
            $warning,
            ['Domain' => $domain],
            $code,
        ), self::DOMAIN_CLAIM_CODE, $key);
    }

    private static function ip(string $value): string
    {
        return filter_var($value, FILTER_VALIDATE_IP) !== false ? $value : 'Unknown';
    }

    /** ISO 8601 UTC in, Nigerian time out: "18 Oct 2026, 09:43 WAT". */
    private static function time(string $value): string
    {
        $time = \DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z', $value, new \DateTimeZone('UTC'));
        if ($time === false) {
            return 'Unknown';
        }

        return $time->setTimezone(new \DateTimeZone(self::DISPLAY_TIMEZONE))->format('j M Y, H:i') . ' WAT';
    }

    private static function count(string $value): string
    {
        return preg_match('/^[1-9][0-9]{0,5}$/', $value) === 1 ? $value : 'several';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }
}
