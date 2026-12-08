<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Orders\AdminOrders;
use PaxofiCloud\Application\Orders\AdminOrdersThrottled;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** The admin Orders screen (payments threat model PY-21): read-only. */
final readonly class AdminOrdersController
{
    public function __construct(private AdminOrders $orders)
    {
    }

    public function list(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok($this->orders->page($context->staffId(), $request->query(), RequestClient::of($request)));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (AdminOrdersThrottled $e) {
            return ProblemDetails::response(429, 'throttled', RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]);
        } catch (\InvalidArgumentException) {
            // The message is a fixed field name, but the response stays generic.
            return ProblemDetails::response(422, 'invalid_filter', RequestId::of($request));
        }
    }

    public function detail(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $id = $request->query()['id'] ?? null;
        try {
            $detail = $this->orders->detail($context->staffId(), is_string($id) ? $id : '', RequestClient::of($request));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (AdminOrdersThrottled $e) {
            return ProblemDetails::response(429, 'throttled', RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]);
        } catch (\InvalidArgumentException) {
            return ProblemDetails::response(422, 'invalid_id', RequestId::of($request));
        }

        return $detail === null ? ProblemDetails::response(404, 'not_found', RequestId::of($request)) : AdminJson::ok($detail);
    }
}
