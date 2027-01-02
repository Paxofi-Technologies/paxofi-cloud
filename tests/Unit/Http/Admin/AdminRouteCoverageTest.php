<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http\Admin;

use PaxofiCloud\Http\Controllers\Admin\AdminNotificationsController;
use PaxofiCloud\Http\Controllers\Admin\AdminServiceStatusController;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Staff\Session\StaffSessions;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Http\Admin\AdminGate;
use PaxofiCloud\Http\Admin\AdminRoute;
use PaxofiCloud\Http\Admin\AdminRoutes;
use PaxofiCloud\Http\Controllers\Admin\AdminAccountController;
use PaxofiCloud\Http\Controllers\Admin\AdminAuditLogController;
use PaxofiCloud\Http\Controllers\Admin\AdminEmailDeliveriesController;
use PaxofiCloud\Http\Controllers\Admin\AdminAuthController;
use PaxofiCloud\Http\Controllers\Admin\AdminCodeSignInController;
use PaxofiCloud\Http\Controllers\Admin\AdminEnrolmentController;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainCostsController;
use PaxofiCloud\Http\Controllers\Admin\AdminProviderConnectionsController;
use PaxofiCloud\Http\Controllers\Admin\AdminSessionsController;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainExtensionsController;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainSearchController;
use PaxofiCloud\Http\Controllers\Admin\AdminCatalogueSettingsController;
use PaxofiCloud\Http\Controllers\Admin\AdminStaffController;
use PaxofiCloud\Http\Controllers\Admin\AdminTaxRatesController;
use PaxofiCloud\Http\Controllers\Admin\AdminPaymentFeesController;
use PaxofiCloud\Http\Controllers\Admin\AdminSellerDetailsController;
use PaxofiCloud\Http\Controllers\Admin\AdminOrdersController;
use PaxofiCloud\Http\Controllers\Admin\AdminGo54ApiCheckController;
use PaxofiCloud\Http\Controllers\Admin\AdminRefundsController;
use PaxofiCloud\Http\Controllers\Admin\AdminGatewayChecksController;
use PaxofiCloud\Http\Controllers\Admin\AdminExistingDomainsController;
use PaxofiCloud\Http\Controllers\Admin\AdminHostingController;
use PaxofiCloud\Http\Controllers\Admin\AdminMfaResetsController;
use PaxofiCloud\Http\Controllers\Admin\AdminOperatingSwitchesController;
use PaxofiCloud\Http\Controllers\Admin\AdminCustomerCreditController;
use PaxofiCloud\Http\Controllers\Admin\AdminManualCreditsController;
use PaxofiCloud\Http\Controllers\Admin\AdminCustomerDnsController;
use PaxofiCloud\Http\Controllers\Admin\AdminReconciliationController;
use PaxofiCloud\Http\Controllers\Admin\AdminCustomerCountsController;
use PaxofiCloud\Http\Controllers\Admin\AdminAttentionCountsController;
use PaxofiCloud\Http\Controllers\Admin\AdminAbuseReportsController;
use PaxofiCloud\Http\Controllers\Admin\AdminSupportController;
use PaxofiCloud\Http\Controllers\Admin\AdminOrderCancelController;
use PaxofiCloud\Http\Controllers\Admin\AdminProvisioningJobsController;
use PaxofiCloud\Http\StaffSessionCookie;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\InMemoryStaffSessionStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every admin route enforces its declared access rule before any controller
 * code runs (threat model T-31, T-32, §6.18). Controllers here throw if
 * reached, so a refusal proves the gate stopped the request.
 */
final class AdminRouteCoverageTest extends TestCase
{
    private const string NOBODY = 'b0000000000000000000000000000000';
    private const string MANAGER = 'a0000000000000000000000000000000';

