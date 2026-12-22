<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Identity\MfaReset\MfaResetRefused;
use PaxofiCloud\Application\Identity\MfaReset\MfaResets;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Support-led two-step resets (SRS IAM-013; THREAT-MODEL-IDENTITY §6.35):
 *   GET  /admin-api/v1/customer-mfa-resets          the last 30 days
 *   POST /admin-api/v1/customer-mfa-resets          {email, checks, reference, code}   request (T-81: awaits a second member)
 *   POST /admin-api/v1/customer-mfa-resets/approve  {id, code}                         a different member approves
 *   POST /admin-api/v1/customer-mfa-resets/cancel   {id, code}
 */
final readonly class AdminMfaResetsController
{
    public function __construct(private MfaResets $resets)
    {
    }

    public function list(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok(['resets' => $this->resets->recent($context->staffId(), RequestClient::of($request))]);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    public function schedule(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $reset = $this->resets->schedule($context->staffId(), RequestClient::of($request), $data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (MfaResetRefused $e) {
            return self::refused($request, $e);
        }

        return AdminJson::ok(['status' => 'awaiting_approval', 'id' => $reset['id']]);
    }

    public function approve(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $reset = $this->resets->approve($context->staffId(), RequestClient::of($request), $data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (MfaResetRefused $e) {
            return self::refused($request, $e);
        }

        return AdminJson::ok([
            'status' => 'scheduled',
            'id' => $reset['id'],
            'effective_at' => $reset['effective_at']->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
        ]);
    }

    public function cancel(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $this->resets->cancelByStaff($context->staffId(), RequestClient::of($request), $data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (MfaResetRefused $e) {
            return self::refused($request, $e);
        }

        return AdminJson::ok(['status' => 'cancelled']);
    }

    private static function refused(HttpRequest $request, MfaResetRefused $e): HttpResponse
    {
        return match ($e->reason) {
            MfaResetRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfterSeconds]),
            MfaResetRefused::STEP_UP => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
            MfaResetRefused::NOT_FOUND, MfaResetRefused::NO_OPEN_RESET => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
            MfaResetRefused::PENDING, MfaResetRefused::SAME_PERSON => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
            default => ProblemDetails::response(422, 'validation_failed', RequestId::of($request), errors: $e->errors),
        };
    }
}
