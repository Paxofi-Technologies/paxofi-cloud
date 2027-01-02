<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Providers;

use PaxofiCloud\Http\Controllers\Admin\AdminNotificationsController;
use PaxofiCloud\Http\Controllers\Admin\AdminServiceStatusController;
use Paxofi\Core\Application;
use Paxofi\Core\Contracts\Configuration;
use Paxofi\Core\Contracts\Container;
use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Contracts\Logger;
use Paxofi\Core\Contracts\Provider;
use Paxofi\Core\Http\ControllerDispatcher;
use Paxofi\Core\Http\Router;
use PaxofiCloud\Http\Controllers\AccountActivityController;
use PaxofiCloud\Http\Controllers\AccountSessionsController;
use PaxofiCloud\Http\Controllers\BillingDetailsController;
use PaxofiCloud\Http\Controllers\CartController;
use PaxofiCloud\Http\Controllers\CustomerHostingController;
use PaxofiCloud\Http\Controllers\HostingOrderController;
use PaxofiCloud\Http\Controllers\HostingPlanChangeController;
use PaxofiCloud\Http\Controllers\CheckoutController;
use PaxofiCloud\Http\Controllers\DocumentsController;
use PaxofiCloud\Http\Controllers\NotificationsController;
use PaxofiCloud\Http\Controllers\OrdersController;
use PaxofiCloud\Http\Controllers\DomainsController;
use PaxofiCloud\Http\Controllers\DomainTransfersController;
use PaxofiCloud\Http\Controllers\DomainContactsController;
use PaxofiCloud\Http\Controllers\DomainTransferOutController;
use PaxofiCloud\Http\Controllers\ExistingDomainClaimsController;
use PaxofiCloud\Http\Controllers\DnsController;
use PaxofiCloud\Http\Controllers\OutsideDomainsController;
use PaxofiCloud\Http\Controllers\AbuseReportController;
use PaxofiCloud\Http\Controllers\SupportController;
use PaxofiCloud\Http\Controllers\BankTransferController;
use PaxofiCloud\Http\Controllers\CreditTopUpController;
use PaxofiCloud\Http\Controllers\PaymentsController;
use PaxofiCloud\Http\Controllers\WebhookController;
use PaxofiCloud\Http\Controllers\CatalogueController;
use PaxofiCloud\Http\Controllers\DomainCheckController;
use PaxofiCloud\Http\Controllers\DomainPricesController;
use PaxofiCloud\Http\Controllers\DomainSearchController;
use PaxofiCloud\Http\Controllers\ChallengeController;
use PaxofiCloud\Http\Controllers\LivenessController;
use PaxofiCloud\Http\Controllers\MfaController;
use PaxofiCloud\Http\Controllers\SignInMfaController;
use PaxofiCloud\Http\Controllers\ReadinessController;
use PaxofiCloud\Http\Controllers\RegisterController;
use PaxofiCloud\Http\Controllers\ResendVerificationController;
use PaxofiCloud\Http\Controllers\SessionController;
use PaxofiCloud\Http\Controllers\SignInController;
use PaxofiCloud\Http\Controllers\SignOutController;
use PaxofiCloud\Http\Controllers\VerifyEmailController;
use PaxofiCloud\Http\Admin\AdminGate;
use PaxofiCloud\Http\Admin\AdminRoutes;
use PaxofiCloud\Http\Controllers\Admin\AdminAccountController;
use PaxofiCloud\Http\Controllers\Admin\AdminAuthController;
use PaxofiCloud\Http\Controllers\Admin\AdminCodeSignInController;
use PaxofiCloud\Http\Controllers\Admin\AdminEnrolmentController;
use PaxofiCloud\Http\Controllers\Admin\AdminAuditLogController;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainCostsController;
use PaxofiCloud\Http\Controllers\Admin\AdminProviderConnectionsController;
use PaxofiCloud\Http\Controllers\Admin\AdminSessionsController;
use PaxofiCloud\Http\Controllers\Admin\AdminGo54ApiCheckController;
use PaxofiCloud\Http\Controllers\Admin\AdminRefundsController;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainExtensionsController;
use PaxofiCloud\Http\Controllers\Admin\AdminDomainSearchController;
use PaxofiCloud\Http\Controllers\Admin\AdminCatalogueSettingsController;
use PaxofiCloud\Http\Controllers\Admin\AdminTaxRatesController;
use PaxofiCloud\Http\Controllers\Admin\AdminPaymentFeesController;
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
use PaxofiCloud\Http\Controllers\Admin\AdminSellerDetailsController;
use PaxofiCloud\Http\Controllers\Admin\AdminOrdersController;
use PaxofiCloud\Http\Controllers\Admin\AdminEmailDeliveriesController;
use PaxofiCloud\Http\Controllers\EmailWebhookController;
use PaxofiCloud\Http\Controllers\EmailChangeController;
use PaxofiCloud\Http\Controllers\MfaResetController;
use PaxofiCloud\Http\Controllers\PasswordResetController;
use PaxofiCloud\Http\Controllers\Admin\AdminStaffController;
use PaxofiCloud\Http\Middleware\AdminApiGuardMiddleware;
use PaxofiCloud\Http\Middleware\ApiWriteGuardMiddleware;
use PaxofiCloud\Http\Middleware\BodySizeLimitMiddleware;
use PaxofiCloud\Http\Middleware\CustomerRoleMiddleware;
use PaxofiCloud\Application\Contracts\AccountRoles;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Middleware\ErrorBoundaryMiddleware;
use PaxofiCloud\Http\Middleware\RouteFallbackMiddleware;
use PaxofiCloud\Http\Middleware\SecurityHeadersMiddleware;
use PaxofiCloud\Http\MiddlewareStack;
use PaxofiCloud\Http\ProblemDetailsExceptionHandler;
use PaxofiCloud\Infrastructure\Container\Resolve;