    /** The only routes that may be called without a staff session: the sign-in steps and invitation setup (§6.20). */
    private const array PUBLIC = [
        'POST /admin-api/v1/auth/password',
        'POST /admin-api/v1/auth/authenticator-code',
        'POST /admin-api/v1/auth/email-code',
        'POST /admin-api/v1/auth/email-code/resend',
        'POST /admin-api/v1/auth/passkey/options',
        'POST /admin-api/v1/auth/passkey',
        'POST /admin-api/v1/enrolment/start',
        'POST /admin-api/v1/enrolment',
    ];

    /**
     * The exact rule of every non-public route: "signed-in" or the one permission it needs.
     * Changing a route's rule means changing this list too, in review (T-32).
     */
    private const array RULES = [
        'GET /admin-api/v1/auth/session' => 'signed-in',
        'POST /admin-api/v1/auth/sign-out' => 'signed-in',
        'POST /admin-api/v1/account/sign-in-setup/start' => 'signed-in',
        'POST /admin-api/v1/account/sign-in-setup' => 'signed-in',
        'POST /admin-api/v1/account/passkeys/options' => 'signed-in',
        'POST /admin-api/v1/account/passkeys' => 'signed-in',
        'GET /admin-api/v1/account/recovery-codes' => 'signed-in',
        'POST /admin-api/v1/account/recovery-codes' => 'signed-in',
        'POST /admin-api/v1/account/step-up/passkey/options' => 'signed-in',
        'POST /admin-api/v1/account/step-up/passkey' => 'signed-in',
        'GET /admin-api/v1/notifications' => 'signed-in',
        'POST /admin-api/v1/notifications/read' => 'signed-in',
        'GET /admin-api/v1/attention-counts' => 'signed-in',
        'GET /admin-api/v1/account/sessions' => 'signed-in',
        'POST /admin-api/v1/account/sessions/revoke' => 'signed-in',
        'POST /admin-api/v1/account/sessions/revoke-others' => 'signed-in',
        'GET /admin-api/v1/staff' => 'staff.manage',
        'POST /admin-api/v1/staff/invitations' => 'staff.manage',
        'POST /admin-api/v1/staff/invitations/resend' => 'staff.manage',
        'POST /admin-api/v1/staff/invitations/cancel' => 'staff.manage',
        'POST /admin-api/v1/staff/roles/grant' => 'staff.manage',
        'POST /admin-api/v1/staff/roles/approve' => 'staff.manage',
        'POST /admin-api/v1/staff/roles/revoke' => 'staff.manage',
        'POST /admin-api/v1/staff/sessions/end' => 'staff.manage',
        'POST /admin-api/v1/staff/sign-in/reset' => 'staff.manage',
        'GET /admin-api/v1/provider-connections' => 'provider_credentials.manage',
        'POST /admin-api/v1/provider-connections' => 'provider_credentials.manage',
        'GET /admin-api/v1/domain-costs' => 'catalogue.view',
        'POST /admin-api/v1/domain-costs/sync' => 'catalogue.manage',
        'GET /admin-api/v1/go54-api-check' => 'catalogue.view',
        'POST /admin-api/v1/go54-api-check/run' => 'catalogue.manage',
        'GET /admin-api/v1/domain-extensions' => 'catalogue.view',
        'POST /admin-api/v1/domain-extensions/settings' => 'catalogue.manage',
        'POST /admin-api/v1/domain-pricing-settings' => 'catalogue.manage',
        'GET /admin-api/v1/domain-search' => 'catalogue.view',
        'POST /admin-api/v1/domain-search/settings' => 'catalogue.manage',
        'POST /admin-api/v1/domain-search/lookup' => 'catalogue.manage',
        'GET /admin-api/v1/domain-search/coverage' => 'catalogue.view',
        'POST /admin-api/v1/domain-search/test' => 'catalogue.manage',
        'GET /admin-api/v1/domain-search/test' => 'catalogue.manage',
        'GET /admin-api/v1/catalogue-settings/export' => 'catalogue.manage',
        'POST /admin-api/v1/catalogue-settings/import' => 'catalogue.manage',
        'GET /admin-api/v1/tax-rates' => 'catalogue.view',
        'POST /admin-api/v1/tax-rates' => 'catalogue.manage',
        'GET /admin-api/v1/hosting-plans' => 'catalogue.view',
        'POST /admin-api/v1/hosting-plans' => 'catalogue.manage',
        'POST /admin-api/v1/hosting-plans/state' => 'catalogue.manage',
        'POST /admin-api/v1/hosting-plans/order' => 'catalogue.manage',
        'GET /admin-api/v1/existing-domains' => 'customer.view',
        'POST /admin-api/v1/existing-domains/sync' => 'provisioning.job.manage',
        'POST /admin-api/v1/existing-domains/hide' => 'provisioning.job.manage',
        'POST /admin-api/v1/existing-domains/check' => 'provisioning.job.manage',
        'POST /admin-api/v1/existing-domains/customers' => 'domains.link',
        'POST /admin-api/v1/existing-domains/assign' => 'domains.link',
        'POST /admin-api/v1/existing-domains/unassign' => 'domains.link',
        'POST /admin-api/v1/existing-domains/decide' => 'domains.link',
        'POST /admin-api/v1/existing-domains/renewal-off' => 'domains.link',
        'POST /admin-api/v1/existing-domains/renewal-closed' => 'provisioning.job.manage',
        'POST /admin-api/v1/existing-domains/renewal-checked' => 'provisioning.job.manage',
        'POST /admin-api/v1/existing-domains/shared-email' => 'domains.link',
        'GET /admin-api/v1/hosting-services' => 'customer.view',
        'POST /admin-api/v1/hosting-suspensions/release' => 'service.suspend.billing',
        'POST /admin-api/v1/hosting-services/stop' => 'hosting.suspend',
        'POST /admin-api/v1/hosting-services/lift' => 'hosting.suspend',
        'POST /admin-api/v1/hosting-services/keep' => 'hosting.suspend',
        'POST /admin-api/v1/hosting-services/stop-keeping' => 'hosting.suspend',
        'GET /admin-api/v1/hosting-deletions' => 'hosting.delete',
        'POST /admin-api/v1/hosting-deletions/approve' => 'hosting.delete',
        'POST /admin-api/v1/hosting-services/extra-days' => 'service.suspend.billing',
        'GET /admin-api/v1/hosting-servers' => 'provider_credentials.manage',
        'POST /admin-api/v1/hosting-servers' => 'provider_credentials.manage',
        'POST /admin-api/v1/hosting-servers/state' => 'provider_credentials.manage',
        'GET /admin-api/v1/payment-fees' => 'catalogue.view',
        'POST /admin-api/v1/payment-fees' => 'catalogue.manage',
        'GET /admin-api/v1/seller-details' => 'catalogue.view',
        'POST /admin-api/v1/seller-details' => 'catalogue.manage',
        'GET /admin-api/v1/orders' => 'customer.view',
        'GET /admin-api/v1/orders/detail' => 'customer.view',
        'GET /admin-api/v1/orders/invoice/pdf' => 'customer.view',
        'GET /admin-api/v1/orders/credit-note/pdf' => 'customer.view',
        'POST /admin-api/v1/orders/cancel' => 'billing.refund.issue',
        'GET /admin-api/v1/customer-mfa-resets' => 'customer.mfa_reset',
        'POST /admin-api/v1/customer-mfa-resets' => 'customer.mfa_reset',
        'POST /admin-api/v1/customer-mfa-resets/approve' => 'customer.mfa_reset',
        'POST /admin-api/v1/customer-mfa-resets/cancel' => 'customer.mfa_reset',
        'GET /admin-api/v1/operating-switches' => 'operations.switches.view',
        'POST /admin-api/v1/operating-switches/request-on' => 'operations.switches.manage',
        'POST /admin-api/v1/operating-switches/approve' => 'operations.switches.manage',
        'POST /admin-api/v1/operating-switches/cancel' => 'operations.switches.manage',
        'POST /admin-api/v1/operating-switches/set-level' => 'operations.switches.manage',
        'POST /admin-api/v1/operating-switches/turn-off' => 'operations.switches.manage',
        'GET /admin-api/v1/operating-switches/test-customers' => 'operations.switches.manage',
        'POST /admin-api/v1/operating-switches/test-customers' => 'operations.switches.manage',
        'POST /admin-api/v1/operating-switches/test-customers/remove' => 'operations.switches.manage',
        'POST /admin-api/v1/orders/jobs/action' => 'provisioning.job.manage',
        'POST /admin-api/v1/orders/jobs/make-private' => 'provisioning.job.manage',
        'POST /admin-api/v1/domains/make-private' => 'provisioning.job.manage',
        'POST /admin-api/v1/domains/abuse-hold' => 'service.suspend.abuse',
        'POST /admin-api/v1/domains/abuse-hold/registrar' => 'service.suspend.abuse',
        'POST /admin-api/v1/domains/abuse-hold/release' => 'service.suspend.abuse',
        'GET /admin-api/v1/customer-dns' => 'customer.view',
        'POST /admin-api/v1/customer-dns/outside' => 'service.suspend.abuse',
        'POST /admin-api/v1/customer-dns/resend' => 'provisioning.job.manage',
        'GET /admin-api/v1/abuse-reports' => 'service.suspend.abuse',
        'GET /admin-api/v1/abuse-reports/detail' => 'service.suspend.abuse',
        'POST /admin-api/v1/abuse-reports' => 'service.suspend.abuse',
        'POST /admin-api/v1/abuse-reports/take' => 'service.suspend.abuse',
        'POST /admin-api/v1/abuse-reports/close' => 'service.suspend.abuse',
        'GET /admin-api/v1/support-tickets' => 'ticket.reply',
        'GET /admin-api/v1/support-tickets/detail' => 'ticket.reply',
        'POST /admin-api/v1/support-tickets/reply' => 'ticket.reply',
        'POST /admin-api/v1/support-tickets/note' => 'ticket.reply',
        'POST /admin-api/v1/support-tickets/sort' => 'ticket.reply',
        'POST /admin-api/v1/support-tickets/close' => 'ticket.reply',
        'POST /admin-api/v1/support-replies' => 'ticket.reply',
        'POST /admin-api/v1/support-replies/remove' => 'ticket.reply',
        'GET /admin-api/v1/reconciliation' => 'reports.view',
        'POST /admin-api/v1/reconciliation/change' => 'reports.view',
        'POST /admin-api/v1/reconciliation/check' => 'reports.view',
        'POST /admin-api/v1/orders/release' => 'provisioning.job.manage',
        'GET /admin-api/v1/email-deliveries' => 'customer.view',
        'GET /admin-api/v1/email-deliveries/events' => 'customer.view',
        'GET /admin-api/v1/service-status' => 'reports.view',
        'POST /admin-api/v1/service-status/check' => 'reports.view',
        'GET /admin-api/v1/customer-counts' => 'reports.view',
        'GET /admin-api/v1/refunds' => 'billing.refund.issue',
        'POST /admin-api/v1/refunds' => 'billing.refund.issue',
        'POST /admin-api/v1/refunds/cancel' => 'billing.refund.issue',
        'POST /admin-api/v1/refunds/approve' => 'billing.refund.approve',
        'POST /admin-api/v1/refunds/reject' => 'billing.refund.approve',
        'POST /admin-api/v1/refunds/record-external' => 'billing.refund.issue',
        'POST /admin-api/v1/refunds/retry' => 'billing.refund.approve',
        'POST /admin-api/v1/refunds/settle' => 'billing.refund.approve',
        'POST /admin-api/v1/customer-credit/search' => 'billing.refund.issue',
        'POST /admin-api/v1/customer-credit/hold' => 'billing.refund.issue',
        'POST /admin-api/v1/customer-credit/lift' => 'billing.refund.issue',
        'GET /admin-api/v1/manual-credits' => 'billing.refund.issue',
        'POST /admin-api/v1/manual-credits' => 'billing.refund.issue',
        'POST /admin-api/v1/manual-credits/approve' => 'billing.refund.approve',
        'POST /admin-api/v1/manual-credits/reject' => 'billing.refund.approve',
        'POST /admin-api/v1/manual-credits/cancel' => 'billing.refund.issue',
        'POST /admin-api/v1/manual-credits/reverse' => 'billing.refund.issue',
        'POST /admin-api/v1/refunds/external-check' => 'billing.refund.issue',
        'GET /admin-api/v1/payment-gateways/webhooks' => 'provider_credentials.manage',
        'GET /admin-api/v1/audit-events' => 'audit.view',
    ];

