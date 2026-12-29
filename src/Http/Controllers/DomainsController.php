<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenew;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenewRefused;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServers;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServersRefused;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacy;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyRefused;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewal;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewalRefused;
use PaxofiCloud\Application\Domains\Restore\DomainRestoreRefused;
use PaxofiCloud\Application\Domains\Restore\DomainRestoreRequests;
use PaxofiCloud\Application\Identity\Mfa\InvalidMfaInput;
use PaxofiCloud\Application\Identity\Mfa\MfaNotEnabled;
use PaxofiCloud\Application\Identity\Mfa\MfaSettings;
use PaxofiCloud\Application\Identity\Mfa\MfaThrottled;
use PaxofiCloud\Application\Identity\Mfa\MfaUnavailable;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * The customer's registered domains (THREAT-MODEL-PROVISIONING.md PV-114):
 *   GET  /api/v1/domains?page=                         name, expiry, privacy, any change waiting
 *   POST /api/v1/domains/privacy {domain_id, privacy, consent}   ask for a privacy change
 *   GET  /api/v1/domains/renewal?domain_id=           the renewal quote (PV-148)
 *   POST /api/v1/domains/renewal {domain_id, accept_terms} + Idempotency-Key   place a renewal order (PV-140)
 *   POST /api/v1/domains/nameservers {domain_id, nameservers, password, code|recovery_code}   change name servers (PV-166)
 *   POST /api/v1/domains/restore {domain_id}           ask staff to restore an expired domain (PV-229)
 *   GET  /api/v1/domains/auto-renew?page=              credit and auto-renew state for a page of domains (PV-243)
 *   POST /api/v1/domains/auto-renew {domain_id, enabled, accept_terms}   turn auto-renew from credit on or off (PV-236)
 * Scoped by the session's account in SQL; another account's domain is 404,
 * the same as an unknown id. The POST needs the CSRF token.
 */
