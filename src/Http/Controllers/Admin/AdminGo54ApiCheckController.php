<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Registrar\RegistrarApiCheckAdmin;
use PaxofiCloud\Application\Registrar\SyncRequestRefused;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * The read-only go54 API check (THREAT-MODEL-DOMAIN-PRICING.md GO-10): the
 * newest result, and a request for the provider worker to run one. The
 * request body is an empty object; nothing from the request reaches go54.
 */
final readonly class AdminGo54ApiCheckController
{
    public function __construct(private RegistrarApiCheckAdmin $checks)
    {
    }

    public function overview(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok($this->checks->overview($context->staffId(), RequestClient::of($request)));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    public function run(HttpRequest $request, AdminContext $context): HttpResponse
    {
        if (trim($request->body()) !== '{}') {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $this->checks->requestCheck($context->staffId(), RequestClient::of($request));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (SyncRequestRefused $e) {
            return $e->reason === SyncRequestRefused::TOO_SOON
                ? ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter])
                : ProblemDetails::response(409, $e->reason, RequestId::of($request));
        }

        // Queued for the provider worker, which picks it up within seconds.
        return AdminJson::ok(['status' => 'queued'], 202);
    }
}