    private InMemoryStaffDirectory $directory;
    private InMemoryAuditLog $audit;
    private StaffSessions $sessions;
    private AdminGate $gate;

    protected function setUp(): void
    {
        $this->directory = new InMemoryStaffDirectory();
        $this->directory->add(self::NOBODY);
        $this->directory->add(self::MANAGER, 'active', StaffRole::SuperAdmin);
        $this->audit = new InMemoryAuditLog();
        $this->sessions = new StaffSessions(new InMemoryStaffSessionStore(), $this->directory, new MutableClock(new \DateTimeImmutable('2026-10-26 09:00:00 UTC')));
        $this->gate = new AdminGate($this->sessions, new StaffAuthorizer($this->directory, AuditFixtures::trail($this->audit)), $this->directory);
    }

    /**
     * Staff domain-control policy (THREAT-MODEL-PROVISIONING §4.40, PV-343, PV-346; DM-18): every staff
     * write that touches a customer's domains, orders or sign-in, with what it can do. None of them moves
     * control of a domain to another person; the one that could help someone into an account (two-step
     * recovery) needs a second member (T-81). Adding a route here is a policy change, reviewed as one.
     */
    private const array CUSTOMER_WRITES = [
        'POST /admin-api/v1/orders/cancel' => 'cancels an unfulfilled order and refunds it',
        'POST /admin-api/v1/orders/jobs/action' => 'retry, approve a price, register again or give up on the customer\'s own order',
        'POST /admin-api/v1/orders/jobs/make-private' => 'turns WHOIS privacy on for an order',
        'POST /admin-api/v1/orders/release' => 'releases an order held by the fraud check',
        'POST /admin-api/v1/domains/make-private' => 'turns WHOIS privacy on for a domain',
        'POST /admin-api/v1/domains/abuse-hold' => 'freezes changes to a domain (PV-334)',
        'POST /admin-api/v1/domains/abuse-hold/registrar' => 'records the registrar\'s own hold',
        'POST /admin-api/v1/domains/abuse-hold/release' => 'lifts a hold: a second member (PV-338)',
        'POST /admin-api/v1/customer-credit/search' => 'finds a customer\'s credit by an exact match; changes nothing (Payments TF-11)',
        'POST /admin-api/v1/customer-credit/hold' => 'stops the customer\'s credit from being spent or refunded',
        'POST /admin-api/v1/customer-credit/lift' => 'lifts that hold: a second member',
        'POST /admin-api/v1/customer-dns/outside' => 'switches the DNS of a domain registered elsewhere off for abuse, or on by a second member (PV-411)',
        'POST /admin-api/v1/customer-dns/resend' => 'sends the customer\'s own DNS records again when a change is stuck (PV-363)',
        'POST /admin-api/v1/customer-mfa-resets' => 'asks for a two-step recovery: nothing happens yet',
        'POST /admin-api/v1/customer-mfa-resets/approve' => 'a second member approves; the customer is told and has 24 hours',
        'POST /admin-api/v1/customer-mfa-resets/cancel' => 'cancels a recovery',
    ];

