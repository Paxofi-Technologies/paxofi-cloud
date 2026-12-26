<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Hosting\HostingComeback;
use PaxofiCloud\Application\Hosting\HostingCreditRenewal;
use PaxofiCloud\Application\Hosting\HostingPlanChanges;
use PaxofiCloud\Application\Hosting\HostingRenewalChoice;
use PaxofiCloud\Application\Hosting\PlanChangeRefused;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Changing a hosting plan (THREAT-MODEL-HOSTING.md HO-40 to HO-43):
 *   GET  /api/v1/hosting/change?service_id=            plans, prices and the change under way
 *   POST /api/v1/hosting/change {service_id, plan}     checks whether the plan fits
 *   POST /api/v1/hosting/change/confirm {service_id, change, pay, credit, accept_terms}
 * and choosing whether it renews (HO-56):
 *   POST /api/v1/hosting/renewal {service_id, renew}
 * and paying the renewal from account credit (HO-46):
 *   GET  /api/v1/hosting/renewal-credit                credit, terms and which services have it on
 *   POST /api/v1/hosting/renewal-credit {service_id, enabled, accept_terms}
 * and getting hosting back that has ended (HO-85):
 *   GET  /api/v1/hosting/comeback?service_id=          what it costs
 *   POST /api/v1/hosting/comeback {service_id, total}  makes the invoice
 */
final readonly class HostingPlanChangeController
{
    public function __construct(private HostingPlanChanges $changes, private HostingRenewalChoice $renewal, private HostingCreditRenewal $credit, private HostingComeback $comeback, private Sessions $sessions)
    {
    }

    public function options(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return self::json(200, $this->changes->options($session->accountId, $request->query()['service_id'] ?? null));
        } catch (PlanChangeRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function ask(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return self::json(202, $this->changes->ask($session->identityId, $session->accountId, JsonBody::object($request) ?? []));
        } catch (PlanChangeRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function confirm(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return self::json(200, $this->changes->confirm($session->identityId, $session->accountId, RequestClient::of($request), JsonBody::object($request) ?? []));
        } catch (PlanChangeRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function renewal(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return self::json(200, $this->renewal->choose($session->identityId, $session->accountId, RequestClient::of($request), JsonBody::object($request) ?? []));
        } catch (PlanChangeRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function credit(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);

        return $session instanceof HttpResponse ? $session : self::json(200, $this->credit->view($session->accountId));
    }

    public function changeCredit(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return self::json(200, $this->credit->change($session->identityId, $session->accountId, RequestClient::of($request), JsonBody::object($request) ?? []));
        } catch (PlanChangeRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function comeback(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return self::json(200, $this->comeback->quote($session->identityId, $session->accountId, $request->query()['service_id'] ?? null));
        } catch (PlanChangeRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function askComeback(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return self::json(200, $this->comeback->ask($session->identityId, $session->accountId, RequestClient::of($request), JsonBody::object($request) ?? []));
        } catch (PlanChangeRefused $e) {
            return self::refused($request, $e);
        }
    }

    private static function refused(HttpRequest $request, PlanChangeRefused $e): HttpResponse
    {
        $status = match ($e->reason) {
            PlanChangeRefused::MALFORMED => 400,
            PlanChangeRefused::NOT_ALLOWED => 403,
            PlanChangeRefused::NOT_FOUND => 404,
            PlanChangeRefused::TERMS_REQUIRED => 422,
            PlanChangeRefused::TOO_MANY => 429,
            default => 409,
        };

        return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $e->retryAfter > 0 ? ['retry-after' => (string) $e->retryAfter] : []);
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): HttpResponse
    {
        return new Response($status, ['content-type' => 'application/json', 'cache-control' => 'no-store'], json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
