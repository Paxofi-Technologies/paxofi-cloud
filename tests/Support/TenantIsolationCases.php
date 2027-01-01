<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

/**
 * Every signed-in customer route, either with a request that names another
 * account's object or with the reason it names none (THREAT-MODEL-IDENTITY
 * §6.7, T-35 to T-37). TenantIsolationCoverageTest compares this list with
 * CustomerRoutes, so a new route cannot ship without being placed here;
 * TenantIsolationRouteTest sends the requests.
 */
final class TenantIsolationCases
{
    public const string PASSWORD = 'correct horse battery staple';

    private const array CONTACT = [
        'full_name' => 'Mallory Test', 'address_line1' => '9 Other Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000001',
    ];
    private const array GOOGLE = ['domain_id' => '{domain}', 'provider' => 'google'];

    /**
     * Route => the query (GET) or body (POST). A whole value in braces is the
     * object of the other account that the test puts there.
     */
    public const array NAMES_AN_OBJECT = [
        'GET /api/v1/orders/detail' => ['id' => '{order}'],
        'GET /api/v1/orders/invoice' => ['id' => '{order}'],
        'GET /api/v1/orders/invoice/pdf' => ['id' => '{order}'],
        'GET /api/v1/orders/credit-note/pdf' => ['id' => '{credit_note}'],
        'POST /api/v1/orders/cancel' => ['order_id' => '{unpaid}'],
        'GET /api/v1/payments/options' => ['order_id' => '{unpaid}'],
        'GET /api/v1/payments/detail' => ['id' => '{payment}'],
        'POST /api/v1/payments' => ['order_id' => '{unpaid}', 'gateway' => 'paystack'],
        'POST /api/v1/payments/credit' => ['order_id' => '{unpaid}'],
        'POST /api/v1/payments/check' => ['payment_id' => '{payment}'],
        'POST /api/v1/cart/remove' => ['id' => '{cart_item}'],
        'GET /api/v1/checkout/review' => ['id' => '{review}'],
        'POST /api/v1/checkout/orders' => ['review_id' => '{review}', 'accept_terms' => true, 'contact_consent' => true],
        'GET /api/v1/hosting/change' => ['service_id' => '{service}'],
        'POST /api/v1/hosting/change' => ['service_id' => '{service}', 'plan' => 'business'],
        'POST /api/v1/hosting/change/confirm' => ['service_id' => '{service}', 'change' => '{order}', 'pay' => 0, 'credit' => 0, 'accept_terms' => true],
        'POST /api/v1/hosting/renewal' => ['service_id' => '{service}', 'renew' => false],
        'POST /api/v1/hosting/renewal-credit' => ['service_id' => '{service}', 'enabled' => true, 'accept_terms' => true],
        'GET /api/v1/hosting/comeback' => ['service_id' => '{ended}'],
        'POST /api/v1/hosting/comeback' => ['service_id' => '{ended}', 'total' => 1],
        'POST /api/v1/hosting/open' => ['service_id' => '{service}', 'app' => 'cpanel'],
        'POST /api/v1/hosting/open/result' => ['request' => '{opening}', 'key' => 'AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='],
        'POST /api/v1/domains/privacy' => ['domain_id' => '{domain}', 'privacy' => 'public', 'consent' => true],
        'POST /api/v1/domains/nameservers' => ['domain_id' => '{domain}', 'nameservers' => ['ns1.other.example', 'ns2.other.example'], 'password' => self::PASSWORD],
        'POST /api/v1/domains/restore' => ['domain_id' => '{domain}'],
        'GET /api/v1/domains/renewal' => ['domain_id' => '{domain}'],
        'POST /api/v1/domains/renewal' => ['domain_id' => '{domain}', 'accept_terms' => true],
        'GET /api/v1/domains/transfer-out' => ['domain_id' => '{domain}'],
        'POST /api/v1/domains/lock' => ['domain_id' => '{domain}', 'locked' => false, 'password' => self::PASSWORD],
        'POST /api/v1/domains/transfer-code' => ['domain_id' => '{domain}', 'password' => self::PASSWORD],
        'GET /api/v1/domains/contact' => ['domain_id' => '{domain}'],
        'POST /api/v1/domains/contact' => ['domain_id' => '{domain}', 'contact' => self::CONTACT, 'contact_consent' => true, 'password' => self::PASSWORD],
        'POST /api/v1/domains/existing/code' => ['claim_id' => '{claim}', 'code' => '246810'],
        'POST /api/v1/domains/auto-renew' => ['domain_id' => '{domain}', 'enabled' => true, 'accept_terms' => true],
        'GET /api/v1/domains/dns' => ['domain_id' => '{domain}'],
        'POST /api/v1/domains/dns/records' => ['domain_id' => '{domain}', 'name' => 'evil', 'type' => 'A', 'value' => '192.0.2.66', 'ttl' => 3600],
        'POST /api/v1/domains/dns/records/update' => ['domain_id' => '{domain}', 'record_id' => '{record}', 'name' => 'www', 'type' => 'A', 'value' => '192.0.2.66', 'ttl' => 3600],
        'POST /api/v1/domains/dns/records/delete' => ['domain_id' => '{domain}', 'record_id' => '{record}'],
        'POST /api/v1/domains/dns/email/preview' => self::GOOGLE,
        'POST /api/v1/domains/dns/email' => self::GOOGLE + ['plan' => '{plan}', 'replace' => true],
        'POST /api/v1/domains/dns/hosting/preview' => ['domain_id' => '{domain}'],
        'POST /api/v1/domains/dns/hosting' => ['domain_id' => '{domain}', 'mail' => true, 'plan' => '{plan}', 'replace' => true],
        'POST /api/v1/domains/outside/check' => ['id' => '{outside}'],
        'POST /api/v1/domains/outside/remove' => ['id' => '{outside}'],
        'GET /api/v1/support/tickets/detail' => ['id' => '{ticket}'],
        'POST /api/v1/support/tickets/reply' => ['id' => '{ticket}', 'message' => 'Any news?'],
        'POST /api/v1/support/tickets/close' => ['id' => '{ticket}'],
        'POST /api/v1/notifications/read' => ['id' => '{notice}'],
        'POST /api/v1/account/sessions/revoke' => ['id' => '{session}', 'password' => self::PASSWORD],
    ];

