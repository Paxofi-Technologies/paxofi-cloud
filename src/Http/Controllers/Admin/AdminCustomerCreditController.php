<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Payments\CreditHoldRefused;
use PaxofiCloud\Application\Payments\StaffCustomerCredit;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** A customer's credit, its top-ups and holds on it (THREAT-MODEL-PAYMENTS.md TF-10, TF-11). The search is a POST so an email address is never in a URL. */
final readonly class AdminCustomerCreditController
{
    public function __construct(private StaffCustomerCredit $credit)
    {
    }

    public function search(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->answer($request, fn (array $data): array => ['customers' => $this->credit->search($context->staffId(), RequestClient::of($request), $data)]);
    }

    public function hold(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->answer($request, function (array $data) use ($request, $context): array {
            $this->credit->hold($context->staffId(), RequestClient::of($request), $data);

            return ['status' => 'held'];
        });
    }

    public function lift(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->answer($request, function (array $data) use ($request, $context): array {
            $this->credit->lift($context->staffId(), RequestClient::of($request), $data);

            return ['status' => 'lifted'];
        });
    }

    /** @param \Closure(array<array-key, mixed>): array<string, mixed> $action */
    private function answer(HttpRequest $request, \Closure $action): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            return AdminJson::ok($action($data));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (CreditHoldRefused $e) {
            return match ($e->reason) {
                CreditHoldRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                CreditHoldRefused::STEP_UP, CreditHoldRefused::OWN_HOLD => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                CreditHoldRefused::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
                CreditHoldRefused::ALREADY_HELD, CreditHoldRefused::NOT_HELD => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(422, $e->reason, RequestId::of($request)),
            };
        }
    }
}