    /** Words that would name a way to move a domain or an account to someone else (DM-18). */
    private const string FORBIDDEN = '/(^|[\/_-])(unlock|lock|transfer-code|auth-code|epp|contacts?|registrant|nameservers?|name-servers|transfer-out|transfer|push|move|owner|change-email|customer-email|customer-password|impersonat\w*|sign-in-as)([\/_-]|$)/';

    public function testNoStaffRouteCanMoveControlOfACustomersDomain(): void
    {
        $writes = [];
        foreach (self::table() as $route) {
            $key = $route->method . ' ' . $route->path;
            self::assertDoesNotMatchRegularExpression(self::FORBIDDEN, $route->path, $key . ' looks like a domain-control action (PV-346)');
            if ($route->method !== 'GET' && preg_match('#^/admin-api/v1/(domains|orders|customer-)#', $route->path) === 1) {
                $writes[] = $key;
            }
        }
        sort($writes);
        $listed = array_keys(self::CUSTOMER_WRITES);
        sort($listed);
        self::assertSame($listed, $writes, 'a staff write on customer domains, orders or sign-in was added or removed: update the policy (PV-346)');
    }

    /** @return iterable<string, array{AdminRoute}> */
    public static function routes(): iterable
    {
        foreach (self::table() as $route) {
            yield $route->method . ' ' . $route->path => [$route];
        }
    }

