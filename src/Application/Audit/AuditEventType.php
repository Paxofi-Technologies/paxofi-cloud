<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Audit;

/** The audited security events (threat model §6.14). Names are stable: reports and alerts key on them. */
final class AuditEventType
{
    public const string REGISTERED = 'identity.registered';
    public const string REGISTRATION_REPEATED = 'identity.registration_repeated';
    public const string REGISTRATION_EXISTING_ACCOUNT = 'identity.registration_existing_account';
    public const string EMAIL_VERIFIED = 'identity.email_verified';
    public const string VERIFICATION_RESENT = 'identity.verification_resent';
    // Password reset (IAM-012, threat model §6.5): who and where; never the link or the password.
    public const string PASSWORD_RESET_REQUESTED = 'identity.password_reset_requested';
    public const string PASSWORD_RESET = 'identity.password_reset';
    // Email change (IAM-015, threat model §6.34): who and where; never a link, a password or an address.
    public const string EMAIL_CHANGE_REQUESTED = 'identity.email_change_requested';
    public const string EMAIL_CHANGED = 'identity.email_changed';
    public const string EMAIL_CHANGE_REVERTED = 'identity.email_change_reverted';
    // Support-led two-step recovery (IAM-013, threat model §6.35): the actor, the checks and the reference; never a link.
    // T-81: a request by one member of staff (no subject: the customer is not told yet), then
    // `scheduled` when a different member approves it, which is when the customer is told.
    public const string MFA_RESET_REQUESTED = 'identity.mfa_reset_requested';
    public const string MFA_RESET_SCHEDULED = 'identity.mfa_reset_scheduled';
    public const string MFA_RESET_REFUSED = 'identity.mfa_reset_refused';
    public const string MFA_RESET_CANCELLED = 'identity.mfa_reset_cancelled';
    public const string MFA_RESET_COMPLETED = 'identity.mfa_reset_completed';
    public const string SIGN_IN_SUCCEEDED = 'auth.sign_in.succeeded';
    public const string SIGN_IN_FAILED = 'auth.sign_in.failed';
    public const string SIGN_IN_MFA_REQUIRED = 'auth.sign_in.mfa_required';
    public const string SIGN_IN_MANY_FAILURES = 'auth.sign_in.many_failures';
    public const string SIGN_IN_NEW_DEVICE = 'auth.sign_in.new_device';
    public const string MFA_SUCCEEDED = 'auth.mfa.succeeded';
    public const string MFA_FAILED = 'auth.mfa.failed';
    public const string MFA_LOCKED = 'auth.mfa.locked';
    public const string SIGNED_OUT = 'auth.signed_out';
    public const string SESSION_REVOKED = 'auth.session.revoked';
    public const string SESSIONS_REVOKED_OTHERS = 'auth.sessions.revoked_others';
    public const string MFA_ENABLED = 'mfa.enabled';
    public const string MFA_DISABLED = 'mfa.disabled';
    public const string RECOVERY_CODES_REGENERATED = 'mfa.recovery_codes_regenerated';
    public const string MFA_CHANGE_REFUSED = 'mfa.change_refused';
    public const string STAFF_PERMISSION_DENIED = 'staff.permission_denied';
    public const string STAFF_ROLE_GRANTED = 'staff.role.granted';
    public const string STAFF_ROLE_REQUESTED = 'staff.role.requested';
    public const string STAFF_ROLE_APPROVED = 'staff.role.approved';
    public const string STAFF_ROLE_REVOKED = 'staff.role.revoked';
    public const string STAFF_ROLE_CHANGE_REFUSED = 'staff.role.change_refused';
    public const string STAFF_INVITED = 'staff.invited';
    public const string STAFF_BOOTSTRAP_INVITED = 'staff.bootstrap_invited';
    public const string STAFF_INVITATION_REFUSED = 'staff.invitation_refused';
    // §6.26, T-59: a fresh link to the stored address; actor and subject only, never the token.
    public const string STAFF_INVITATION_RESENT = 'staff.invitation_resent';
    // §6.27, T-60: links deleted, grants revoked, member disabled; actor and subject only.
    public const string STAFF_INVITATION_CANCELLED = 'staff.invitation_cancelled';
    public const string STAFF_PASSKEY_REGISTERED = 'staff.passkey.registered';
    public const string STAFF_PASSKEY_REJECTED = 'staff.passkey.rejected';
    public const string STAFF_ACTIVATED = 'staff.activated';
    public const string STAFF_SIGNED_IN = 'staff.signed_in';
    public const string STAFF_SIGN_IN_FAILED = 'staff.sign_in.failed';
    public const string STAFF_PASSKEY_CLONE_SUSPECTED = 'staff.passkey.clone_suspected';
    /** §6.29: a passkey confirmed a step-up; a step-up token was issued. */
    public const string STAFF_PASSKEY_STEP_UP = 'staff.passkey.step_up';
    /** §6.30: an operator reset a member's sign-in, or refused to. */
    public const string STAFF_SIGN_IN_RESET = 'staff.sign_in_reset';
    public const string STAFF_SIGN_IN_RESET_REFUSED = 'staff.sign_in_reset_refused';
    public const string STAFF_PASSKEY_STEP_UP_FAILED = 'staff.passkey.step_up_failed';
    public const string STAFF_SIGNED_OUT = 'staff.signed_out';
    public const string STAFF_PASSWORD_ACCEPTED = 'staff.sign_in.password_accepted';
    public const string STAFF_CODE_ACCEPTED = 'staff.sign_in.code_accepted';
    public const string STAFF_EMAIL_CODE_SENT = 'staff.sign_in.email_code_sent';
    public const string STAFF_SIGN_IN_SET_UP = 'staff.sign_in.set_up';
    public const string STAFF_SIGN_IN_SETUP_REFUSED = 'staff.sign_in.setup_refused';
    // §6.28, T-61/T-62: subject, fixed codes and counts only, never a code.
    public const string STAFF_RECOVERY_CODE_USED = 'staff.recovery_code_used';
    public const string STAFF_RECOVERY_CODES_REGENERATED = 'staff.recovery_codes_regenerated';
    public const string STAFF_RECOVERY_CODES_REFUSED = 'staff.recovery_codes_refused';
    // Provider connections (threat model PC-7): IDs and fixed codes only, never a value.
    public const string PROVIDER_CREDENTIAL_SUBMITTED = 'provider_credential.submitted';
    public const string PROVIDER_CREDENTIAL_REFUSED = 'provider_credential.refused';
    public const string PROVIDER_CREDENTIAL_STORED = 'provider_credential.stored';
    public const string PROVIDER_CREDENTIAL_REJECTED = 'provider_credential.rejected';
    public const string REGISTRAR_WRITE_REFUSED = 'registrar.write_refused';
    /** Domain management: a DNS server write refused because DNS writes are off (ADR-003 rule 10). */
    public const string DNS_WRITE_REFUSED = 'dns.write_refused';
    // Operating switches (THREAT-MODEL-OPERATING-SWITCHES.md OS-11): the switch, its scope and the staff ids; never the reason text.
    public const string OPERATING_SWITCH_REQUESTED = 'operations.switch_requested';
    public const string OPERATING_SWITCH_ON = 'operations.switch_on';
    public const string OPERATING_SWITCH_OFF = 'operations.switch_off';
    public const string OPERATING_SWITCH_SET = 'operations.switch_set';
    public const string OPERATING_SWITCH_REQUEST_CANCELLED = 'operations.switch_request_cancelled';
    public const string OPERATING_SWITCH_REQUEST_EXPIRED = 'operations.switch_request_expired';
    public const string OPERATING_SWITCH_REFUSED = 'operations.switch_refused';
    public const string HOSTING_TEST_CUSTOMERS_CHANGED = 'hosting.test_customers_changed';
    public const string PROVIDER_PRICES_SYNCED = 'provider_prices.synced';
    public const string PROVIDER_PRICES_QUARANTINED = 'provider_prices.quarantined';
    public const string PROVIDER_PRICES_SYNC_FAILED = 'provider_prices.sync_failed';
    public const string PROVIDER_PRICES_SYNC_REQUESTED = 'provider_prices.sync_requested';
    public const string PROVIDER_PRICES_SYNC_REQUEST_REFUSED = 'provider_prices.sync_request_refused';
    public const string PROVIDER_PRICES_CHECKED = 'provider_prices.checked';
    public const string DOMAIN_EXTENSION_CHANGED = 'domain_pricing.extension_changed';
    public const string DOMAIN_PRICING_CHANGED = 'domain_pricing.settings_changed';
    public const string DOMAIN_PRICING_CHANGE_REFUSED = 'domain_pricing.settings_change_refused';
    public const string PROVIDER_PRICES_CHECK_FAILED = 'provider_prices.check_failed';
    public const string AUDIT_VIEWED = 'audit.viewed';
    public const string STAFF_SESSION_REVOKED = 'staff.session.revoked';
    public const string STAFF_SESSIONS_REVOKED_OTHERS = 'staff.sessions.revoked_others';
    public const string STAFF_SESSIONS_ENDED = 'staff.sessions.ended';
    public const string STAFF_SESSION_CHANGE_REFUSED = 'staff.session_change.refused';
    public const string BILLING_DETAILS_SAVED = 'billing.details_saved';
    public const string ORDER_PLACED = 'order.placed';
    public const string ORDER_EXPIRED = 'order.expired';
    public const string ORDER_CANCELLED = 'order.cancelled';
    public const string ORDER_CANCEL_REFUSED = 'order.cancel_refused';
    // Provisioning PV-3: a paid order placed with the fraud flag is held instead of fulfilled.
    public const string ORDER_FRAUD_HOLD = 'order.fraud_hold';
    // Provisioning PV-64: staff released a held order for delivery, and every refusal of one.
    public const string ORDER_FRAUD_RELEASED = 'order.fraud_released';
    public const string ORDER_FRAUD_RELEASE_REFUSED = 'order.fraud_release_refused';
    // Provisioning PV-19 (DX-7): a registration held because the registrar's cost is above the price paid, or unknown.
    public const string PROVISIONING_LOSS_HOLD = 'provisioning.loss_hold';
    // Provisioning PV-73: a registration held because the registrar marked the name premium just before buying.
    public const string PROVISIONING_PREMIUM_HOLD = 'provisioning.premium_hold';
    // Provisioning PV-31: a staff action on a job that needs staff, and every refusal of one.
    public const string PROVISIONING_JOB_ACTION = 'provisioning.job_action';
    public const string PROVISIONING_JOB_ACTION_REFUSED = 'provisioning.job_action_refused';
    // Provisioning PV-108 (2): staff switched a line to WHOIS privacy before registration. Refusals are job_action_refused.
    public const string PROVISIONING_LINE_MADE_PRIVATE = 'provisioning.line_made_private';
    /** PV-39: an order with undelivered lines was compensated (or sent to staff). */
    public const string PROVISIONING_COMPENSATED = 'provisioning.compensated';
    /** PV-47: staff were told that an order needs them, or got the daily summary of waiting jobs. */
    public const string PROVISIONING_STAFF_ALERT = 'provisioning.staff_alert';
    /** PV-55: a registrar's circuit breaker opened; calls to it are paused. */
    public const string PROVISIONING_CIRCUIT_OPENED = 'provisioning.circuit_opened';
    /** PV-319: a paid registration moved to another registrar because its own was down. */
    public const string PROVISIONING_REGISTRAR_FAILOVER = 'provisioning.registrar_failover';
    /** PV-310: the daily sync marked a domain gone at its registrar, saw it again, or found a different expiry there. */
    public const string EXISTING_DOMAINS_SYNC_REQUESTED = 'existing_domains.sync_requested';
    public const string EXISTING_DOMAINS_SYNCED = 'existing_domains.synced';
    public const string EXISTING_DOMAIN_HIDDEN = 'existing_domains.hidden';
    public const string EXISTING_DOMAIN_SHOWN = 'existing_domains.shown';
    public const string EXISTING_DOMAIN_CHECK_REQUESTED = 'existing_domains.check_requested';
    public const string EXISTING_DOMAIN_CUSTOMER_SEARCHED = 'existing_domains.customer_searched';
    public const string EXISTING_DOMAIN_PROPOSED = 'existing_domains.proposed';
    public const string EXISTING_DOMAIN_APPROVED = 'existing_domains.approved';
    public const string EXISTING_DOMAIN_DECLINED = 'existing_domains.declined';
    public const string EXISTING_DOMAIN_LINKED = 'existing_domains.linked';
    public const string EXISTING_DOMAIN_LINK_FAILED = 'existing_domains.link_failed';
    public const string EXISTING_DOMAIN_UNLINKED = 'existing_domains.unlinked';
    /** ED-8: linked by the owner's confirmed email. */
    public const string EXISTING_DOMAIN_MATCHED = 'existing_domains.matched';
    public const string EXISTING_DOMAIN_CLAIM_REQUESTED = 'existing_domains.claim_requested';
    public const string EXISTING_DOMAIN_CLAIM_CODE_SENT = 'existing_domains.claim_code_sent';
    public const string EXISTING_DOMAIN_CLAIM_CONFIRMED = 'existing_domains.claim_confirmed';
    public const string EXISTING_DOMAIN_CLAIM_REFUSED = 'existing_domains.claim_refused';
    /** ED-10: linked after the code. */
    public const string EXISTING_DOMAIN_CLAIMED = 'existing_domains.claimed';
    public const string EXISTING_DOMAIN_SHARED_EMAILS_CHANGED = 'existing_domains.shared_emails_changed';
    public const string REGISTRAR_RENEWAL_CHANGED = 'registrar_renewal.changed';
    public const string REGISTRAR_RENEWAL_OFF_REQUESTED = 'registrar_renewal.off_requested';
    public const string REGISTRAR_RENEWAL_TURNED_OFF = 'registrar_renewal.turned_off';
    public const string REGISTRAR_RENEWAL_UNPAID = 'registrar_renewal.unpaid';
    public const string REGISTRAR_RENEWAL_CLOSED = 'registrar_renewal.closed';
    public const string REGISTRAR_RENEWAL_CHECKED = 'registrar_renewal.checked';
    public const string EXISTING_DOMAIN_CHANGE_REFUSED = 'existing_domains.change_refused';
    public const string DOMAIN_REGISTRY_GONE = 'domain.registry_gone';
    public const string DOMAIN_REGISTRY_BACK = 'domain.registry_back';
    public const string DOMAIN_REGISTRY_EXPIRY_DIFFERS = 'domain.registry_expiry_differs';
    // Staff Orders screen (payments PY-21, PT-35, PT-37): the kind of search, never the term; the order viewed.
    public const string ORDER_SEARCHED = 'order.searched';
    public const string ORDER_VIEWED = 'order.viewed';
    // Invoice and credit note PDFs downloaded by staff (payments PD-8): the document ID only.
    public const string INVOICE_DOWNLOADED = 'invoice.downloaded';
    public const string CREDIT_NOTE_DOWNLOADED = 'credit_note.downloaded';
    // Payment attempts (payments threat model PY-5, PY-6): references, states and fixed codes only.
    public const string PAYMENT_STARTED = 'payment.started';
    public const string PAYMENT_CHECKOUT_READY = 'payment.checkout_ready';
    public const string PAYMENT_FAILED = 'payment.failed';
    public const string PAYMENT_SUCCEEDED = 'payment.succeeded';
    public const string PAYMENT_CREDITED = 'payment.credited';
    public const string PAYMENT_AMOUNT_MISMATCH = 'payment.amount_mismatch';
    /** The gateway gave no answer in the first day (payments PS-1). */
    public const string PAYMENT_UNANSWERED = 'payment.unanswered';
    public const string PAYMENT_ABANDONED = 'payment.abandoned';
    // Topping up account credit (payments TF-3, TF-5): amounts and fixed codes only.
    public const string PAYMENT_TOPPED_UP = 'payment.topped_up';
    public const string PAYMENT_TOP_UP_REFUSED = 'payment.top_up_refused';
    // Bank transfer accounts (payments BT-15): IDs and fixed codes only, never the sender's details.
    public const string PAYMENT_TRANSFER_ACCOUNT_REQUESTED = 'payment.transfer_account_requested';
    public const string PAYMENT_TRANSFER_ACCOUNT_ISSUED = 'payment.transfer_account_issued';
    public const string PAYMENT_TRANSFER_ACCOUNT_FAILED = 'payment.transfer_account_failed';
    public const string PAYMENT_TRANSFER_UNPLACED = 'payment.transfer_unplaced';
    public const string PAYMENT_TRANSFER_UNRESOLVED = 'payment.transfer_unresolved';
    // Manual bank credit (payments MC-11): IDs, amounts and fixed codes only, never the sender's name, the bank reference or a note.
    public const string PAYMENT_MANUAL_CREDIT_REQUESTED = 'payment.manual_credit_requested';
    public const string PAYMENT_MANUAL_CREDIT_APPROVED = 'payment.manual_credit_approved';
    public const string PAYMENT_MANUAL_CREDIT_REJECTED = 'payment.manual_credit_rejected';
    public const string PAYMENT_MANUAL_CREDIT_CANCELLED = 'payment.manual_credit_cancelled';
    public const string PAYMENT_MANUAL_CREDIT_REVERSAL_REQUESTED = 'payment.manual_credit_reversal_requested';
    public const string PAYMENT_MANUAL_CREDIT_REVERSED = 'payment.manual_credit_reversed';
    public const string PAYMENT_MANUAL_CREDIT_REVERSAL_REJECTED = 'payment.manual_credit_reversal_rejected';
    public const string PAYMENT_MANUAL_CREDIT_REVERSAL_CANCELLED = 'payment.manual_credit_reversal_cancelled';
    public const string PAYMENT_MANUAL_CREDIT_REFUSED = 'payment.manual_credit_refused';
    public const string PAYMENT_WEBHOOK_REJECTED = 'payment.webhook_rejected';
    // Email delivery reports (email threat model E-15): provider and fixed reason only.
    public const string EMAIL_WEBHOOK_REJECTED = 'email.webhook_rejected';
    // A staff lookup of one address's delivery history (M-23): actor and a hash prefix, never the address.
    public const string EMAIL_DELIVERY_LOOKUP = 'email.delivery_lookup';
    // Outbox retention (E-16, M-28): counts and periods only, never ids, hashes or templates.
    public const string EMAIL_RETENTION_PURGED = 'email.retention_purged';
    // Audit request context purge (identity T-51, §6.14): counts and the period only.
    public const string AUDIT_CONTEXT_PURGED = 'audit.context_purged';
    // Delivery alerts (E-17, M-33): problem code, source and counts only.
    public const string EMAIL_DELIVERY_ALERT = 'email.delivery_alert';
    public const string TAX_RATE_CHANGED = 'tax_rate.changed';
    public const string DOMAIN_SEARCH_SETTINGS_CHANGED = 'domain_search.settings_changed';
    public const string EXTENSION_LOOKUP_CHANGED = 'domain_search.lookup_changed';
    public const string DOMAIN_SEARCH_CHANGE_REFUSED = 'domain_search.change_refused';
    // Staff "Test a lookup" (DS-28): actor, extension and mode only, never the name.
    public const string DOMAIN_LOOKUP_TESTED = 'domain_search.lookup_tested';
    // Service status Check now (THREAT-MODEL-SERVICE-STATUS.md SS-7): who asked, and why a request was refused.
    public const string SERVICE_STATUS_CHECK_REQUESTED = 'service_status.check_requested';
    // Service down alerts (SS-13): service key, down or recovered, failures in a row and staff emailed.
    public const string SERVICE_STATUS_ALERT = 'service_status.alert';
    public const string CATALOGUE_SETTINGS_EXPORTED = 'catalogue_settings.exported';
    public const string CATALOGUE_SETTINGS_IMPORTED = 'catalogue_settings.imported';
    public const string CATALOGUE_SETTINGS_IMPORT_REFUSED = 'catalogue_settings.import_refused';
    public const string TAX_RATE_CHANGE_REFUSED = 'tax_rate.change_refused';
    // Payment processing fee settings (payments PY-20, PT-28): old and new values, never anything else.
    public const string PAYMENT_FEE_CHANGED = 'payment_fee.changed';
    public const string PAYMENT_FEE_CHANGE_REFUSED = 'payment_fee.change_refused';
    public const string SELLER_DETAILS_CHANGED = 'seller_details.changed';
    public const string SELLER_DETAILS_CHANGE_REFUSED = 'seller_details.change_refused';
    // Refunds and credit notes (payments PY-26, PT-47): IDs, amounts and fixed codes, never the internal note.
    public const string REFUND_REQUESTED = 'refund.requested';
    public const string REFUND_APPROVED = 'refund.approved';
    public const string REFUND_REJECTED = 'refund.rejected';
    public const string REFUND_CANCELLED = 'refund.cancelled';
    public const string REFUND_REFUSED = 'refund.refused';
    public const string CREDIT_NOTE_ISSUED = 'credit_note.issued';
    // Gateway refund payouts (payments PY-27 to PY-31): IDs, amounts and reason codes; never a gateway body.
    public const string REFUND_RETRIED = 'refund.retried';
    public const string REFUND_SUBMITTED = 'refund.submitted';
    public const string REFUND_COMPLETED = 'refund.completed';
    public const string REFUND_FAILED = 'refund.failed';
    // No final answer from the gateway (payments PS-2): held back, then decided by two members of staff.
    public const string REFUND_UNANSWERED = 'refund.unanswered';
    public const string REFUND_CHECKS_ENDED = 'refund.checks_ended';
    public const string REFUND_ANSWER_GIVEN = 'refund.answer_given';
    public const string REFUND_ANSWER_CONFIRMED = 'refund.answer_confirmed';
    public const string REFUND_REOPENED = 'refund.reopened';
    // Refunds made outside PaxofiCloud (payments §13, ER-4): the gateway refund ID, amount and status; never a gateway body.
    public const string REFUND_EXTERNAL_DETECTED = 'refund.external_detected';
    public const string REFUND_EXTERNAL_UNVERIFIED = 'refund.external_unverified';
    // A staff member asked for an outside-refund check now (payments ER-7): actor and payment only.
    public const string REFUND_EXTERNAL_CHECK_REQUESTED = 'refund.external_check_requested';
    public const string REFUND_EXTERNAL_RECORDED = 'refund.external_recorded';
    public const string REFUND_EXTERNAL_RECORD_REQUESTED = 'refund.external_record_requested';
    // WHOIS privacy changes after registration (THREAT-MODEL-PROVISIONING.md PV-124): ids and codes only, never the domain name.
    public const string DOMAIN_PRIVACY_CHANGE_REQUESTED = 'domain.privacy_change_requested';
    public const string DOMAIN_PRIVACY_CHANGE_REFUSED = 'domain.privacy_change_refused';
    public const string DOMAIN_PRIVACY_CHANGE_SUCCEEDED = 'domain.privacy_change_succeeded';
    public const string DOMAIN_PRIVACY_CHANGE_NEEDS_STAFF = 'domain.privacy_change_needs_staff';
    // Name server changes (THREAT-MODEL-PROVISIONING.md PV-175): ids, counts and codes only, never the domain or the hosts.
    public const string DOMAIN_NAMESERVERS_CHANGE_REQUESTED = 'domain.nameservers_change_requested';
    public const string DOMAIN_NAMESERVERS_CHANGE_REFUSED = 'domain.nameservers_change_refused';
    public const string DOMAIN_NAMESERVERS_CHANGE_SUCCEEDED = 'domain.nameservers_change_succeeded';
    public const string DOMAIN_NAMESERVERS_CHANGE_FAILED = 'domain.nameservers_change_failed';
    public const string DOMAIN_NAMESERVERS_CHANGE_NEEDS_STAFF = 'domain.nameservers_change_needs_staff';
    // Provisioning §4.38, PV-322 to PV-327: never the contact itself.
    public const string DOMAIN_CONTACT_CHANGE_REQUESTED = 'domain.contact_change_requested';
    public const string DOMAIN_CONTACT_CHANGE_REFUSED = 'domain.contact_change_refused';
    public const string DOMAIN_CONTACT_CHANGE_SUCCEEDED = 'domain.contact_change_succeeded';
    public const string DOMAIN_CONTACT_CHANGE_FAILED = 'domain.contact_change_failed';
    public const string DOMAIN_CONTACT_CHANGE_NEEDS_STAFF = 'domain.contact_change_needs_staff';
    // Abuse holds (THREAT-MODEL-PROVISIONING.md PV-340): the domain id, the staff member and the category; never the written reason.
    public const string DOMAIN_ABUSE_HOLD_PLACED = 'domain.abuse_hold_placed';
    public const string DOMAIN_ABUSE_HOLD_RELEASED = 'domain.abuse_hold_released';
    public const string DOMAIN_ABUSE_REGISTRAR_HOLD_RECORDED = 'domain.abuse_registrar_hold_recorded';
    public const string DOMAIN_ABUSE_HOLD_REFUSED = 'domain.abuse_hold_refused';
    // Restore requests (THREAT-MODEL-PROVISIONING.md PV-233): the domain id only.
    public const string DOMAIN_RESTORE_REQUESTED = 'domain.restore_requested';
    // DNS records (domain management threat model DM-4): ids, type codes, counts and codes only, never names or values.
    public const string DOMAIN_DNS_RECORD_ADDED = 'domain.dns_record_added';
    public const string DOMAIN_DNS_RECORD_UPDATED = 'domain.dns_record_updated';
    public const string DOMAIN_DNS_RECORD_DELETED = 'domain.dns_record_deleted';
    /** PV-373: the provider code and counts only. */
    public const string DOMAIN_DNS_EMAIL_SET_UP = 'domain.dns_email_set_up';
    /** THREAT-MODEL-HOSTING.md HO-38: counts only, never an address. */
    public const string DOMAIN_DNS_HOSTING_SET_UP = 'domain.dns_hosting_set_up';
    public const string DOMAIN_DNS_CHANGE_REFUSED = 'domain.dns_change_refused';
    public const string DOMAIN_DNS_CHANGE_SUCCEEDED = 'domain.dns_change_succeeded';
    public const string DOMAIN_DNS_CHANGE_FAILED = 'domain.dns_change_failed';
    public const string DOMAIN_DNS_CHANGE_NEEDS_STAFF = 'domain.dns_change_needs_staff';
    // Staff Customer DNS page (THREAT-MODEL-PROVISIONING.md PV-364): ids and fixed codes only, never the name searched for.
    public const string CUSTOMER_DNS_VIEWED = 'customer_dns.viewed';
    public const string CUSTOMER_DNS_SEARCHED = 'customer_dns.searched';
    public const string DOMAIN_DNS_CHANGE_RESENT = 'domain.dns_change_resent';
    // Auto-renew from account credit (THREAT-MODEL-PROVISIONING.md PV-244): ids, on/off, outcome codes and amounts only.
    public const string DOMAIN_AUTO_RENEW_CHANGED = 'domain.auto_renew_changed';
    public const string DOMAIN_AUTO_RENEW_RUN = 'domain.auto_renew_run';
    public const string PAYMENT_CREDIT_APPLIED = 'payment.credit_applied';
    // Staff and a customer's credit (THREAT-MODEL-PAYMENTS.md TF-11): ids and fixed codes, never the search text or the note.
    public const string CREDIT_VIEWED = 'credit.viewed';
    public const string CREDIT_HELD = 'credit.held';
    public const string CREDIT_HOLD_LIFTED = 'credit.hold_lifted';
    public const string CREDIT_HOLD_REFUSED = 'credit.hold_refused';
    /** DM-16: registration stopped because our DNS servers did not create the zone; details carry the DNS code. */
    public const string DOMAIN_DNS_ZONE_NOT_CREATED = 'domain.dns_zone_not_created';
    /** DM-16: the registrar refused the name after its zone was created, and the zone could not be removed. */
    public const string DOMAIN_DNS_ZONE_LEFT = 'domain.dns_zone_left';
    /** PV-351: a departed domain's zone was removed from our DNS servers. */
    public const string DOMAIN_DNS_ZONE_REMOVED = 'domain.dns_zone_removed';
    // Domains registered elsewhere (THREAT-MODEL-PROVISIONING.md PV-412): ids and fixed codes only; never the name or a written reason.
    public const string OUTSIDE_DOMAIN_ADDED = 'outside_domain.added';
    public const string OUTSIDE_DOMAIN_VERIFIED = 'outside_domain.verified';
    public const string OUTSIDE_DOMAIN_REMOVED = 'outside_domain.removed';
    public const string OUTSIDE_DOMAIN_SUSPENDED = 'outside_domain.suspended';
    public const string OUTSIDE_DOMAIN_RESTORED = 'outside_domain.restored';
    public const string OUTSIDE_DOMAIN_REFUSED = 'outside_domain.refused';
    // Support tickets (THREAT-MODEL-SUPPORT.md SU-9): ids and fixed codes only; never the subject or the words.
    public const string SUPPORT_TICKET_OPENED = 'support.ticket_opened';
    public const string SUPPORT_TICKET_REPLIED = 'support.ticket_replied';
    public const string SUPPORT_TICKET_CLOSED = 'support.ticket_closed';
    public const string SUPPORT_TICKET_VIEWED = 'support.ticket_viewed';
    public const string SUPPORT_TICKET_ANSWERED = 'support.ticket_answered';
    public const string SUPPORT_TICKET_SORTED = 'support.ticket_sorted';
    public const string SUPPORT_NOTE_ADDED = 'support.note_added';
    public const string SUPPORT_SAVED_REPLY_CHANGED = 'support.saved_reply_changed';
    // Abuse reports (THREAT-MODEL-ABUSE-REPORTS.md AB-16): ids and fixed codes only; never the words, the address or who reported.
    public const string ABUSE_REPORT_RECEIVED = 'abuse.report_received';
    public const string ABUSE_REPORT_VIEWED = 'abuse.report_viewed';
    public const string ABUSE_REPORT_TAKEN = 'abuse.report_taken';
    public const string ABUSE_REPORT_CLOSED = 'abuse.report_closed';
    /** PV-352: a record points at one of our host names that is not a live service. */
    public const string DOMAIN_DNS_RECORD_FLAGGED = 'domain.dns_record_flagged';
    // Transfer in (THREAT-MODEL-PROVISIONING.md PV-271): order, line, domain id and fixed codes only; never the name or the transfer code.
    public const string DOMAIN_TRANSFER_IN_SENT = 'domain.transfer_in_sent';
    public const string DOMAIN_TRANSFER_IN_COMPLETED = 'domain.transfer_in_completed';
    public const string DOMAIN_TRANSFER_IN_REJECTED = 'domain.transfer_in_rejected';
    public const string DOMAIN_TRANSFER_IN_NEEDS_STAFF = 'domain.transfer_in_needs_staff';
    public const string DOMAIN_LOCK_REQUESTED = 'domain.lock_requested';
    public const string DOMAIN_LOCK_REQUEST_REFUSED = 'domain.lock_request_refused';
    public const string DOMAIN_LOCK_REQUEST_SUCCEEDED = 'domain.lock_request_succeeded';
    public const string DOMAIN_LOCK_REQUEST_FAILED = 'domain.lock_request_failed';
    public const string DOMAIN_LOCK_REQUEST_NEEDS_STAFF = 'domain.lock_request_needs_staff';
    public const string DOMAIN_TRANSFER_OUT_STARTED = 'domain.transfer_out_started';
    public const string DOMAIN_TRANSFER_OUT_COMPLETED = 'domain.transfer_out_completed';

