<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Reconciliation\ReconciliationAdmin;
use PaxofiCloud\Application\Reconciliation\ReconciliationRefused;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** The admin Reconciliation page (THREAT-MODEL-RECONCILIATION.md RC-8 to RC-10). */
final readonly class AdminReconciliationController
{
    public function __construct(private ReconciliationAdmin $reconciliation)
    {
    }

    /** GET /admin-api/v1/reconciliation?state=&area=&page= */
    public function overview(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::answer($request, fn (): array => $this->reconciliation->overview($context->staffId(), RequestClient::of($request), $request->query()));
    }

    /** POST /admin-api/v1/reconciliation/change: id, from, state, note */
    public function change(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::answer($request, function () use ($request, $context): array {
            $this->reconciliation->change($context->staffId(), RequestClient::of($request), JsonBody::object($request) ?? []);

            return ['status' => 'changed'];
        });
    }

    /** POST /admin-api/v1/reconciliation/check */
    public function check(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::answer($request, function () use ($request, $context): array {
            $this->reconciliation->check($context->staffId(), RequestClient::of($request));

            return ['status' => 'requested'];
        });
    }

    /** @param \Closure(): array<string, mixed> $action */
    private static function answer(HttpRequest $request, \Closure $action): HttpResponse
    {
        try {
            return AdminJson::ok($action());
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (ReconciliationRefused $e) {
            return ProblemDetails::response($e->status(), $e->reason, RequestId::of($request), headers: $e->status() === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [], errors: $e->errors);
        }
    }
}