    public function testOnlyThePasskeyCeremoniesArePublicAndRoutesAreUnique(): void
    {
        $public = [];
        $seen = [];
        foreach (self::table() as $route) {
            $key = $route->method . ' ' . $route->path;
            self::assertArrayNotHasKey($key, $seen, 'duplicate admin route');
            $seen[$key] = true;
            if ($route->access->public) {
                $public[] = $key;
            }
        }
        self::assertSame(self::PUBLIC, $public);
    }

    public function testEveryRouteCarriesExactlyItsListedRule(): void
    {
        $actual = [];
        foreach (self::table() as $route) {
            if (!$route->access->public) {
                $actual[$route->method . ' ' . $route->path] = $route->access->permission === null ? 'signed-in' : $route->access->permission->value;
            }
        }
        self::assertSame(self::RULES, $actual);
    }

    #[DataProvider('routes')]
    public function testNonPublicRoutesRefuseRequestsWithoutAStaffSession(AdminRoute $route): void
    {
        if ($route->access->public) {
            $this->expectNotToPerformAssertions();

            return;
        }
        // No cookie, a malformed one, and a customer session cookie: all refused.
        foreach (['', '__Host-pc_staff=nope', '__Host-pc_sid=' . str_repeat('A', 43)] as $cookie) {
            self::assertSame(401, $this->call($route, $cookie, null)->status());
        }
    }

