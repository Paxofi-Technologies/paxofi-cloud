<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Support\SupportRefused;
use PaxofiCloud\Application\Support\SupportTickets;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * A customer's support tickets (THREAT-MODEL-SUPPORT.md):
 *   GET  /api/v1/support/tickets                 the account's tickets, and what a new one can be about
 *   GET  /api/v1/support/tickets/detail?id=      one with its messages
 *   POST /api/v1/support/tickets                 open one
 *   POST /api/v1/support/tickets/reply           {id, message}; opens a closed one again
 *   POST /api/v1/support/tickets/close           {id}
 * The writes answer with the ticket and its messages. Another account's id is 404, like an unknown one.
 */
final readonly class SupportController
{
    private const array NEW_FIELDS = ['department', 'priority', 'subject', 'message', 'service_type', 'service_id'];

    public function __construct(private SupportTickets $tickets, private Sessions $sessions)
    {
    }

    public function list(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);

        return $session instanceof HttpResponse ? $session : self::json(200, $this->tickets->list($session->accountId));
    }

    public function detail(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return self::json(200, $this->tickets->detail($session->accountId, $request->query()['id'] ?? null));
        } catch (SupportRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function open(HttpRequest $request): HttpResponse
    {
        return $this->write($request, self::NEW_FIELDS, 201, fn ($session, array $data): string => $this->tickets->open($session->identityId, $session->accountId, RequestClient::of($request), $data));
    }

    public function reply(HttpRequest $request): HttpResponse
    {
        return $this->write($request, ['id', 'message'], 200, function ($session, array $data) use ($request): mixed {
            $this->tickets->reply($session->identityId, $session->accountId, RequestClient::of($request), $data['id'] ?? null, $data['message'] ?? null);

            return $data['id'] ?? null;
        });
    }

    public function close(HttpRequest $request): HttpResponse
    {
        return $this->write($request, ['id'], 200, function ($session, array $data) use ($request): mixed {
            $this->tickets->close($session->identityId, $session->accountId, RequestClient::of($request), $data['id'] ?? null);

            return $data['id'] ?? null;
        });
    }

    /**
     * @param list<string> $fields
     * @param \Closure(\PaxofiCloud\Application\Identity\Session\Session, array<array-key, mixed>): mixed $action gives the ticket's ID
     */
    private function write(HttpRequest $request, array $fields, int $status, \Closure $action): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null || array_diff(array_keys($data), $fields) !== []) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            return self::json($status, $this->tickets->detail($session->accountId, $action($session, $data)));
        } catch (SupportRefused $e) {
            return self::refused($request, $e);
        }
    }

    private static function refused(HttpRequest $request, SupportRefused $e): HttpResponse
    {
        return ProblemDetails::response($e->status(), $e->reason, RequestId::of($request), headers: $e->status() === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [], errors: $e->errors);
    }

    /** @param array<string, mixed> $data */
    private static function json(int $status, array $data): HttpResponse
    {
        return new Response($status, ['content-type' => 'application/json', 'cache-control' => 'no-store'], json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
}
