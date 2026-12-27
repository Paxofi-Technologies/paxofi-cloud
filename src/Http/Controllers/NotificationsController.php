<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\CustomerNoticeStore;
use PaxofiCloud\Application\Email\EmailRetention;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestId;

/**
 * The signed-in customer's notification bell (THREAT-MODEL-NOTIFICATIONS.md
 * NB-5, NB-7, NB-8). Only the session's own identity is ever read or changed;
 * there is no identity or account parameter.
 */
final readonly class NotificationsController
{
    public const int LIMIT = 100;

    public function __construct(private Sessions $sessions, private CustomerNoticeStore $notices, private Clock $clock)
    {
    }

    public function list(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }

        return $this->answer($session->identityId);
    }

    /** `id` marks one notice; with `older` true, everything up to it as well, so what arrived since stays unread. */
    public function read(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        $id = $data['id'] ?? null;
        $older = $data['older'] ?? false;
        if ($data === null || array_diff_key($data, ['id' => 1, 'older' => 1]) !== [] || !is_string($id) || preg_match('/^[0-9a-f]{32}$/D', $id) !== 1 || !is_bool($older)) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        if (!$this->notices->read($session->identityId, $id, $older, $this->clock->now())) {
            return ProblemDetails::response(404, 'notification_not_found', RequestId::of($request));
        }

        return $this->answer($session->identityId);
    }

    private function answer(string $identityId): HttpResponse
    {
        $since = $this->clock->now()->modify('-' . EmailRetention::SENT_DAYS . ' days');
        $rows = array_map(
            static fn (array $n): array => ['created_at' => $n['created_at']->format('Y-m-d\TH:i:s\Z')] + $n,
            $this->notices->recent($identityId, $since, self::LIMIT),
        );

        return new Response(
            200,
            ['content-type' => 'application/json', 'cache-control' => 'no-store'],
            json_encode(['notifications' => $rows, 'unread' => $this->notices->unread($identityId, $since)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
