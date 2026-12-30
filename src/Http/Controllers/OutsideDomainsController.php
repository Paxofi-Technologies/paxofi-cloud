<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainRefused;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomains;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Domains registered elsewhere whose DNS is kept with us (THREAT-MODEL-PROVISIONING.md §4.51):
 *   GET  /api/v1/domains/outside                  the account's, and whether one can be added
 *   POST /api/v1/domains/outside {domain}         add one
 *   POST /api/v1/domains/outside/check {id}       read its proof, or its name servers, again
 *   POST /api/v1/domains/outside/remove {id}      remove it and its records
 * Their records are changed on the routes every domain uses (DnsController).
 * Every answer is the whole list. Another account's id is 404, like an unknown one.
 */
final readonly class OutsideDomainsController
{
    public function __construct(private OutsideDomains $domains, private Sessions $sessions)
    {
    }

    public function list(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);

        return $session instanceof HttpResponse ? $session : $this->json($session->accountId);
    }

    public function add(HttpRequest $request): HttpResponse
    {
        return $this->change($request, 'domain');
    }

    public function check(HttpRequest $request): HttpResponse
    {
        return $this->change($request, 'id', 'check');
    }

    public function remove(HttpRequest $request): HttpResponse
    {
        return $this->change($request, 'id', 'remove');
    }

    /** @param 'add'|'check'|'remove' $action */
    private function change(HttpRequest $request, string $field, string $action = 'add'): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null || array_keys($data) !== [$field]) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            match ($action) {
                'add' => $this->domains->add($session->identityId, $session->accountId, RequestClient::of($request), $data[$field]),
                'check' => $this->domains->check($session->accountId, $data[$field]),
                'remove' => $this->domains->remove($session->identityId, $session->accountId, RequestClient::of($request), $data[$field]),
            };
        } catch (OutsideDomainRefused $e) {
            $status = match ($e->reason) {
                OutsideDomainRefused::NOT_FOUND => 404,
                OutsideDomainRefused::TOO_MANY => 429,
                OutsideDomainRefused::INVALID, OutsideDomainRefused::NOT_ALLOWED, OutsideDomainRefused::SUBDOMAIN => 422,
                default => 409,
            };

            return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $status === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : []);
        }

        return $this->json($session->accountId);
    }

    private function json(string $accountId): HttpResponse
    {
        return new Response(
            200,
            ['content-type' => 'application/json', 'cache-control' => 'no-store'],
            json_encode($this->domains->view($accountId), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
