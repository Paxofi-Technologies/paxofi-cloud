<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Abuse\AbuseCaseRefused;
use PaxofiCloud\Application\Abuse\StaffAbuseReports;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** The admin Abuse reports page (THREAT-MODEL-ABUSE-REPORTS.md). Every change answers with the report as it is now. */
final readonly class AdminAbuseReportsController
{
    public function __construct(private StaffAbuseReports $reports)
    {
    }

    /** GET /admin-api/v1/abuse-reports?state=&search=&page= */
    public function list(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::answer($request, fn (): array => $this->reports->list($context->staffId(), RequestClient::of($request), $request->query()));
    }

    /** GET /admin-api/v1/abuse-reports/detail?id= */
    public function detail(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::answer($request, fn (): array => $this->reports->detail($context->staffId(), RequestClient::of($request), $request->query()['id'] ?? null));
    }

    /** POST /admin-api/v1/abuse-reports: kind, address, details, name, email */
    public function enter(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->change($request, $context, fn (array $data): string => $this->reports->enter($context->staffId(), RequestClient::of($request), $data));
    }

    /** POST /admin-api/v1/abuse-reports/take: id */
    public function take(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->change($request, $context, function (array $data) use ($request, $context): mixed {
            $this->reports->take($context->staffId(), RequestClient::of($request), $data['id'] ?? null);

            return $data['id'] ?? null;
        });
    }

    /** POST /admin-api/v1/abuse-reports/close: id, result, note */
    public function close(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->change($request, $context, function (array $data) use ($request, $context): mixed {
            $this->reports->close($context->staffId(), RequestClient::of($request), $data);

            return $data['id'] ?? null;
        });
    }

    /** @param \Closure(array<array-key, mixed>): mixed $action answers with the report's ID */
    private function change(HttpRequest $request, AdminContext $context, \Closure $action): HttpResponse
    {
        // The member is looking at it already, so this is not another "viewed" entry.
        return self::answer($request, fn (): array => $this->reports->detail($context->staffId(), RequestClient::of($request), $action(JsonBody::object($request) ?? []), opened: false));
    }

    /** @param \Closure(): array<string, mixed> $action */
    private static function answer(HttpRequest $request, \Closure $action): HttpResponse
    {
        try {
            return AdminJson::ok($action());
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (AbuseCaseRefused $e) {
            return ProblemDetails::response($e->status(), $e->reason, RequestId::of($request), headers: $e->status() === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [], errors: $e->errors);
        }
    }
}
