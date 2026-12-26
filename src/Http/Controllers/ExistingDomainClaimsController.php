<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainClaims;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainRefused;
use PaxofiCloud\Application\Identity\Session\Session;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * "I already have a domain with Paxofi" (THREAT-MODEL-EXISTING-DOMAINS.md ED-10):
 *   POST /api/v1/domains/existing {domain}              ask for a code; the same answer whether or not we hold it (E-04)
 *   POST /api/v1/domains/existing/code {claim_id, code} type the code that went to the domain owner's email
 */
final readonly class ExistingDomainClaimsController
{
    public function __construct(private ExistingDomainClaims $claims, private Sessions $sessions)
    {
    }

    public function request(HttpRequest $request): HttpResponse
    {
        return $this->answer($request, fn (Session $s, ClientContext $client, array $data): array => ['claim_id' => $this->claims->request($s->identityId, $s->accountId, $client, $data)]);
    }

    public function confirm(HttpRequest $request): HttpResponse
    {
        return $this->answer($request, function (Session $s, ClientContext $client, array $data): array {
            $this->claims->confirm($s->identityId, $s->accountId, $client, $data);

            return ['status' => 'confirmed'];
        });
    }

    /** @param \Closure(Session, ClientContext, array<array-key, mixed>): array<string, string> $do */
    private function answer(HttpRequest $request, \Closure $do): HttpResponse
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
            $body = $do($session, RequestClient::of($request), $data);
        } catch (ExistingDomainRefused $e) {
            return match ($e->reason) {
                ExistingDomainRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) max(1, $e->retryAfter)]),
                ExistingDomainRefused::NOT_FOUND => ProblemDetails::response(422, 'code_not_accepted', RequestId::of($request)),
                default => ProblemDetails::response(422, 'invalid', RequestId::of($request)),
            };
        }

        return new Response(202, ['content-type' => 'application/json', 'cache-control' => 'no-store'], json_encode($body, JSON_THROW_ON_ERROR));
    }
}
