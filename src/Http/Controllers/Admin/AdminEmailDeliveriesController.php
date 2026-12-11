<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Email\Delivery\EmailDeliveryViewer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** The staff "Email delivery" page (email threat model E-15, M-23): read-only. */
final readonly class AdminEmailDeliveriesController
{
    public function __construct(private EmailDeliveryViewer $viewer)
    {
    }

    public function list(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok($this->viewer->page($context->staffId(), $request->query(), RequestClient::of($request)));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (\InvalidArgumentException) {
            return ProblemDetails::response(422, 'invalid_filter', RequestId::of($request));
        }
    }

    public function events(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok($this->viewer->events($context->staffId(), $request->query()['id'] ?? null, RequestClient::of($request)));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (\InvalidArgumentException) {
            return ProblemDetails::response(422, 'invalid_filter', RequestId::of($request));
        }
    }
}
