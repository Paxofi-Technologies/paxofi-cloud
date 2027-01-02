<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Http\Controllers\Admin\AdminAccountController;
use PaxofiCloud\Http\Controllers\Admin\AdminAttentionCountsController;
use PaxofiCloud\Http\Controllers\Admin\AdminAuditLogController;
use PaxofiCloud\Http\Controllers\Admin\AdminEmailDeliveriesController;
use PaxofiCloud\Http\Controllers\Admin\AdminAuthController;
use PaxofiCloud\Http\Controllers\Admin\AdminCatalogueSettingsController;
use PaxofiCloud\Http\Controllers\Admin\AdminCodeSignInController;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainCostsController;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainExtensionsController;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainSearchController;
use PaxofiCloud\Http\Controllers\Admin\AdminEnrolmentController;
use PaxofiCloud\Http\Controllers\Admin\AdminNotificationsController;
use PaxofiCloud\Http\Controllers\Admin\AdminProviderConnectionsController;
use PaxofiCloud\Http\Controllers\Admin\AdminSessionsController;
use PaxofiCloud\Http\Controllers\Admin\AdminGo54ApiCheckController;
use PaxofiCloud\Http\Controllers\Admin\AdminStaffController;
use PaxofiCloud\Http\Controllers\Admin\AdminTaxRatesController;
use PaxofiCloud\Http\Controllers\Admin\AdminCustomerCountsController;
use PaxofiCloud\Http\Controllers\Admin\AdminCustomerCreditController;
use PaxofiCloud\Http\Controllers\Admin\AdminManualCreditsController;
use PaxofiCloud\Http\Controllers\Admin\AdminCustomerDnsController;
use PaxofiCloud\Http\Controllers\Admin\AdminReconciliationController;
use PaxofiCloud\Http\Controllers\Admin\AdminAbuseReportsController;
use PaxofiCloud\Http\Controllers\Admin\AdminSupportController;
use PaxofiCloud\Http\Controllers\Admin\AdminPaymentFeesController;
use PaxofiCloud\Http\Controllers\Admin\AdminGatewayChecksController;
use PaxofiCloud\Http\Controllers\Admin\AdminExistingDomainsController;
use PaxofiCloud\Http\Controllers\Admin\AdminHostingController;
use PaxofiCloud\Http\Controllers\Admin\AdminMfaResetsController;
use PaxofiCloud\Http\Controllers\Admin\AdminOperatingSwitchesController;
use PaxofiCloud\Http\Controllers\Admin\AdminOrderCancelController;
use PaxofiCloud\Http\Controllers\Admin\AdminProvisioningJobsController;
use PaxofiCloud\Http\Controllers\Admin\AdminSellerDetailsController;
use PaxofiCloud\Http\Controllers\Admin\AdminServiceStatusController;
use PaxofiCloud\Http\Controllers\Admin\AdminOrdersController;
use PaxofiCloud\Http\Controllers\Admin\AdminRefundsController;

/**
 * Every admin API route and its one access rule (§6.18, T-32). The router is
 * built from this list only, so a route cannot exist without a rule;
 * AdminRouteCoverageTest checks the rules are enforced.
 */
