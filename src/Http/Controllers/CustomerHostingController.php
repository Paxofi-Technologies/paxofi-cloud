<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Hosting\CustomerHosting;
use PaxofiCloud\Application\Hosting\HostingOpenRefused;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * My hosting (THREAT-MODEL-HOSTING.md HO-16, HO-18):
 *   GET  /api/v1/hosting/services                       the account's hosting
 *   POST /api/v1/hosting/open {service_id, app}         ask for a one-time link; answers with a request and a key
 *   POST /api/v1/hosting/open/result {request, key}     waiting, failed, or the link, once
 * The key travels in the body, never in an address a log would keep.
 */
final readonly class CustomerHostingController
{
    public function __construct(private CustomerHosting $hosting, private Sessions $sessions)
    {
    }

    public function services(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }

        return self::json(200, ['services' => $this->hosting->overview($session->accountId)]);
    }

    public function open(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return self::json(202, $this->hosting->open($session->identityId, $session->accountId, RequestClient::of($request), JsonBody::object($request) ?? []));
        } catch (HostingOpenRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function result(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return self::json(200, $this->hosting->result($session->identityId, $session->accountId, RequestClient::of($request), JsonBody::object($request) ?? []));
        } catch (HostingOpenRefused $e) {
            return self::refused($request, $e);
        }
    }

    private static function refused(HttpRequest $request, HostingOpenRefused $e): HttpResponse
    {
        $status = match ($e->reason) {
            HostingOpenRefused::MALFORMED => 400,
            HostingOpenRefused::NOT_FOUND => 404,
            HostingOpenRefused::TOO_MANY => 429,
            HostingOpenRefused::NOT_ACTIVE => 409,
        };

        return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $e->retryAfter > 0 ? ['retry-after' => (string) $e->retryAfter] : []);
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, #[\SensitiveParameter] array $body): HttpResponse
    {
        return new Response($status, ['content-type' => 'application/json', 'cache-control' => 'no-store'], json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