final readonly class DomainsController
{
    public function __construct(
        private DomainPrivacy $privacy,
        private Sessions $sessions,
        private ?DomainRenewal $renewal = null,
        private ?DomainNameServers $nameServers = null,
        private ?MfaSettings $stepUp = null,
        private ?DomainRestoreRequests $restore = null,
        private ?DomainAutoRenew $autoRenew = null,
    ) {
    }

    public function renewalQuote(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $id = $request->query()['domain_id'] ?? null;
        if (!is_string($id) || $this->renewal === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            return self::json(200, ['renewal' => $this->renewal->quote($session->accountId, $id)]);
        } catch (DomainRenewalRefused $e) {
            return self::renewalRefused($request, $e);
        }
    }

    public function renew(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        // PV-140: the body names the domain and the terms, nothing else.
        if ($data === null || $this->renewal === null || array_diff(array_keys($data), ['domain_id', 'accept_terms']) !== []
            || !is_string($data['domain_id'] ?? null) || !is_bool($data['accept_terms'] ?? null)) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $placed = $this->renewal->place(
                $session->identityId,
                $session->accountId,
                $data['domain_id'],
                $data['accept_terms'],
                (string) $request->header('idempotency-key'),
                RequestClient::of($request),
            );
        } catch (DomainRenewalRefused $e) {
            return self::renewalRefused($request, $e);
        }

        return self::json($placed['replayed'] ? 200 : 201, [
            'order_id' => $placed['order_id'],
            'order_number' => $placed['order_number'],
            'invoice_number' => $placed['invoice_number'],
            'status' => 'pending_payment',
        ]);
    }

    private static function renewalRefused(HttpRequest $request, DomainRenewalRefused $e): HttpResponse
    {
        $status = match ($e->reason) {
            DomainRenewalRefused::NOT_FOUND => 404,
            DomainRenewalRefused::NOT_ALLOWED => 403,
            DomainRenewalRefused::KEY_INVALID => 400,
            DomainRenewalRefused::TOO_MANY, DomainRenewalRefused::BUSY => 429,
            DomainRenewalRefused::PENDING, DomainRenewalRefused::KEY_REUSED, DomainRenewalRefused::CONTACT_SUPPORT => 409,
            default => 422,
        };
        $headers = $status === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [];

        return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $headers);
    }

    public function list(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $page = $request->query()['page'] ?? '1';
        if (!is_string($page) || preg_match('/^[1-9][0-9]{0,3}$/', $page) !== 1) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        $domains = $this->privacy->list($session->accountId, (int) $page);

        return self::json(200, [
            'domains' => array_map(static fn (OwnedDomain $d): array => $d->toArray(), $domains),
            'page' => (int) $page,
            'more' => count($domains) === DomainPrivacy::PAGE_SIZE,
        ]);
    }

    public function changePrivacy(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $domain = $this->privacy->request($session->identityId, $session->accountId, RequestClient::of($request), $data);
        } catch (DomainPrivacyRefused $e) {
            $status = match ($e->reason) {
                DomainPrivacyRefused::INVALID => 400,
                DomainPrivacyRefused::NOT_FOUND => 404,
                DomainPrivacyRefused::PENDING, DomainPrivacyRefused::UNCHANGED, DomainPrivacyRefused::UNAVAILABLE, DomainPrivacyRefused::SUSPENDED => 409,
                DomainPrivacyRefused::TOO_MANY => 429,
                default => 422,
            };
            $headers = $status === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [];

            return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $headers);
        }

        return self::json(202, ['domain' => $domain->toArray()]);
    }

    /**
     * PV-166: a fresh password and code first (two-step verification must be
     * on, PV-393), exactly as for signing out another device; then PV-165 to PV-169.
     */
    public function changeNameServers(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        if ($this->nameServers === null || $this->stepUp === null) {
            return ProblemDetails::response(404, 'not_found', RequestId::of($request));
        }
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        $client = RequestClient::of($request);
        $proof = array_intersect_key($data, ['password' => true, 'code' => true, 'recovery_code' => true]);
        $input = array_diff_key($data, $proof);
        try {
            $this->stepUp->domainStepUp($session->identityId, $proof, $client, 'change_nameservers');
        } catch (InvalidMfaInput $e) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request), errors: $e->errors);
        } catch (MfaThrottled $e) {
            return ProblemDetails::response(429, 'too_many_attempts', RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfterSeconds]);
        } catch (MfaUnavailable) {
            return ProblemDetails::response(503, 'mfa_unavailable', RequestId::of($request));
        } catch (MfaNotEnabled) {
            // PV-393: name server changes need two-step verification on, unless staff allow password-only changes.
            return ProblemDetails::response(403, 'two_step_required', RequestId::of($request));
        }
        try {
            $domain = $this->nameServers->request($session->identityId, $session->accountId, $client, $input);
        } catch (DomainNameServersRefused $e) {
            $status = match ($e->reason) {
                DomainNameServersRefused::MALFORMED => 400,
                DomainNameServersRefused::NOT_FOUND => 404,
                DomainNameServersRefused::PENDING, DomainNameServersRefused::UNCHANGED, DomainNameServersRefused::UNAVAILABLE, DomainNameServersRefused::SUSPENDED,
                DomainNameServersRefused::RECENT_EMAIL_CHANGE, DomainNameServersRefused::RECENT_RECOVERY => 409,
                DomainNameServersRefused::TOO_MANY => 429,
                default => 422,
            };
            $headers = $status === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [];

            return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $headers);
        }

        return self::json(202, ['domain' => $domain->toArray()]);
    }

    /** PV-229, PV-230: the body names the domain and nothing else; a repeat returns the first request. */
    public function requestRestore(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null || $this->restore === null || array_keys($data) !== ['domain_id'] || !is_string($data['domain_id'])) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $result = $this->restore->request($session->identityId, $session->accountId, $data['domain_id'], RequestClient::of($request));
        } catch (DomainRestoreRefused $e) {
            $status = match ($e->reason) {
                DomainRestoreRefused::MALFORMED => 400,
                DomainRestoreRefused::NOT_FOUND => 404,
                DomainRestoreRefused::NOT_OFFERED => 409,
                DomainRestoreRefused::TOO_MANY => 429,
                default => 422,
            };
            $headers = $status === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [];

            return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $headers);
        }

        return self::json($result['replayed'] ? 200 : 201, ['domain' => $result['domain']->toArray(), 'replayed' => $result['replayed']]);
    }

    /** PV-243: the same page of domains as the list, with the credit balance and each domain's auto-renew state. */
    public function autoRenewStatus(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $page = $request->query()['page'] ?? '1';
        if ($this->autoRenew === null || !is_string($page) || preg_match('/^[1-9][0-9]{0,3}$/', $page) !== 1) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }

        return self::json(200, ['auto_renew' => $this->autoRenew->view($session->accountId, $this->privacy->list($session->accountId, (int) $page))]);
    }

    /** PV-236: the body names the domain, on or off and the terms, nothing else. */
    public function changeAutoRenew(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null || $this->autoRenew === null || array_diff(array_keys($data), ['domain_id', 'enabled', 'accept_terms']) !== []
            || !is_string($data['domain_id'] ?? null) || !is_bool($data['enabled'] ?? null) || !is_bool($data['accept_terms'] ?? false)) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $result = $this->autoRenew->change(
                $session->identityId,
                $session->accountId,
                $data['domain_id'],
                $data['enabled'],
                $data['accept_terms'] ?? false,
                RequestClient::of($request),
            );
        } catch (DomainAutoRenewRefused $e) {
            $status = match ($e->reason) {
                DomainAutoRenewRefused::MALFORMED => 400,
                DomainAutoRenewRefused::NOT_ALLOWED => 403,
                DomainAutoRenewRefused::NOT_FOUND => 404,
                DomainAutoRenewRefused::UNAVAILABLE => 409,
                DomainAutoRenewRefused::TOO_MANY => 429,
                default => 422,
            };
            $headers = $status === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [];

            return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $headers);
        }

        return self::json(200, ['domain_id' => $result['domain_id'], 'enabled' => $result['enabled'], 'changed' => $result['changed']]);
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): HttpResponse
    {
        return new Response(
            $status,
            ['content-type' => 'application/json', 'cache-control' => 'no-store'],
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
