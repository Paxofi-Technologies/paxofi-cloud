<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Payments\ManualCredits\ManualBankCredits;
use PaxofiCloud\Application\Payments\ManualCredits\ManualCreditRefused;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** Manual bank credits (THREAT-MODEL-PAYMENTS.md §22): two members of staff for every credit and every reversal, each with a fresh code. */
final readonly class AdminManualCreditsController
{
    public function __construct(private ManualBankCredits $credits)
    {
    }

    public function list(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->run($request, fn (): array => $this->credits->list($context->staffId(), RequestClient::of($request)));
    }

    public function request(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->answer($request, fn (array $data): array => ['status' => 'pending_approval'] + $this->credits->request($context->staffId(), RequestClient::of($request), $data));
    }

    public function approve(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->answer($request, fn (array $data): array => ['status' => $this->credits->approve($context->staffId(), RequestClient::of($request), $data)]);
    }

    public function reject(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->answer($request, fn (array $data): array => ['status' => $this->credits->reject($context->staffId(), RequestClient::of($request), $data)]);
    }

    public function cancel(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->answer($request, fn (array $data): array => ['status' => $this->credits->cancel($context->staffId(), RequestClient::of($request), $data)]);
    }

    public function reverse(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->answer($request, function (array $data) use ($request, $context): array {
            $this->credits->reverse($context->staffId(), RequestClient::of($request), $data);

            return ['status' => 'reversal_pending'];
        });
    }

    /** @param \Closure(array<array-key, mixed>): array<string, mixed> $action */
    private function answer(HttpRequest $request, \Closure $action): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }

        return $this->run($request, static fn (): array => $action($data));
    }

    /** @param \Closure(): array<string, mixed> $action */
    private function run(HttpRequest $request, \Closure $action): HttpResponse
    {
        try {
            return AdminJson::ok($action());
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (ManualCreditRefused $e) {
            return match ($e->reason) {
                ManualCreditRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                ManualCreditRefused::STEP_UP, ManualCreditRefused::OWN_REQUEST, ManualCreditRefused::NOT_YOURS => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                ManualCreditRefused::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
                ManualCreditRefused::OFF, ManualCreditRefused::REFERENCE_USED, ManualCreditRefused::TOO_MANY_WAITING,
                ManualCreditRefused::WRONG_STAGE, ManualCreditRefused::NOT_ENOUGH_CREDIT, ManualCreditRefused::NOT_NAIRA => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(422, $e->reason, RequestId::of($request)),
            };
        }
    }
}
