<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Monitoring\ServiceCheckRefused;
use PaxofiCloud\Application\Monitoring\ServiceStatus;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Service status (THREAT-MODEL-SERVICE-STATUS.md SS-6, SS-7): what real
 * calls saw per outside service, and Check now. The check request body is an
 * empty object: nothing from the request chooses a host.
 */
final readonly class AdminServiceStatusController
{
    public function __construct(private ServiceStatus $status)
    {
    }

    public function overview(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok($this->status->overview($context->staffId(), RequestClient::of($request)));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    public function check(HttpRequest $request, AdminContext $context): HttpResponse
    {
        if (trim($request->body()) !== '{}') {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            return AdminJson::ok(['check' => $this->status->requestCheck($context->staffId(), RequestClient::of($request))], 202);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (ServiceCheckRefused $e) {
            return $e->reason === ServiceCheckRefused::RUNNING
                ? ProblemDetails::response(409, $e->reason, RequestId::of($request))
                : ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]);
        }
    }
}
