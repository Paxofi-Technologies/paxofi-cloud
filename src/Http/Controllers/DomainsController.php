<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacy;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyRefused;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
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
 * Scoped by the session's account in SQL; another account's domain is 404,
 * the same as an unknown id. The POST needs the CSRF token.
 */
final readonly class DomainsController
{
    public function __construct(private DomainPrivacy $privacy, private Sessions $sessions)
    {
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
                DomainPrivacyRefused::PENDING, DomainPrivacyRefused::UNCHANGED, DomainPrivacyRefused::UNAVAILABLE => 409,
                DomainPrivacyRefused::TOO_MANY => 429,
                default => 422,
            };
            $headers = $status === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [];

            return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $headers);
        }

        return self::json(202, ['domain' => $domain->toArray()]);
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