/** Router, middleware order and the kernel's fallback exception handler. */
final class HttpProvider implements Provider
{
    public function register(Application $application): void
    {
        $container = $application->container();

        $container->singleton(Router::class, static function (Container $c): Router {
            $router = new Router();
            if (Resolve::get($c, Configuration::class)->get('app.role') === 'payments-web') {
                // PY-7: payments-web answers exactly two paths; everything else is 404.
                $webhooks = static fn (): WebhookController => Resolve::get($c, WebhookController::class);
                $router->post('/webhooks/paystack', static fn (HttpRequest $r): HttpResponse => $webhooks()->paystack($r));
                $router->post('/webhooks/flutterwave', static fn (HttpRequest $r): HttpResponse => $webhooks()->flutterwave($r));

                return $router;
            }
            $dispatcher = new ControllerDispatcher($c);
            $router->controller('GET', '/health/live', LivenessController::class, $dispatcher);
            $router->controller('GET', '/health/ready', ReadinessController::class, $dispatcher);
            // Email delivery reports (email E-15): display-only, each path 404 until its secret is set.
            $emailWebhooks = static fn (): EmailWebhookController => Resolve::get($c, EmailWebhookController::class);
            $router->post('/webhooks/email/brevo', static fn (HttpRequest $r): HttpResponse => $emailWebhooks()->brevo($r));
            $router->post('/webhooks/email/postmark', static fn (HttpRequest $r): HttpResponse => $emailWebhooks()->postmark($r));
            $router->post('/webhooks/email/resend', static fn (HttpRequest $r): HttpResponse => $emailWebhooks()->resend($r));
            $router->controller('POST', '/api/v1/auth/register', RegisterController::class, $dispatcher);
            $router->controller('POST', '/api/v1/auth/verify-email', VerifyEmailController::class, $dispatcher);
            $router->controller('POST', '/api/v1/auth/resend-verification', ResendVerificationController::class, $dispatcher);
            $passwordReset = static fn (): PasswordResetController => Resolve::get($c, PasswordResetController::class);
            $router->post('/api/v1/auth/password-reset/request', static fn (HttpRequest $r): HttpResponse => $passwordReset()->request($r));
            $router->post('/api/v1/auth/password-reset', static fn (HttpRequest $r): HttpResponse => $passwordReset()->reset($r));
            // Email change (THREAT-MODEL-IDENTITY §6.34): confirm and undo come from links, so no session.
            $emailChange = static fn (): EmailChangeController => Resolve::get($c, EmailChangeController::class);
            $router->post('/api/v1/auth/email-change/confirm', static fn (HttpRequest $r): HttpResponse => $emailChange()->confirm($r));
            $router->post('/api/v1/auth/email-change/revert', static fn (HttpRequest $r): HttpResponse => $emailChange()->revert($r));
            $router->post('/api/v1/account/email', static fn (HttpRequest $r): HttpResponse => $emailChange()->request($r));
            // §6.35: the customer's side of a support-led two-step reset.
            $mfaReset = static fn (): MfaResetController => Resolve::get($c, MfaResetController::class);
            $router->post('/api/v1/auth/mfa-reset/cancel', static fn (HttpRequest $r): HttpResponse => $mfaReset()->cancelByLink($r));
            $router->get('/api/v1/account/mfa/reset', static fn (HttpRequest $r): HttpResponse => $mfaReset()->status($r));
            $router->post('/api/v1/account/mfa/reset/cancel', static fn (HttpRequest $r): HttpResponse => $mfaReset()->cancel($r));
            $router->controller('GET', '/api/v1/auth/challenge', ChallengeController::class, $dispatcher);
            $router->controller('POST', '/api/v1/auth/sign-in', SignInController::class, $dispatcher);
            $router->controller('POST', '/api/v1/auth/sign-in/mfa', SignInMfaController::class, $dispatcher);
            $mfa = static fn (): MfaController => Resolve::get($c, MfaController::class);
            $router->get('/api/v1/account/mfa', static fn (HttpRequest $r): HttpResponse => $mfa()->status($r));
            $router->post('/api/v1/account/mfa/totp/setup', static fn (HttpRequest $r): HttpResponse => $mfa()->setup($r));
            $router->post('/api/v1/account/mfa/totp/confirm', static fn (HttpRequest $r): HttpResponse => $mfa()->confirm($r));
            $router->post('/api/v1/account/mfa/recovery-codes', static fn (HttpRequest $r): HttpResponse => $mfa()->recoveryCodes($r));
            $router->post('/api/v1/account/mfa/disable', static fn (HttpRequest $r): HttpResponse => $mfa()->disable($r));
            $router->controller('GET', '/api/v1/account/activity', AccountActivityController::class, $dispatcher);
            $notifications = static fn (): NotificationsController => Resolve::get($c, NotificationsController::class);
            $router->get('/api/v1/notifications', static fn (HttpRequest $r): HttpResponse => $notifications()->list($r));
            $router->post('/api/v1/notifications/read', static fn (HttpRequest $r): HttpResponse => $notifications()->read($r));
            $accountSessions = static fn (): AccountSessionsController => Resolve::get($c, AccountSessionsController::class);
            $router->get('/api/v1/account/sessions', static fn (HttpRequest $r): HttpResponse => $accountSessions()->list($r));
            $router->post('/api/v1/account/sessions/revoke', static fn (HttpRequest $r): HttpResponse => $accountSessions()->revoke($r));
            $router->post('/api/v1/account/sessions/revoke-others', static fn (HttpRequest $r): HttpResponse => $accountSessions()->revokeOthers($r));
            $cart = static fn (): CartController => Resolve::get($c, CartController::class);
            $router->get('/api/v1/cart', static fn (HttpRequest $r): HttpResponse => $cart()->view($r));
            $router->post('/api/v1/cart/domains', static fn (HttpRequest $r): HttpResponse => $cart()->addDomain($r));
            $router->post('/api/v1/cart/hosting', static fn (HttpRequest $r): HttpResponse => $cart()->addHosting($r));
            $hostingOrders = static fn (): HostingOrderController => Resolve::get($c, HostingOrderController::class);
            $router->get('/api/v1/hosting/plans', static fn (HttpRequest $r): HttpResponse => $hostingOrders()->plans($r));
            $router->get('/api/v1/hosting/domain-proof', static fn (HttpRequest $r): HttpResponse => $hostingOrders()->proof($r));
            $router->post('/api/v1/hosting/domain-proof', static fn (HttpRequest $r): HttpResponse => $hostingOrders()->prove($r));
            $myHosting = static fn (): CustomerHostingController => Resolve::get($c, CustomerHostingController::class);
            $router->get('/api/v1/hosting/services', static fn (HttpRequest $r): HttpResponse => $myHosting()->services($r));
            $planChanges = static fn (): HostingPlanChangeController => Resolve::get($c, HostingPlanChangeController::class);
            $router->get('/api/v1/hosting/change', static fn (HttpRequest $r): HttpResponse => $planChanges()->options($r));
            $router->post('/api/v1/hosting/change', static fn (HttpRequest $r): HttpResponse => $planChanges()->ask($r));
            $router->post('/api/v1/hosting/change/confirm', static fn (HttpRequest $r): HttpResponse => $planChanges()->confirm($r));
            $router->post('/api/v1/hosting/renewal', static fn (HttpRequest $r): HttpResponse => $planChanges()->renewal($r));
            $router->get('/api/v1/hosting/renewal-credit', static fn (HttpRequest $r): HttpResponse => $planChanges()->credit($r));
            $router->post('/api/v1/hosting/renewal-credit', static fn (HttpRequest $r): HttpResponse => $planChanges()->changeCredit($r));
            $router->get('/api/v1/hosting/comeback', static fn (HttpRequest $r): HttpResponse => $planChanges()->comeback($r));
            $router->post('/api/v1/hosting/comeback', static fn (HttpRequest $r): HttpResponse => $planChanges()->askComeback($r));
            $router->post('/api/v1/hosting/open', static fn (HttpRequest $r): HttpResponse => $myHosting()->open($r));
            $router->post('/api/v1/hosting/open/result', static fn (HttpRequest $r): HttpResponse => $myHosting()->result($r));
            $router->post('/api/v1/cart/remove', static fn (HttpRequest $r): HttpResponse => $cart()->remove($r));
            $billing = static fn (): BillingDetailsController => Resolve::get($c, BillingDetailsController::class);
            $router->get('/api/v1/account/billing', static fn (HttpRequest $r): HttpResponse => $billing()->view($r));
            $router->post('/api/v1/account/billing', static fn (HttpRequest $r): HttpResponse => $billing()->save($r));
            $checkout = static fn (): CheckoutController => Resolve::get($c, CheckoutController::class);
            $router->post('/api/v1/checkout/review', static fn (HttpRequest $r): HttpResponse => $checkout()->startReview($r));
            $router->get('/api/v1/checkout/review', static fn (HttpRequest $r): HttpResponse => $checkout()->review($r));
            $router->post('/api/v1/checkout/orders', static fn (HttpRequest $r): HttpResponse => $checkout()->place($r));
            $orders = static fn (): OrdersController => Resolve::get($c, OrdersController::class);
            $router->get('/api/v1/orders', static fn (HttpRequest $r): HttpResponse => $orders()->list($r));
            $router->get('/api/v1/orders/detail', static fn (HttpRequest $r): HttpResponse => $orders()->detail($r));
            $router->get('/api/v1/orders/invoice', static fn (HttpRequest $r): HttpResponse => $orders()->invoice($r));
            $documents = static fn (): DocumentsController => Resolve::get($c, DocumentsController::class);
            $router->get('/api/v1/orders/invoice/pdf', static fn (HttpRequest $r): HttpResponse => $documents()->invoice($r));
            $router->get('/api/v1/orders/credit-note/pdf', static fn (HttpRequest $r): HttpResponse => $documents()->creditNote($r));
            $router->post('/api/v1/orders/cancel', static fn (HttpRequest $r): HttpResponse => $orders()->cancel($r));
            $domains = static fn (): DomainsController => Resolve::get($c, DomainsController::class);
            $router->get('/api/v1/domains', static fn (HttpRequest $r): HttpResponse => $domains()->list($r));
            $router->post('/api/v1/domains/privacy', static fn (HttpRequest $r): HttpResponse => $domains()->changePrivacy($r));
            $router->post('/api/v1/domains/nameservers', static fn (HttpRequest $r): HttpResponse => $domains()->changeNameServers($r));
            $router->post('/api/v1/domains/restore', static fn (HttpRequest $r): HttpResponse => $domains()->requestRestore($r));
            $router->get('/api/v1/domains/renewal', static fn (HttpRequest $r): HttpResponse => $domains()->renewalQuote($r));
            $router->post('/api/v1/domains/renewal', static fn (HttpRequest $r): HttpResponse => $domains()->renew($r));
            $transfers = static fn (): DomainTransfersController => Resolve::get($c, DomainTransfersController::class);
            $router->get('/api/v1/domains/transfer-in', static fn (HttpRequest $r): HttpResponse => $transfers()->quote($r));
            $router->post('/api/v1/domains/transfer-in', static fn (HttpRequest $r): HttpResponse => $transfers()->place($r));
            $router->get('/api/v1/domains/transfers', static fn (HttpRequest $r): HttpResponse => $transfers()->list($r));
            $existing = static fn (): ExistingDomainClaimsController => Resolve::get($c, ExistingDomainClaimsController::class);
            $router->post('/api/v1/domains/existing', static fn (HttpRequest $r): HttpResponse => $existing()->request($r));
            $router->post('/api/v1/domains/existing/code', static fn (HttpRequest $r): HttpResponse => $existing()->confirm($r));
            $transferOut = static fn (): DomainTransferOutController => Resolve::get($c, DomainTransferOutController::class);
            $router->get('/api/v1/domains/transfer-out', static fn (HttpRequest $r): HttpResponse => $transferOut()->view($r));
            $router->post('/api/v1/domains/lock', static fn (HttpRequest $r): HttpResponse => $transferOut()->lock($r));
            $router->post('/api/v1/domains/transfer-code', static fn (HttpRequest $r): HttpResponse => $transferOut()->code($r));
            $contacts = static fn (): DomainContactsController => Resolve::get($c, DomainContactsController::class);
            $router->get('/api/v1/domains/contact', static fn (HttpRequest $r): HttpResponse => $contacts()->view($r));
            $router->post('/api/v1/domains/contact', static fn (HttpRequest $r): HttpResponse => $contacts()->change($r));
            $router->get('/api/v1/domains/auto-renew', static fn (HttpRequest $r): HttpResponse => $domains()->autoRenewStatus($r));
            $router->post('/api/v1/domains/auto-renew', static fn (HttpRequest $r): HttpResponse => $domains()->changeAutoRenew($r));
            $outside = static fn (): OutsideDomainsController => Resolve::get($c, OutsideDomainsController::class);
            $router->get('/api/v1/domains/outside', static fn (HttpRequest $r): HttpResponse => $outside()->list($r));
            $router->post('/api/v1/domains/outside', static fn (HttpRequest $r): HttpResponse => $outside()->add($r));
            $router->post('/api/v1/domains/outside/check', static fn (HttpRequest $r): HttpResponse => $outside()->check($r));
            $router->post('/api/v1/domains/outside/remove', static fn (HttpRequest $r): HttpResponse => $outside()->remove($r));
            $abuse = static fn (): AbuseReportController => Resolve::get($c, AbuseReportController::class);
            $router->get('/api/v1/abuse-reports', static fn (HttpRequest $r): HttpResponse => $abuse()->state());
            $router->post('/api/v1/abuse-reports', static fn (HttpRequest $r): HttpResponse => $abuse()->report($r));
            $support = static fn (): SupportController => Resolve::get($c, SupportController::class);
            $router->get('/api/v1/support/tickets', static fn (HttpRequest $r): HttpResponse => $support()->list($r));
            $router->get('/api/v1/support/tickets/detail', static fn (HttpRequest $r): HttpResponse => $support()->detail($r));
            $router->post('/api/v1/support/tickets', static fn (HttpRequest $r): HttpResponse => $support()->open($r));
            $router->post('/api/v1/support/tickets/reply', static fn (HttpRequest $r): HttpResponse => $support()->reply($r));
            $router->post('/api/v1/support/tickets/close', static fn (HttpRequest $r): HttpResponse => $support()->close($r));
            $dns = static fn (): DnsController => Resolve::get($c, DnsController::class);
            $router->get('/api/v1/domains/dns', static fn (HttpRequest $r): HttpResponse => $dns()->zone($r));
            $router->post('/api/v1/domains/dns/records', static fn (HttpRequest $r): HttpResponse => $dns()->addRecord($r));
            $router->post('/api/v1/domains/dns/records/update', static fn (HttpRequest $r): HttpResponse => $dns()->updateRecord($r));
            $router->post('/api/v1/domains/dns/records/delete', static fn (HttpRequest $r): HttpResponse => $dns()->deleteRecord($r));
            $router->post('/api/v1/domains/dns/email/preview', static fn (HttpRequest $r): HttpResponse => $dns()->previewEmail($r));
            $router->post('/api/v1/domains/dns/email', static fn (HttpRequest $r): HttpResponse => $dns()->setUpEmail($r));
            $router->post('/api/v1/domains/dns/hosting/preview', static fn (HttpRequest $r): HttpResponse => $dns()->previewHosting($r));
            $router->post('/api/v1/domains/dns/hosting', static fn (HttpRequest $r): HttpResponse => $dns()->setUpHosting($r));
            $payments = static fn (): PaymentsController => Resolve::get($c, PaymentsController::class);
            $router->get('/api/v1/payments/options', static fn (HttpRequest $r): HttpResponse => $payments()->options($r));
            $router->post('/api/v1/payments', static fn (HttpRequest $r): HttpResponse => $payments()->start($r));
            $router->post('/api/v1/payments/credit', static fn (HttpRequest $r): HttpResponse => $payments()->credit($r));
            $router->get('/api/v1/payments/detail', static fn (HttpRequest $r): HttpResponse => $payments()->detail($r));
            $router->post('/api/v1/payments/check', static fn (HttpRequest $r): HttpResponse => $payments()->check($r));
            $topUps = static fn (): CreditTopUpController => Resolve::get($c, CreditTopUpController::class);
            $router->get('/api/v1/credit/top-ups/options', static fn (HttpRequest $r): HttpResponse => $topUps()->options($r));
            $router->get('/api/v1/credit/top-ups', static fn (HttpRequest $r): HttpResponse => $topUps()->history($r));
            $router->post('/api/v1/credit/top-ups', static fn (HttpRequest $r): HttpResponse => $topUps()->start($r));
            $transfers = static fn (): BankTransferController => Resolve::get($c, BankTransferController::class);
            $router->get('/api/v1/credit/transfer-account', static fn (HttpRequest $r): HttpResponse => $transfers()->show($r));
            $router->post('/api/v1/credit/transfer-account', static fn (HttpRequest $r): HttpResponse => $transfers()->request($r));
            $router->controller('GET', '/api/v1/auth/session', SessionController::class, $dispatcher);
            $router->controller('GET', '/api/v1/catalogue', CatalogueController::class, $dispatcher);
            $router->controller('GET', '/api/v1/domains/search', DomainSearchController::class, $dispatcher);
        $router->controller('GET', '/api/v1/domains/prices', DomainPricesController::class, $dispatcher);
        $router->controller('POST', '/api/v1/domains/check', DomainCheckController::class, $dispatcher);
        $router->controller('GET', '/api/v1/domains/check', DomainCheckController::class, $dispatcher);
            $router->controller('POST', '/api/v1/auth/sign-out', SignOutController::class, $dispatcher);

            // The admin API: built only from AdminRoutes, every route behind the gate (§6.18).
            $gate = static fn (): AdminGate => Resolve::get($c, AdminGate::class);
            foreach (self::adminRoutes($c) as $route) {
                $router->add($route->method, $route->path, static fn (HttpRequest $r): HttpResponse => $gate()->handle($route, $r));
            }

            return $router;
        });

        $container->singleton(MiddlewareStack::class, static function (Container $c): MiddlewareStack {
            $logger = Resolve::get($c, Logger::class);
            $configuration = Resolve::get($c, Configuration::class);

            $stack = [
                // Outermost: headers apply even to error responses.
                new SecurityHeadersMiddleware(),
                new ErrorBoundaryMiddleware($logger, $configuration->get('app.debug', false) === true),
                new BodySizeLimitMiddleware(),
                new ApiWriteGuardMiddleware(self::appUrl($configuration)),
                new AdminApiGuardMiddleware(self::adminUrl($configuration)),
            ];
            if ($configuration->get('app.role') !== 'payments-web') {
                // THREAT-MODEL-IDENTITY §6.33: the customer API's role gate, before any controller.
                $stack[] = new CustomerRoleMiddleware(
                    static fn (): Sessions => Resolve::get($c, Sessions::class),
                    static fn (): AccountRoles => Resolve::get($c, AccountRoles::class),
                    $logger,
                );
            }
            $stack[] = new RouteFallbackMiddleware();

            return new MiddlewareStack(...$stack);
        });

        $container->singleton(ProblemDetailsExceptionHandler::class, static function (Container $c): ProblemDetailsExceptionHandler {
            return new ProblemDetailsExceptionHandler(Resolve::get($c, Logger::class));
        });
    }

