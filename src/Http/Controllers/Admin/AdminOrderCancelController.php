<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Payments\StaffCancelRefused;
use PaxofiCloud\Application\Payments\StaffOrderCancellation;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** Staff cancel an unpaid order from the order detail (THREAT-MODEL-PAYMENTS.md §14, SC-1 to SC-3). */
final readonly class AdminOrderCancelController
{
    public function __construct(private StaffOrderCancellation $cancellation)
    {
    }

    public function cancel(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $this->cancellation->cancel($context->staffId(), RequestClient::of($request), $data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (StaffCancelRefused $e) {
            return match ($e->reason) {
                StaffCancelRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                StaffCancelRefused::STEP_UP => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                StaffCancelRefused::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
                StaffCancelRefused::NOT_CANCELLABLE, StaffCancelRefused::PAYMENT_IN_PROGRESS => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(422, 'validation_failed', RequestId::of($request)),
            };
        }

        return AdminJson::ok(['status' => 'cancelled']);
    }
}