    /** Routes that do not answer 404 for an object that is not there, and what they do instead. */
    public const array NOT_404 = [
        // An opening that is not the caller's reads as one that ran out (HO-16).
        'POST /api/v1/hosting/open/result' => 200,
        // The same words for a wrong code and an unknown request (E-04).
        'POST /api/v1/domains/existing/code' => 422,
    ];

    /** Route => why it cannot name another account's object. */
    public const array NAMES_NO_OBJECT = [
        'GET /api/v1/auth/session' => 'the session itself',
        'POST /api/v1/auth/sign-out' => 'the session itself',
        'GET /api/v1/account/mfa' => 'the session\'s identity',
        'POST /api/v1/account/mfa/totp/setup' => 'the session\'s identity',
        'POST /api/v1/account/mfa/totp/confirm' => 'the session\'s identity',
        'POST /api/v1/account/mfa/recovery-codes' => 'the session\'s identity',
        'POST /api/v1/account/mfa/disable' => 'the session\'s identity',
        'GET /api/v1/account/mfa/reset' => 'the session\'s identity',
        'POST /api/v1/account/mfa/reset/cancel' => 'the session\'s identity',
        'GET /api/v1/account/activity' => 'the session\'s identity',
        'GET /api/v1/account/sessions' => 'the session\'s identity',
        'POST /api/v1/account/sessions/revoke-others' => 'the session\'s identity',
        'POST /api/v1/account/email' => 'the session\'s identity',
        'GET /api/v1/notifications' => 'the session\'s identity',
        'GET /api/v1/orders' => 'a list of the session\'s account',
        'GET /api/v1/domains' => 'a list of the session\'s account',
        'GET /api/v1/domains/outside' => 'a list of the session\'s account',
        'GET /api/v1/support/tickets' => 'a list of the session\'s account',
        'POST /api/v1/support/tickets' => 'a service of the account; another account\'s is refused like an unknown one (SU-3, SupportIntegrationTest)',
        'GET /api/v1/domains/transfers' => 'a list of the session\'s account',
        'GET /api/v1/domains/auto-renew' => 'a list of the session\'s account',
        'GET /api/v1/hosting/services' => 'a list of the session\'s account',
        'GET /api/v1/hosting/renewal-credit' => 'a list of the session\'s account',
        'GET /api/v1/credit/top-ups' => 'a list of the session\'s account',
        'GET /api/v1/credit/top-ups/options' => 'an amount only',
        'POST /api/v1/credit/top-ups' => 'an amount and a gateway only',
        'GET /api/v1/credit/transfer-account' => 'the session\'s account',
        'POST /api/v1/credit/transfer-account' => 'nothing; the session\'s account',
        'GET /api/v1/account/billing' => 'the session\'s account',
        'POST /api/v1/account/billing' => 'the session\'s account',
        'GET /api/v1/cart' => 'the session\'s account',
        'POST /api/v1/cart/domains' => 'a domain name to buy; held names are refused for everyone',
        'POST /api/v1/cart/hosting' => 'a plan and a domain name; ownership is proved at checkout (HO-8)',
        'GET /api/v1/hosting/plans' => 'the catalogue and the account\'s own domains',
        'GET /api/v1/hosting/domain-proof' => 'a domain name; the proof is kept per account',
        'POST /api/v1/hosting/domain-proof' => 'a domain name; the proof is kept per account',
        'POST /api/v1/checkout/review' => 'the account\'s own cart',
        'GET /api/v1/domains/transfer-in' => 'a domain name; another account\'s name reads as unavailable (PV-259)',
        'POST /api/v1/domains/transfer-in' => 'a domain name; another account\'s name reads as unavailable (PV-259)',
        'POST /api/v1/domains/outside' => 'a domain name; the answer never says that another account added it (PV-404)',
        'POST /api/v1/domains/existing' => 'a domain name; the answer never says whose it is (ED-10)',
    ];
}
