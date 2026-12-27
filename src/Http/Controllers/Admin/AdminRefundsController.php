<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Payments\RefundOutcome;
use PaxofiCloud\Application\Payments\RefundRefused;
use PaxofiCloud\Application\Payments\Refunds;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** Admin refunds (payments threat model PY-22 to PY-26, PY-31). */
final readonly class AdminRefundsController
{
    public function __construct(private Refunds $refunds)
    {
    }

    public function list(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $state = $request->query()['state'] ?? null;
        try {
            return AdminJson::ok($this->refunds->list($context->staffId(), RequestClient::of($request), is_string($state) ? $state : null));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (RefundRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function request(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->write($request, fn (array $data): RefundOutcome => $this->refunds->request($context->staffId(), RequestClient::of($request), $data));
    }

    public function approve(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->write($request, fn (array $data): RefundOutcome => $this->refunds->approve($context->staffId(), RequestClient::of($request), $data));
    }

    public function reject(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->write($request, fn (array $data): RefundOutcome => $this->refunds->reject($context->staffId(), RequestClient::of($request), $data));
    }

    public function cancel(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->write($request, fn (array $data): RefundOutcome => $this->refunds->cancel($context->staffId(), RequestClient::of($request), $data));
    }

    public function retry(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->write($request, fn (array $data): RefundOutcome => $this->refunds->retry($context->staffId(), RequestClient::of($request), $data));
    }

    /** Payments PS-2: whether a refund with no answer was paid; two members must agree. */
    public function settle(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->write($request, fn (array $data): RefundOutcome => $this->refunds->settle($context->staffId(), RequestClient::of($request), $data));
    }

    /** Payments ER-11: books a completed outside refund. */
    public function recordExternal(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->write($request, fn (array $data): RefundOutcome => $this->refunds->recordExternal($context->staffId(), RequestClient::of($request), $data));
    }

    /** @param \Closure(array<array-key, mixed>): RefundOutcome $action */
    private function write(HttpRequest $request, \Closure $action): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $outcome = $action($data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (RefundRefused $e) {
            return self::refused($request, $e);
        }

        return AdminJson::ok([
            'refund_id' => $outcome->refundId,
            'state' => $outcome->state->value,
            'needs_approval' => $outcome->needsApproval,
            'credit_note_number' => $outcome->creditNoteNumber,
            'order_cancelled' => $outcome->orderCancelled,
        ]);
    }

    private static function refused(HttpRequest $request, RefundRefused $e): HttpResponse
    {
        return match ($e->reason) {
            RefundRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
            RefundRefused::STEP_UP, RefundRefused::OWN_REFUND, RefundRefused::OWN_ANSWER, RefundRefused::NOT_YOURS => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
            RefundRefused::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
            RefundRefused::NOT_PENDING, RefundRefused::NOT_RECORDABLE, RefundRefused::NOT_RETRYABLE, RefundRefused::NOT_SETTLEABLE, RefundRefused::TRIES_EXHAUSTED, RefundRefused::NOT_REFUNDABLE, RefundRefused::EXCEEDS_REFUNDABLE, RefundRefused::EXCEEDS_CREDIT, RefundRefused::CREDIT_ON_HOLD, RefundRefused::CREDIT_NOT_ALLOWED => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
            default => ProblemDetails::response(422, $e->reason, RequestId::of($request)),
        };
    }
}