    // Hosting plans and servers (THREAT-MODEL-HOSTING.md HO-1, HO-2): ids, states, limits and counts only; never a host name.
    public const string HOSTING_PLAN_CREATED = 'hosting_plan.created';
    public const string HOSTING_PLAN_CHANGED = 'hosting_plan.changed';
    public const string HOSTING_PLAN_MOVED = 'hosting_plan.state_changed';
    public const string HOSTING_PLANS_ORDERED = 'hosting_plan.order_changed';
    public const string HOSTING_SERVER_ADDED = 'hosting_server.added';
    public const string HOSTING_SERVER_CHANGED = 'hosting_server.changed';
    public const string HOSTING_SERVER_MOVED = 'hosting_server.state_changed';
    public const string HOSTING_CHANGE_REFUSED = 'hosting.change_refused';
    public const string HOSTING_SERVICE_CREATED = 'hosting.service_created';
    public const string HOSTING_PLAN_CHANGE_ASKED = 'hosting.plan_change_asked';
    public const string HOSTING_PLAN_SWITCHED = 'hosting.plan_switched';
    public const string HOSTING_PLAN_CREDITED = 'hosting.plan_credited';
    /** HO-47, HO-57: ids and a date only. */
    public const string HOSTING_RENEWED = 'hosting.renewed';
    public const string HOSTING_RENEWAL_TAKEN_BACK = 'hosting.renewal_taken_back';
    /** HO-50 to HO-52: only after the server was seen to have done it. */
    public const string HOSTING_SUSPENDED = 'hosting.suspended';
    public const string HOSTING_UNSUSPENDED = 'hosting.unsuspended';
    public const string HOSTING_ENDED = 'hosting.ended';
    public const string HOSTING_RENEWAL_CHOSEN = 'hosting.renewal_chosen';
    /** HO-51: the brake, and staff letting that day's list go on. */
    public const string HOSTING_SUSPENSIONS_HELD = 'hosting.suspensions_held';
    public const string HOSTING_SUSPENSIONS_RELEASED = 'hosting.suspensions_released';
    /** HO-54: who, which service, which fixed reason or how many days; the note stays on the row. */
    public const string HOSTING_STOPPED_BY_STAFF = 'hosting.stopped_by_staff';
    public const string HOSTING_STOP_LIFTED = 'hosting.stop_lifted';
    public const string HOSTING_EXTRA_DAYS_GIVEN = 'hosting.extra_days_given';
    /** HO-46: ids and on or off. */
    /** HO-84, HO-85: after a service ended. */
    public const string HOSTING_COMEBACK_ASKED = 'hosting.comeback_asked';
    public const string HOSTING_KEPT = 'hosting.kept';
    public const string HOSTING_KEPT_LIFTED = 'hosting.kept_lifted';
    public const string HOSTING_DELETION_APPROVED = 'hosting.deletion_approved';
    /** HO-89, HO-91: what the worker did with an approval. */
    public const string HOSTING_DELETION_STOPPED = 'hosting.deletion_stopped';
    public const string HOSTING_DELETED = 'hosting.deleted';
    public const string HOSTING_CREDIT_RENEWAL_CHANGED = 'hosting.credit_renewal_changed';
    public const string HOSTING_OPENED = 'hosting.opened';
    public const string HOSTING_OPEN_REFUSED = 'hosting.open_refused';

    /** THREAT-MODEL-RECONCILIATION.md RC-12: one comparison, staff asking for one, and a change to a difference. */
    public const string RECONCILIATION_COMPARED = 'reconciliation.compared';
    public const string RECONCILIATION_REQUESTED = 'reconciliation.requested';
    public const string RECONCILIATION_CHANGED = 'reconciliation.changed';

    private function __construct()
    {
    }
}