    /** @return list<\PaxofiCloud\Http\Admin\AdminRoute> */
    public static function adminRoutes(Container $c): array
    {
        return AdminRoutes::all(
            static fn (): AdminAuthController => Resolve::get($c, AdminAuthController::class),
            static fn (): AdminEnrolmentController => Resolve::get($c, AdminEnrolmentController::class),
            static fn (): AdminStaffController => Resolve::get($c, AdminStaffController::class),
            static fn (): AdminCodeSignInController => Resolve::get($c, AdminCodeSignInController::class),
            static fn (): AdminAccountController => Resolve::get($c, AdminAccountController::class),
            static fn (): AdminProviderConnectionsController => Resolve::get($c, AdminProviderConnectionsController::class),
            static fn (): AdminDomainCostsController => Resolve::get($c, AdminDomainCostsController::class),
            static fn (): AdminAuditLogController => Resolve::get($c, AdminAuditLogController::class),
            static fn (): AdminSessionsController => Resolve::get($c, AdminSessionsController::class),
            static fn (): AdminDomainExtensionsController => Resolve::get($c, AdminDomainExtensionsController::class),
            static fn (): AdminTaxRatesController => Resolve::get($c, AdminTaxRatesController::class),
            static fn (): AdminDomainSearchController => Resolve::get($c, AdminDomainSearchController::class),
            static fn (): AdminCatalogueSettingsController => Resolve::get($c, AdminCatalogueSettingsController::class),
            static fn (): AdminPaymentFeesController => Resolve::get($c, AdminPaymentFeesController::class),
            static fn (): AdminOrdersController => Resolve::get($c, AdminOrdersController::class),
            static fn (): AdminGo54ApiCheckController => Resolve::get($c, AdminGo54ApiCheckController::class),
            static fn (): AdminRefundsController => Resolve::get($c, AdminRefundsController::class),
            static fn (): AdminSellerDetailsController => Resolve::get($c, AdminSellerDetailsController::class),
            static fn (): AdminGatewayChecksController => Resolve::get($c, AdminGatewayChecksController::class),
            static fn (): AdminOrderCancelController => Resolve::get($c, AdminOrderCancelController::class),
            static fn (): AdminProvisioningJobsController => Resolve::get($c, AdminProvisioningJobsController::class),
            static fn (): AdminEmailDeliveriesController => Resolve::get($c, AdminEmailDeliveriesController::class),
            static fn (): AdminServiceStatusController => Resolve::get($c, AdminServiceStatusController::class),
            static fn (): AdminMfaResetsController => Resolve::get($c, AdminMfaResetsController::class),
            static fn (): AdminOperatingSwitchesController => Resolve::get($c, AdminOperatingSwitchesController::class),
            static fn (): AdminCustomerDnsController => Resolve::get($c, AdminCustomerDnsController::class),
            static fn (): AdminHostingController => Resolve::get($c, AdminHostingController::class),
            static fn (): AdminExistingDomainsController => Resolve::get($c, AdminExistingDomainsController::class),
            static fn (): AdminCustomerCreditController => Resolve::get($c, AdminCustomerCreditController::class),
            static fn (): AdminNotificationsController => Resolve::get($c, AdminNotificationsController::class),
            static fn (): AdminSupportController => Resolve::get($c, AdminSupportController::class),
            static fn (): AdminReconciliationController => Resolve::get($c, AdminReconciliationController::class),
            static fn (): AdminCustomerCountsController => Resolve::get($c, AdminCustomerCountsController::class),
            static fn (): AdminAttentionCountsController => Resolve::get($c, AdminAttentionCountsController::class),
            static fn (): AdminManualCreditsController => Resolve::get($c, AdminManualCreditsController::class),
            static fn (): AdminAbuseReportsController => Resolve::get($c, AdminAbuseReportsController::class),
        );
    }

    private static function adminUrl(Configuration $configuration): string
    {
        $url = $configuration->get('app.admin_url');

        return is_string($url) ? $url : '';
    }

    private static function appUrl(Configuration $configuration): string
    {
        $url = $configuration->get('app.url');

        return is_string($url) ? $url : '';
    }

    public function boot(Application $application): void
    {
    }
}
