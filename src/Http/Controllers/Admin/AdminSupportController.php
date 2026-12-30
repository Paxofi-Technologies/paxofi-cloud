<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Application\Support\StaffSupportTickets;
use PaxofiCloud\Application\Support\SupportRefused;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** The admin Support page (THREAT-MODEL-SUPPORT.md): the queue, one ticket, and what staff do with it. Changes to a ticket answer with the ticket. */
final readonly class AdminSupportController
{
    public function __construct(private StaffSupportTickets $tickets)
    {
    }

    /** GET /admin-api/v1/support-tickets?status=&department=&assigned=&search=&page= */
    public function list(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::answer($request, fn (): array => $this->tickets->list($context->staffId(), RequestClient::of($request), $request->query()));
    }

    /** GET /admin-api/v1/support-tickets/detail?id= */
    public function detail(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::answer($request, fn (): array => $this->tickets->detail($context->staffId(), RequestClient::of($request), $request->query()['id'] ?? null));
    }

    /** POST /admin-api/v1/support-tickets/reply: id, message, close */
    public function reply(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->change($request, $context, fn (array $data) => $this->tickets->reply($context->staffId(), RequestClient::of($request), $data));
    }

    /** POST /admin-api/v1/support-tickets/note: id, message */
    public function note(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->change($request, $context, fn (array $data) => $this->tickets->note($context->staffId(), RequestClient::of($request), $data));
    }

    /** POST /admin-api/v1/support-tickets/sort: id, department, priority, assigned_to */
    public function sort(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->change($request, $context, fn (array $data) => $this->tickets->sort($context->staffId(), RequestClient::of($request), $data));
    }

    /** POST /admin-api/v1/support-tickets/close: id */
    public function close(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->change($request, $context, fn (array $data) => $this->tickets->close($context->staffId(), RequestClient::of($request), $data['id'] ?? null));
    }

    /** POST /admin-api/v1/support-replies: id (null for a new one), title, body */
    public function saveReply(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::answer($request, function () use ($request, $context): array {
            $this->tickets->saveReply($context->staffId(), RequestClient::of($request), JsonBody::object($request) ?? []);

            return ['status' => 'saved'];
        });
    }

    /** POST /admin-api/v1/support-replies/remove: id */
    public function removeReply(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::answer($request, function () use ($request, $context): array {
            $this->tickets->removeReply($context->staffId(), RequestClient::of($request), (JsonBody::object($request) ?? [])['id'] ?? null);

            return ['status' => 'removed'];
        });
    }

    /** @param \Closure(array<array-key, mixed>): void $action */
    private function change(HttpRequest $request, AdminContext $context, \Closure $action): HttpResponse
    {
        return self::answer($request, function () use ($request, $context, $action): array {
            $data = JsonBody::object($request) ?? [];
            $action($data);

            // The member is looking at it already, so this is not another "viewed" entry.
            return $this->tickets->detail($context->staffId(), RequestClient::of($request), $data['id'] ?? null, opened: false);
        });
    }

    /** @param \Closure(): array<string, mixed> $action */
    private static function answer(HttpRequest $request, \Closure $action): HttpResponse
    {
        try {
            return AdminJson::ok($action());
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (SupportRefused $e) {
            return ProblemDetails::response($e->status(), $e->reason, RequestId::of($request), headers: $e->status() === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [], errors: $e->errors);
        }
    }
}
