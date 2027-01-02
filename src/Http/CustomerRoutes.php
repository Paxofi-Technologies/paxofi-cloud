<?php

declare(strict_types=1);

namespace PaxofiCloud\Http;

use PaxofiCloud\Domain\Identity\CustomerPermission;

/**
 * Every customer API route and its one access rule (THREAT-MODEL-IDENTITY
 * §6.33, T-67). CustomerRouteCoverageTest checks this table against the
 * routes HttpProvider registers; CustomerRoleMiddleware answers 404 for an
 * `/api/v1` route that is not here.
 */
final class CustomerRoutes
{
    /** No session needed. */
    public const string PUBLIC = 'public';

    /** A session, any role: the route only touches the caller's own identity. */
    public const string PERSONAL = 'personal';

    /** @var array<string, string> "METHOD /path" => PUBLIC, PERSONAL or a CustomerPermission value */
    public const array RULES = [
        'POST /api/v1/auth/register' => self::PUBLIC,
        'POST /api/v1/auth/verify-email' => self::PUBLIC,
        'POST /api/v1/auth/resend-verification' => self::PUBLIC,
        'POST /api/v1/auth/password-reset/request' => self::PUBLIC,
        'POST /api/v1/auth/password-reset' => self::PUBLIC,
        'POST /api/v1/auth/email-change/confirm' => self::PUBLIC,
        'POST /api/v1/auth/email-change/revert' => self::PUBLIC,
        'POST /api/v1/auth/mfa-reset/cancel' => self::PUBLIC,
        'GET /api/v1/auth/challenge' => self::PUBLIC,
        'POST /api/v1/auth/sign-in' => self::PUBLIC,
        'POST /api/v1/auth/sign-in/mfa' => self::PUBLIC,
        'GET /api/v1/catalogue' => self::PUBLIC,
        'GET /api/v1/domains/search' => self::PUBLIC,
        'GET /api/v1/domains/prices' => self::PUBLIC,
        'POST /api/v1/domains/check' => self::PUBLIC,
        'GET /api/v1/domains/check' => self::PUBLIC,
        // THREAT-MODEL-ABUSE-REPORTS.md AB-2: no account is needed to report abuse.
        'GET /api/v1/abuse-reports' => self::PUBLIC,
        'POST /api/v1/abuse-reports' => self::PUBLIC,

        'GET /api/v1/auth/session' => self::PERSONAL,
        'POST /api/v1/auth/sign-out' => self::PERSONAL,
        'GET /api/v1/account/mfa' => self::PERSONAL,
        'POST /api/v1/account/mfa/totp/setup' => self::PERSONAL,
        'POST /api/v1/account/mfa/totp/confirm' => self::PERSONAL,
        'POST /api/v1/account/mfa/recovery-codes' => self::PERSONAL,
        'POST /api/v1/account/mfa/disable' => self::PERSONAL,
        'GET /api/v1/account/activity' => self::PERSONAL,
        'GET /api/v1/notifications' => self::PERSONAL,
        'POST /api/v1/notifications/read' => self::PERSONAL,
        'GET /api/v1/account/sessions' => self::PERSONAL,
        'POST /api/v1/account/sessions/revoke' => self::PERSONAL,
        'POST /api/v1/account/sessions/revoke-others' => self::PERSONAL,
        'POST /api/v1/account/email' => self::PERSONAL,
        'GET /api/v1/account/mfa/reset' => self::PERSONAL,
        'POST /api/v1/account/mfa/reset/cancel' => self::PERSONAL,

        'GET /api/v1/orders' => 'orders.view',
        'GET /api/v1/orders/detail' => 'orders.view',
        'GET /api/v1/domains' => 'domains.view',
        'GET /api/v1/orders/invoice' => 'billing.view',
        'GET /api/v1/orders/invoice/pdf' => 'billing.view',
        'GET /api/v1/orders/credit-note/pdf' => 'billing.view',
        'GET /api/v1/account/billing' => 'billing.view',
        'GET /api/v1/payments/options' => 'billing.view',
        'GET /api/v1/payments/detail' => 'billing.view',
        'POST /api/v1/payments' => 'payments.make',
        'POST /api/v1/payments/credit' => 'payments.make',
        'POST /api/v1/payments/check' => 'payments.make',
        // Topping up account credit (payments TF-2).
        'GET /api/v1/credit/top-ups/options' => 'payments.make',
        'GET /api/v1/credit/top-ups' => 'billing.view',
        'POST /api/v1/credit/top-ups' => 'payments.make',
        // Bank transfer accounts (payments BT-1).
        'GET /api/v1/credit/transfer-account' => 'payments.make',
        'POST /api/v1/credit/transfer-account' => 'payments.make',
        'GET /api/v1/cart' => 'orders.place',
        'POST /api/v1/cart/domains' => 'orders.place',
        'POST /api/v1/cart/remove' => 'orders.place',
        // THREAT-MODEL-HOSTING.md HO-7, HO-8: choosing a plan and proving a domain are buying.
        'GET /api/v1/hosting/plans' => 'orders.place',
        'POST /api/v1/cart/hosting' => 'orders.place',
        'GET /api/v1/hosting/domain-proof' => 'orders.place',
        'POST /api/v1/hosting/domain-proof' => 'orders.place',
        // HO-16, HO-33: every member sees the hosting; owners, admins and technical members open it.
        'GET /api/v1/hosting/services' => 'hosting.view',
        // HO-41: changing plan also needs orders.place, checked in the service.
        'GET /api/v1/hosting/change' => 'hosting.manage',
        'POST /api/v1/hosting/change' => 'hosting.manage',
        'POST /api/v1/hosting/change/confirm' => 'hosting.manage',
        'POST /api/v1/hosting/renewal' => 'hosting.manage',
        // HO-46: it authorises future payments.
        'GET /api/v1/hosting/renewal-credit' => 'payments.make',
        'POST /api/v1/hosting/renewal-credit' => 'payments.make',
        // HO-85: it makes an invoice.
        'GET /api/v1/hosting/comeback' => 'payments.make',
        'POST /api/v1/hosting/comeback' => 'payments.make',
        'POST /api/v1/hosting/open' => 'hosting.manage',
        'POST /api/v1/hosting/open/result' => 'hosting.manage',
        'POST /api/v1/checkout/review' => 'orders.place',
        'GET /api/v1/checkout/review' => 'orders.place',
        'POST /api/v1/checkout/orders' => 'orders.place',
        'POST /api/v1/orders/cancel' => 'orders.cancel',
        'POST /api/v1/domains/privacy' => 'domains.manage',
        // Provisioning PV-166: plus a fresh step-up in the controller.
        'POST /api/v1/domains/nameservers' => 'domains.manage',
        // PV-229: asking staff to restore an expired domain.
        'POST /api/v1/domains/restore' => 'domains.manage',
        // Renewal (provisioning PV-140): the quote is read-only; placing it is an order.
        'GET /api/v1/domains/renewal' => 'domains.view',
        'POST /api/v1/domains/renewal' => 'orders.place',
        // Transfer in (provisioning PV-258): quoting and placing are buying; the list is read-only.
        'GET /api/v1/domains/transfer-in' => 'orders.place',
        'POST /api/v1/domains/transfer-in' => 'orders.place',
        // THREAT-MODEL-PROVISIONING.md PV-273: lock, unlock and transfer code; unlock and code also need a step-up.
        'GET /api/v1/domains/transfer-out' => 'domains.view',
        'POST /api/v1/domains/lock' => 'domains.manage',
        'POST /api/v1/domains/transfer-code' => 'domains.manage',
        // Provisioning PV-389: read by members who manage domains. A change is for the owner or an admin, checked again in DomainContacts (PV-322).
        'GET /api/v1/domains/contact' => 'domains.manage',
        'POST /api/v1/domains/contact' => 'domains.manage',
        'GET /api/v1/domains/transfers' => 'domains.view',
        // THREAT-MODEL-EXISTING-DOMAINS.md ED-10: a code to the domain owner's email.
        'POST /api/v1/domains/existing' => 'domains.manage',
        'POST /api/v1/domains/existing/code' => 'domains.manage',
        // Auto-renew from credit (provisioning PV-236, PV-243): turning it on authorises future payments.
        'GET /api/v1/domains/auto-renew' => 'domains.view',
        'POST /api/v1/domains/auto-renew' => 'payments.make',
        // DNS records (domain management DM-2): every member reads, owners, admins and technical members change.
        'GET /api/v1/domains/dns' => 'domains.view',
        'POST /api/v1/domains/dns/records' => 'domains.manage',
        'POST /api/v1/domains/dns/records/update' => 'domains.manage',
        'POST /api/v1/domains/dns/records/delete' => 'domains.manage',
        // Provisioning PV-366: email set-up, shown first and then applied.
        'POST /api/v1/domains/dns/email/preview' => 'domains.manage',
        'POST /api/v1/domains/dns/email' => 'domains.manage',
        'POST /api/v1/domains/dns/hosting/preview' => 'domains.manage',
        'POST /api/v1/domains/dns/hosting' => 'domains.manage',
        // Provisioning §4.51: domains registered elsewhere whose DNS is kept with us.
        'GET /api/v1/domains/outside' => 'domains.view',
        'POST /api/v1/domains/outside' => 'domains.manage',
        'POST /api/v1/domains/outside/check' => 'domains.manage',
        'POST /api/v1/domains/outside/remove' => 'domains.manage',
        // THREAT-MODEL-SUPPORT.md SU-1.
        'GET /api/v1/support/tickets' => 'support.view',
        'GET /api/v1/support/tickets/detail' => 'support.view',
        'POST /api/v1/support/tickets' => 'support.manage',
        'POST /api/v1/support/tickets/reply' => 'support.manage',
        'POST /api/v1/support/tickets/close' => 'support.manage',
        'POST /api/v1/account/billing' => 'account.billing_details',
    ];

    /** The rule for a request, or null when the route is not in the table. HEAD follows GET. */
    public static function rule(string $method, string $path): ?string
    {
        $method = $method === 'HEAD' ? 'GET' : $method;

        return self::RULES[$method . ' ' . $path] ?? null;
    }

    public static function permission(string $rule): ?CustomerPermission
    {
        return CustomerPermission::tryFrom($rule);
    }
}
