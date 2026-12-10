<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Payments\ExternalRefundCheckRequests;
use PaxofiCloud\Application\Payments\ExternalRefundCheckThrottled;
use PaxofiCloud\Application\Payments\GatewayWebhookStatus;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Seeing why a gateway refund did or did not show up (payments §13.3):
 * "Check the gateway for refunds" on a payment (ER-7) and the webhooks
 * received per gateway (ER-9).
 */
final readonly class AdminGatewayChecksController
{
    public function __construct(private ExternalRefundCheckRequests $checks, private GatewayWebhookStatus $webhooks)
    {
    }

    public function refundCheck(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        $reference = $data === null ? null : AdminJson::string($data, 'payment_reference', 30);
        if ($reference === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $outcome = $this->checks->request($context->staffId(), $reference, RequestClient::of($request));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (ExternalRefundCheckThrottled $e) {
            return ProblemDetails::response(429, 'throttled', RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]);
        }

        return match ($outcome) {
            'queued' => AdminJson::ok(['status' => 'queued']),
            'not_eligible' => ProblemDetails::response(409, 'payment_not_checkable', RequestId::of($request)),
            default => ProblemDetails::response(404, 'payment_not_found', RequestId::of($request)),
        };
    }

    public function webhooks(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok(['gateways' => $this->webhooks->overview($context->staffId(), RequestClient::of($request))]);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }
}
