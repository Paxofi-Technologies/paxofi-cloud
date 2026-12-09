<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Billing\Documents\SellerDetailsChangeRefused;
use PaxofiCloud\Application\Billing\Documents\SellerDetailsAdmin;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** The Seller details page (payments threat model PD-4, PD-10, PT-68). */
final readonly class AdminSellerDetailsController
{
    public function __construct(private SellerDetailsAdmin $seller)
    {
    }

    public function overview(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok($this->seller->overview($context->staffId(), RequestClient::of($request)));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    public function change(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $this->seller->change($context->staffId(), RequestClient::of($request), $data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (SellerDetailsChangeRefused $e) {
            return match ($e->reason) {
                SellerDetailsChangeRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                SellerDetailsChangeRefused::STEP_UP => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(422, $e->reason, RequestId::of($request)),
            };
        }

        return AdminJson::ok(['status' => 'saved']);
    }
}
