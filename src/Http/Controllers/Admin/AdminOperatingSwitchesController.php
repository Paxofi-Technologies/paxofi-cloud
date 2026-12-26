<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitches;
use PaxofiCloud\Application\Operations\Switches\SwitchRefused;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Operating switches (THREAT-MODEL-OPERATING-SWITCHES.md):
 *   GET  /admin-api/v1/operating-switches                 every switch, its state, open request and history
 *   POST /admin-api/v1/operating-switches/request-on      {switch, scope, reason, code}
 *   POST /admin-api/v1/operating-switches/approve         {id, code}
 *   POST /admin-api/v1/operating-switches/cancel          {id, code}
 *   POST /admin-api/v1/operating-switches/turn-off        {switch, scope, reason, code}
 *   POST /admin-api/v1/operating-switches/set-level       {switch, scope, level, reason, code}
 */
final readonly class AdminOperatingSwitchesController
{
    public function __construct(private OperatingSwitches $switches)
    {
    }

    public function board(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok($this->switches->board($context->staffId(), RequestClient::of($request)));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    public function requestOn(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->act($request, function (array $data) use ($request, $context): array {
            $result = $this->switches->requestOn($context->staffId(), RequestClient::of($request), $data);

            return ['status' => 'requested', 'id' => $result['id'], 'expires_at' => $result['expires_at']->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM)];
        });
    }

    public function approve(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->act($request, function (array $data) use ($request, $context): array {
            return ['status' => $this->switches->approve($context->staffId(), RequestClient::of($request), $data)];
        });
    }

    public function cancel(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->act($request, function (array $data) use ($request, $context): array {
            $this->switches->cancel($context->staffId(), RequestClient::of($request), $data);

            return ['status' => 'cancelled'];
        });
    }

    public function turnOff(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->act($request, function (array $data) use ($request, $context): array {
            $this->switches->turnOff($context->staffId(), RequestClient::of($request), $data);

            return ['status' => 'off'];
        });
    }

    /** OS-16: a tighter setting is done at once; a looser one waits for a second person. */
    public function setLevel(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->act($request, function (array $data) use ($request, $context): array {
            $result = $this->switches->setLevel($context->staffId(), RequestClient::of($request), $data);

            return [
                'status' => $result['applied'] ? 'set' : 'requested',
                'id' => $result['id'],
                'expires_at' => $result['expires_at']?->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM),
            ];
        });
    }

    /** @param \Closure(array<array-key, mixed>): array<string, mixed> $action */
    private function act(HttpRequest $request, \Closure $action): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            return AdminJson::ok($action($data));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (SwitchRefused $e) {
            return match ($e->reason) {
                SwitchRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfterSeconds]),
                SwitchRefused::STEP_UP, SwitchRefused::SELF_APPROVAL, SwitchRefused::NOT_REQUESTER => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                SwitchRefused::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
                SwitchRefused::ALREADY_ON, SwitchRefused::ALREADY_OFF, SwitchRefused::ALREADY_SET, SwitchRefused::PENDING, SwitchRefused::EXPIRED, SwitchRefused::UNAVAILABLE, SwitchRefused::NOT_READY => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(422, 'validation_failed', RequestId::of($request), errors: $e->errors),
            };
        }
    }
}