    #[DataProvider('routes')]
    public function testWritesNeedTheSessionsCsrfToken(AdminRoute $route): void
    {
        if ($route->access->public || $route->method === 'GET') {
            $this->expectNotToPerformAssertions();

            return;
        }
        $issued = $this->sessions->issue(self::MANAGER);
        $cookie = StaffSessionCookie::NAME . '=' . $issued->sessionId;

        self::assertSame(403, $this->call($route, $cookie, null)->status());
        self::assertSame(403, $this->call($route, $cookie, 'wrong-token')->status());
    }

    #[DataProvider('routes')]
    public function testPermissionRoutesRefuseStaffWithoutThatPermissionAndAuditIt(AdminRoute $route): void
    {
        $permission = $route->access->permission;
        if ($permission === null) {
            $this->expectNotToPerformAssertions();

            return;
        }
        $issued = $this->sessions->issue(self::NOBODY);
        $response = $this->call($route, StaffSessionCookie::NAME . '=' . $issued->sessionId, $issued->csrfToken);

        self::assertSame(403, $response->status());
        self::assertStringContainsString('permission_denied', $response->body());
        self::assertSame([AuditEventType::STAFF_PERMISSION_DENIED], $this->audit->types());
        self::assertSame($permission->value, $this->audit->events[0]->details['permission'] ?? null);
    }