final class AdminRoutes
{
    /**
     * @param \Closure(): AdminAuthController $auth
     * @param \Closure(): AdminEnrolmentController $enrolment
     * @param \Closure(): AdminStaffController $staff
     * @param \Closure(): AdminCodeSignInController $codes
     * @param \Closure(): AdminAccountController $account
     * @param \Closure(): AdminProviderConnectionsController $providers
     * @param \Closure(): AdminDomainCostsController $domainCosts
     * @param \Closure(): AdminAuditLogController $auditLog
     * @param \Closure(): AdminSessionsController $sessions
     * @param \Closure(): AdminGo54ApiCheckController $go54Api
     * @param \Closure(): AdminDomainExtensionsController $extensions
     * @param \Closure(): AdminTaxRatesController $taxRates
     * @param \Closure(): AdminDomainSearchController $domainSearch
     * @param \Closure(): AdminCatalogueSettingsController $catalogueSettings
     * @param \Closure(): AdminPaymentFeesController $paymentFees
     * @param \Closure(): AdminOrdersController $orders
     * @param \Closure(): AdminRefundsController $refunds
     * @param \Closure(): AdminSellerDetailsController $sellerDetails
     * @param \Closure(): AdminGatewayChecksController $gatewayChecks
     * @param \Closure(): AdminOrderCancelController $orderCancel
     * @param \Closure(): AdminProvisioningJobsController $jobs
     * @param \Closure(): AdminEmailDeliveriesController $emailDeliveries
     * @param \Closure(): AdminServiceStatusController $serviceStatus
     * @param \Closure(): AdminMfaResetsController $mfaResets
     * @param \Closure(): AdminOperatingSwitchesController $switches
     * @param \Closure(): AdminCustomerDnsController $customerDns
     * @param \Closure(): AdminHostingController $hosting
     * @param \Closure(): AdminExistingDomainsController $existingDomains
     * @param \Closure(): AdminCustomerCreditController $customerCredit
     * @param \Closure(): AdminNotificationsController $notifications
     * @param \Closure(): AdminSupportController $support
     * @param \Closure(): AdminReconciliationController $reconciliation
     * @param \Closure(): AdminCustomerCountsController $customerCounts
     * @param \Closure(): AdminAttentionCountsController $attentionCounts
     * @param \Closure(): AdminManualCreditsController $manualCredits
     * @param \Closure(): AdminAbuseReportsController $abuseReports
     * @return list<AdminRoute>
     */
    public static function all(\Closure $auth, \Closure $enrolment, \Closure $staff, \Closure $codes, \Closure $account, \Closure $providers, \Closure $domainCosts, \Closure $auditLog, \Closure $sessions, \Closure $extensions, \Closure $taxRates, \Closure $domainSearch, \Closure $catalogueSettings, \Closure $paymentFees, \Closure $orders, \Closure $go54Api, \Closure $refunds, \Closure $sellerDetails, \Closure $gatewayChecks, \Closure $orderCancel, \Closure $jobs, \Closure $emailDeliveries, \Closure $serviceStatus, \Closure $mfaResets, \Closure $switches, \Closure $customerDns, \Closure $hosting, \Closure $existingDomains, \Closure $customerCredit, \Closure $notifications, \Closure $support, \Closure $reconciliation, \Closure $customerCounts, \Closure $attentionCounts, \Closure $manualCredits, \Closure $abuseReports): array
    {
        $credentials = AdminAccess::permission(Permission::ProviderCredentialsManage);
        $public = AdminAccess::public();
        $reportsView = AdminAccess::permission(Permission::ReportsView);
        $signedIn = AdminAccess::signedIn();
        $manage = AdminAccess::permission(Permission::StaffManage);
        $catalogueView = AdminAccess::permission(Permission::CatalogueView);
        $catalogueManage = AdminAccess::permission(Permission::CatalogueManage);
        $auditView = AdminAccess::permission(Permission::AuditView);
        $customerView = AdminAccess::permission(Permission::CustomerView);
        $ticketReply = AdminAccess::permission(Permission::TicketReply);
        $refundIssue = AdminAccess::permission(Permission::RefundIssue);
        $jobManage = AdminAccess::permission(Permission::ProvisioningJobManage);
        $domainsLink = AdminAccess::permission(Permission::DomainsLink);
        $refundApprove = AdminAccess::permission(Permission::RefundApprove);
        $mfaReset = AdminAccess::permission(Permission::CustomerMfaReset);
        $switchesView = AdminAccess::permission(Permission::OperationsSwitchesView);
        $switchesManage = AdminAccess::permission(Permission::OperationsSwitchesManage);
        $abuse = AdminAccess::permission(Permission::ServiceSuspendAbuse);
        $suspendHosting = AdminAccess::permission(Permission::HostingSuspend);
        $deleteHosting = AdminAccess::permission(Permission::HostingDelete);
        $suspendBilling = AdminAccess::permission(Permission::ServiceSuspendBilling);

        return [
            // Each step proves itself: a password, the sign-in ticket cookie, a passkey assertion, or an invitation token (§6.20).
            new AdminRoute('POST', '/admin-api/v1/auth/password', $public, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $codes()->password($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/auth/authenticator-code', $public, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $codes()->authenticatorCode($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/auth/email-code', $public, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $codes()->emailCode($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/auth/email-code/resend', $public, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $codes()->resendEmailCode($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/auth/passkey/options', $public, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $auth()->options($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/auth/passkey', $public, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $auth()->signIn($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/enrolment/start', $public, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $enrolment()->start($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/enrolment', $public, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $enrolment()->finish($r, $c)),

            new AdminRoute('GET', '/admin-api/v1/auth/session', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $auth()->session($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/auth/sign-out', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $auth()->signOut($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/account/sign-in-setup/start', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $account()->startSetup($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/account/sign-in-setup', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $account()->finishSetup($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/account/passkeys/options', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $account()->passkeyOptions($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/account/passkeys', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $account()->addPasskey($r, $c)),
            // Own recovery codes (§6.28): codes left, and a new set with password and a current code.
            new AdminRoute('GET', '/admin-api/v1/account/recovery-codes', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $account()->recoveryCodeStatus($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/account/recovery-codes', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $account()->newRecoveryCodes($r, $c)),
            // §6.29: a passkey in place of the authenticator code at step-up.
            new AdminRoute('POST', '/admin-api/v1/account/step-up/passkey/options', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $account()->stepUpPasskeyOptions($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/account/step-up/passkey', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $account()->stepUpPasskey($r, $c)),
            // Own sessions: list, and sign-out with a fresh authenticator code (§6.25).
            // THREAT-MODEL-NOTIFICATIONS.md NB-9: the member's own notices, filtered by the roles they hold now.
            new AdminRoute('GET', '/admin-api/v1/notifications', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $notifications()->list($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/notifications/read', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $notifications()->read($r, $c)),
            // Identity §6.39: the counts beside menu pages; the service reads the roles again and counts only the pages the member may act on.
            new AdminRoute('GET', '/admin-api/v1/attention-counts', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $attentionCounts()->overview($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/account/sessions', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $sessions()->list($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/account/sessions/revoke', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $sessions()->revoke($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/account/sessions/revoke-others', $signedIn, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $sessions()->revokeOthers($r, $c)),

            new AdminRoute('GET', '/admin-api/v1/staff', $manage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $staff()->list($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/staff/invitations', $manage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $staff()->invite($r, $c)),
            // A fresh link to the stored address of a member who never finished setting up (§6.26).
            new AdminRoute('POST', '/admin-api/v1/staff/invitations/resend', $manage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $staff()->resendInvitation($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/staff/invitations/cancel', $manage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $staff()->cancelInvitation($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/staff/roles/grant', $manage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $staff()->grant($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/staff/roles/approve', $manage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $staff()->approve($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/staff/roles/revoke', $manage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $staff()->revoke($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/staff/sessions/end', $manage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $sessions()->endForMember($r, $c)),
            // §6.36: back to set up, for a member who lost their phone; never for admins.
            new AdminRoute('POST', '/admin-api/v1/staff/sign-in/reset', $manage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $staff()->resetSignIn($r, $c)),

            // Provider connections: status out, secrets in, never back out (PC-2, PC-3).
            new AdminRoute('GET', '/admin-api/v1/provider-connections', $credentials, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $providers()->list($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/provider-connections', $credentials, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $providers()->submit($r, $c)),

            // Domain costs: internal prices for Catalogue and Finance; "Sync now" queues work for the provider worker (DR-12, DR-13).
            new AdminRoute('GET', '/admin-api/v1/domain-costs', $catalogueView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $domainCosts()->overview($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/domain-costs/sync', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $domainCosts()->sync($r, $c)),
            // go54 API check: read the newest result, or queue one read-only check for the provider worker (GO-10).
            new AdminRoute('GET', '/admin-api/v1/go54-api-check', $catalogueView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $go54Api()->overview($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/go54-api-check/run', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $go54Api()->run($r, $c)),
            // Domain extensions: registrar choice and selling prices; changes need catalogue.manage, pricing also a fresh code (DX-11).
            new AdminRoute('GET', '/admin-api/v1/domain-extensions', $catalogueView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $extensions()->overview($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/domain-extensions/settings', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $extensions()->saveExtension($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/domain-pricing-settings', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $extensions()->savePricing($r, $c)),

            // Domain search: search extensions, name ideas and per-extension lookups; a new WHOIS server also needs a fresh code (DS-21).
            new AdminRoute('GET', '/admin-api/v1/domain-search', $catalogueView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $domainSearch()->overview($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/domain-search/settings', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $domainSearch()->saveSettings($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/domain-search/lookup', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $domainSearch()->saveLookup($r, $c)),
            // Lookup coverage and health, and "Test a lookup" through the provider worker (DS-28 to DS-31).
            new AdminRoute('GET', '/admin-api/v1/domain-search/coverage', $catalogueView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $domainSearch()->coverage($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/domain-search/test', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $domainSearch()->startTest($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/domain-search/test', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $domainSearch()->testResult($r, $c)),

            // Catalogue settings file: both need catalogue.manage (the file holds margins); import also a fresh code (DX-15).
            new AdminRoute('GET', '/admin-api/v1/catalogue-settings/export', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $catalogueSettings()->export($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/catalogue-settings/import', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $catalogueSettings()->import($r, $c)),

            // Tax rates: a change adds a row from now or a future date and also needs a fresh code (CD-28).
            new AdminRoute('GET', '/admin-api/v1/tax-rates', $catalogueView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $taxRates()->overview($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/tax-rates', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $taxRates()->change($r, $c)),

            // Hosting (THREAT-MODEL-HOSTING.md HO-1, HO-2): plans need catalogue.manage, servers provider_credentials.manage; every change a fresh code.
            new AdminRoute('GET', '/admin-api/v1/hosting-plans', $catalogueView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->plans($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/hosting-plans', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->savePlan($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/hosting-plans/state', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->movePlan($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/hosting-plans/order', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->orderPlans($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/existing-domains', $customerView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->overview($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/existing-domains/sync', $jobManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->sync($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/existing-domains/hide', $jobManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->hide($r, $c)),
            // ED-22: any registrar; ED-11, ED-18: who a domain belongs to, by two staff members.
            new AdminRoute('POST', '/admin-api/v1/existing-domains/check', $jobManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->check($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/existing-domains/customers', $domainsLink, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->customers($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/existing-domains/assign', $domainsLink, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->assign($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/existing-domains/unassign', $domainsLink, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->unassign($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/existing-domains/decide', $domainsLink, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->decide($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/existing-domains/renewal-off', $domainsLink, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->renewalOff($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/existing-domains/renewal-closed', $jobManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->renewalClosed($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/existing-domains/renewal-checked', $jobManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->renewalChecked($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/existing-domains/shared-email', $domainsLink, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $existingDomains()->sharedEmail($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/hosting-services', $customerView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->services($r, $c)),
            // HO-51: needs a fresh code.
            new AdminRoute('POST', '/admin-api/v1/hosting-suspensions/release', $suspendBilling, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->releaseSuspensions($r, $c)),
            // HO-54: each needs a fresh code and a note.
            new AdminRoute('POST', '/admin-api/v1/hosting-services/stop', $suspendHosting, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->stopService($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/hosting-services/lift', $suspendHosting, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->liftStop($r, $c)),
            // HO-84: the files of ended hosting are kept for as long as somebody needs them.
            new AdminRoute('POST', '/admin-api/v1/hosting-services/keep', $suspendHosting, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->keep($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/hosting-services/stop-keeping', $suspendHosting, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->stopKeeping($r, $c)),
            // HO-83: the list, and the approval with a fresh code. The worker deletes, not this.
            new AdminRoute('GET', '/admin-api/v1/hosting-deletions', $deleteHosting, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->deletions($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/hosting-deletions/approve', $deleteHosting, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->approveDeletions($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/hosting-services/extra-days', $suspendBilling, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->giveDays($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/hosting-servers', $credentials, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->servers($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/hosting-servers', $credentials, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->saveServer($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/hosting-servers/state', $credentials, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $hosting()->moveServer($r, $c)),

            // Payment processing fee (PY-20): a change also needs a fresh code and is audited with old and new values.
            new AdminRoute('GET', '/admin-api/v1/payment-fees', $catalogueView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $paymentFees()->overview($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/payment-fees', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $paymentFees()->change($r, $c)),
            // Seller details on invoices (payments PD-10): view to read; manage plus a fresh code to change.
            new AdminRoute('GET', '/admin-api/v1/seller-details', $catalogueView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $sellerDetails()->overview($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/seller-details', $catalogueManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $sellerDetails()->change($r, $c)),

            // Orders: read-only for staff with customer.view; searches and views are audited (PY-21).
            new AdminRoute('GET', '/admin-api/v1/orders', $customerView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $orders()->list($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/orders/detail', $customerView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $orders()->detail($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/orders/invoice/pdf', $customerView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $orders()->invoicePdf($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/orders/credit-note/pdf', $customerView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $orders()->creditNotePdf($r, $c)),
            // Payments SC-1: staff cancel an unpaid order (fresh code, fixed reason; the customer's rules).
            new AdminRoute('POST', '/admin-api/v1/orders/cancel', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $orderCancel()->cancel($r, $c)),
            // Support-led two-step reset (§6.35): exact address, two checks, a ticket reference and a fresh code; 24 hours to cancel.
            new AdminRoute('GET', '/admin-api/v1/customer-mfa-resets', $mfaReset, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $mfaResets()->list($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/customer-mfa-resets', $mfaReset, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $mfaResets()->schedule($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/customer-mfa-resets/approve', $mfaReset, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $mfaResets()->approve($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/customer-mfa-resets/cancel', $mfaReset, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $mfaResets()->cancel($r, $c)),
            // THREAT-MODEL-OPERATING-SWITCHES: two people to turn on, one to turn off, each with step-up.
            new AdminRoute('GET', '/admin-api/v1/operating-switches', $switchesView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $switches()->board($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/operating-switches/request-on', $switchesManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $switches()->requestOn($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/operating-switches/approve', $switchesManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $switches()->approve($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/operating-switches/cancel', $switchesManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $switches()->cancel($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/operating-switches/set-level', $switchesManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $switches()->setLevel($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/operating-switches/turn-off', $switchesManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $switches()->turnOff($r, $c)),
            // THREAT-MODEL-HOSTING.md HO-94: the list shows customer emails, so it needs the permission to change it.
            new AdminRoute('GET', '/admin-api/v1/operating-switches/test-customers', $switchesManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $switches()->testCustomers($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/operating-switches/test-customers', $switchesManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $switches()->addTestCustomer($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/operating-switches/test-customers/remove', $switchesManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $switches()->removeTestCustomer($r, $c)),
            // Provisioning PV-25: act on a job that needs staff (fresh code; the service checks the permission and the job again).
            new AdminRoute('POST', '/admin-api/v1/orders/jobs/action', $jobManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $jobs()->action($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/orders/jobs/make-private', $jobManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $jobs()->makePrivate($r, $c)),
            // PV-123: a registered domain to private; never public.
            new AdminRoute('POST', '/admin-api/v1/domains/make-private', $jobManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $jobs()->makeDomainPrivate($r, $c)),
            // PV-336 to PV-338: abuse holds (fresh code each time; a second person lifts a hold).
            new AdminRoute('POST', '/admin-api/v1/domains/abuse-hold', $abuse, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $jobs()->placeAbuseHold($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/domains/abuse-hold/registrar', $abuse, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $jobs()->recordRegistrarHold($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/domains/abuse-hold/release', $abuse, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $jobs()->releaseAbuseHold($r, $c)),
            // PV-359, PV-363: read a customer's DNS by exact name; send a stuck change again (fresh code). No route edits a record (PV-362).
            new AdminRoute('GET', '/admin-api/v1/customer-dns', $customerView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $customerDns()->view($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/customer-dns/outside', $abuse, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $customerDns()->changeOutside($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/customer-dns/resend', $jobManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $customerDns()->resend($r, $c)),
            // THREAT-MODEL-ABUSE-REPORTS.md AB-6, AB-7: the reports; nothing here changes a service.
            new AdminRoute('GET', '/admin-api/v1/abuse-reports', $abuse, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $abuseReports()->list($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/abuse-reports/detail', $abuse, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $abuseReports()->detail($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/abuse-reports', $abuse, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $abuseReports()->enter($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/abuse-reports/take', $abuse, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $abuseReports()->take($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/abuse-reports/close', $abuse, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $abuseReports()->close($r, $c)),
            // THREAT-MODEL-SUPPORT.md SU-9: the queue, one ticket, and answering; none of it changes anything else of the customer's (SU-10).
            new AdminRoute('GET', '/admin-api/v1/support-tickets', $ticketReply, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $support()->list($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/support-tickets/detail', $ticketReply, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $support()->detail($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/support-tickets/reply', $ticketReply, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $support()->reply($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/support-tickets/note', $ticketReply, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $support()->note($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/support-tickets/sort', $ticketReply, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $support()->sort($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/support-tickets/close', $ticketReply, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $support()->close($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/support-replies', $ticketReply, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $support()->saveReply($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/support-replies/remove', $ticketReply, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $support()->removeReply($r, $c)),

            // THREAT-MODEL-RECONCILIATION.md RC-10: seen with reports.view; a change also needs the permission of its area, checked in the service.
            new AdminRoute('GET', '/admin-api/v1/reconciliation', $reportsView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $reconciliation()->overview($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/reconciliation/change', $reportsView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $reconciliation()->change($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/reconciliation/check', $reportsView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $reconciliation()->check($r, $c)),
            // Provisioning PV-60: release an order held for fraud review (fresh code, fixed reason; the service checks the permission and the order again).
            new AdminRoute('POST', '/admin-api/v1/orders/release', $jobManage, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $jobs()->release($r, $c)),
            // Email delivery (email E-15, M-23): sent mail and provider reports, never an address; an address lookup is audited.
            new AdminRoute('GET', '/admin-api/v1/email-deliveries', $customerView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $emailDeliveries()->list($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/email-deliveries/events', $customerView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $emailDeliveries()->events($r, $c)),
            // Service status (SS-6, SS-7): what real calls to outside APIs saw, and Check now for the provider worker (one shared run, rate-limited, audited).
            new AdminRoute('GET', '/admin-api/v1/service-status', $reportsView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $serviceStatus()->overview($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/service-status/check', $reportsView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $serviceStatus()->check($r, $c)),
            // Identity §6.38: how many customers we have, counts only, for the Overview.
            new AdminRoute('GET', '/admin-api/v1/customer-counts', $reportsView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $customerCounts()->overview($r, $c)),

            // Refunds (PY-22 to PY-26, PY-31): billing.refund.issue requests and cancels; billing.refund.approve decides, never on its own request, and retries a failed payout.
            new AdminRoute('GET', '/admin-api/v1/refunds', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $refunds()->list($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/refunds', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $refunds()->request($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/refunds/cancel', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $refunds()->cancel($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/refunds/approve', $refundApprove, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $refunds()->approve($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/refunds/reject', $refundApprove, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $refunds()->reject($r, $c)),
            // Payments ER-11: book a completed outside refund (approval rights and a fresh code).
            new AdminRoute('POST', '/admin-api/v1/refunds/record-external', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $refunds()->recordExternal($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/refunds/retry', $refundApprove, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $refunds()->retry($r, $c)),
            // Payments PS-2: was a refund with no gateway answer paid? A fresh code each; two different members must agree.
            new AdminRoute('POST', '/admin-api/v1/refunds/settle', $refundApprove, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $refunds()->settle($r, $c)),
            // Payments TF-10, TF-11: a customer's credit and top-ups, and a hold on it (note and fresh code; never lifted by who placed it).
            new AdminRoute('POST', '/admin-api/v1/customer-credit/search', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $customerCredit()->search($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/customer-credit/hold', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $customerCredit()->hold($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/customer-credit/lift', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $customerCredit()->lift($r, $c)),
            // Payments §22: manual bank credit. Asked with refund rights, approved or rejected by another member with approval rights, a fresh code each (MC-2, MC-7, MC-8).
            new AdminRoute('GET', '/admin-api/v1/manual-credits', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $manualCredits()->list($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/manual-credits', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $manualCredits()->request($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/manual-credits/approve', $refundApprove, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $manualCredits()->approve($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/manual-credits/reject', $refundApprove, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $manualCredits()->reject($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/manual-credits/cancel', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $manualCredits()->cancel($r, $c)),
            new AdminRoute('POST', '/admin-api/v1/manual-credits/reverse', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $manualCredits()->reverse($r, $c)),
            // Payments §13.3: ask the worker to check a payment for outside refunds now (ER-7); webhooks received per gateway (ER-9).
            new AdminRoute('POST', '/admin-api/v1/refunds/external-check', $refundIssue, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $gatewayChecks()->refundCheck($r, $c)),
            new AdminRoute('GET', '/admin-api/v1/payment-gateways/webhooks', $credentials, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $gatewayChecks()->webhooks($r, $c)),

            // Audit log: read-only; full IPs only for staff managers; every look is itself audited (§6.24).
            new AdminRoute('GET', '/admin-api/v1/audit-events', $auditView, static fn (HttpRequest $r, AdminContext $c): HttpResponse => $auditLog()->list($r, $c)),
        ];
    }

    private function __construct()
    {
    }
}
