<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainRefused;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainsAdmin;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** The Existing domains page (THREAT-MODEL-EXISTING-DOMAINS.md ED-17 to ED-19). */
final readonly class AdminExistingDomainsController
{
    public function __construct(private ExistingDomainsAdmin $domains)
    {
    }

    public function overview(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok($this->domains->overview($context->staffId(), RequestClient::of($request), $request->query()));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    public function sync(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->domains->sync(...));
    }

    public function hide(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->domains->hide(...));
    }

    /** @param \Closure(string, ClientContext, array<array-key, mixed>): void $change */
    private static function change(HttpRequest $request, AdminContext $context, \Closure $change): HttpResponse
    {
        try {
            $change($context->staffId(), RequestClient::of($request), JsonBody::object($request) ?? []);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (ExistingDomainRefused $e) {
            return match ($e->reason) {
                ExistingDomainRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                ExistingDomainRefused::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
                ExistingDomainRefused::INVALID => ProblemDetails::response(422, $e->reason, RequestId::of($request)),
            };
        }

        return AdminJson::ok(['status' => 'saved']);
    }
}