    /** With a session, the right CSRF token and the permission, the request does reach the controller. */
    #[DataProvider('routes')]
    public function testAuthorisedRequestsReachTheController(AdminRoute $route): void
    {
        $issued = $this->sessions->issue(self::MANAGER);
        $this->expectException(ReachedController::class);
        $this->call($route, StaffSessionCookie::NAME . '=' . $issued->sessionId, $issued->csrfToken);
    }

    public function testEveryPermissionUsedIsARealSingleCapability(): void
    {
        foreach (self::table() as $route) {
            if ($route->access->permission !== null) {
                self::assertContains($route->access->permission, Permission::cases());
            }
        }
    }

    private function call(AdminRoute $route, string $cookie, ?string $csrf): HttpResponse
    {
        $headers = ['host' => 'admin.example.test', 'origin' => 'https://admin.example.test', 'content-type' => 'application/json'];
        if ($cookie !== '') {
            $headers['cookie'] = $cookie;
        }
        if ($csrf !== null) {
            $headers['x-csrf-token'] = $csrf;
        }

        return $this->gate->handle($route, new Request($route->method, $route->path, $headers, '{}'));
    }

    /** @return list<AdminRoute> */
    private static function table(): array
    {
        return AdminRoutes::all(
            static fn (): AdminAuthController => throw new ReachedController(),
            static fn (): AdminEnrolmentController => throw new ReachedController(),
            static fn (): AdminStaffController => throw new ReachedController(),
            static fn (): AdminCodeSignInController => throw new ReachedController(),
            static fn (): AdminAccountController => throw new ReachedController(),
            static fn (): AdminProviderConnectionsController => throw new ReachedController(),
            static fn (): AdminDomainCostsController => throw new ReachedController(),
            static fn (): AdminAuditLogController => throw new ReachedController(),
            static fn (): AdminSessionsController => throw new ReachedController(),
            static fn (): AdminDomainExtensionsController => throw new ReachedController(),
            static fn (): AdminTaxRatesController => throw new ReachedController(),
            static fn (): AdminDomainSearchController => throw new ReachedController(),
            static fn (): AdminCatalogueSettingsController => throw new ReachedController(),
            static fn (): AdminPaymentFeesController => throw new ReachedController(),
            static fn (): AdminOrdersController => throw new ReachedController(),
            static fn (): AdminGo54ApiCheckController => throw new ReachedController(),
            static fn (): AdminRefundsController => throw new ReachedController(),
            static fn (): AdminSellerDetailsController => throw new ReachedController(),
            static fn (): AdminGatewayChecksController => throw new ReachedController(),
            static fn (): AdminOrderCancelController => throw new ReachedController(),
            static fn (): AdminProvisioningJobsController => throw new ReachedController(),
            static fn (): AdminEmailDeliveriesController => throw new ReachedController(),
            static fn (): AdminServiceStatusController => throw new ReachedController(),
            static fn (): AdminMfaResetsController => throw new ReachedController(),
            static fn (): AdminOperatingSwitchesController => throw new ReachedController(),
            static fn (): AdminCustomerDnsController => throw new ReachedController(),
            static fn (): AdminHostingController => throw new ReachedController(),
            static fn (): AdminExistingDomainsController => throw new ReachedController(),
            static fn (): AdminCustomerCreditController => throw new ReachedController(),
            static fn (): AdminNotificationsController => throw new ReachedController(),
            static fn (): AdminSupportController => throw new ReachedController(),
            static fn (): AdminReconciliationController => throw new ReachedController(),
            static fn (): AdminCustomerCountsController => throw new ReachedController(),
            static fn (): AdminAttentionCountsController => throw new ReachedController(),
            static fn (): AdminManualCreditsController => throw new ReachedController(),
            static fn (): AdminAbuseReportsController => throw new ReachedController(),
        );
    }
}

final class ReachedController extends \RuntimeException
{
}
