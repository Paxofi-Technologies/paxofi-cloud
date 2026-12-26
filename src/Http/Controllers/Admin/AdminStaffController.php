<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitationRefused;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitationCanceller;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitationResender;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitations;
use PaxofiCloud\Application\Staff\Setup\StaffSignInResetByAdmin;
use PaxofiCloud\Application\Staff\Setup\StaffSignInResetRefused;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Application\Staff\StaffRoleChangeRefused;
use PaxofiCloud\Application\Staff\StaffRoleChanges;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** Staff management for staff managers (ACC-005, SEC-017, D-11): list, invite, resend or cancel an invitation, grant, approve, revoke, reset a sign-in. */
final readonly class AdminStaffController
{
    public function __construct(private StaffDirectory $directory, private StaffInvitations $invitations, private StaffRoleChanges $roles, private StaffInvitationResender $resender, private StaffInvitationCanceller $canceller, private StaffSignInResetByAdmin $signInReset)
    {
    }

    public function list(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return AdminJson::ok([
            'staff' => array_map(fn (array $m): array => [
                'id' => $m['id'],
                'full_name' => $m['full_name'],
                'email' => $m['email'],
                'status' => $m['status'],
                'roles' => array_map(static fn (StaffRole $r): string => $r->value, $m['roles']),
                // §6.36: admins and the member themselves are never offered it.
                'sign_in_resettable' => $m['status'] === 'active' && $m['id'] !== $context->staffId() && StaffSignInResetByAdmin::allowed($this->directory, $m['id']),
            ], $this->directory->members()),
            'role_catalogue' => StaffRoleChanges::catalogue(),
            'pending_grants' => array_map(static fn (array $g): array => [
                'grant_id' => $g['grant_id'],
                'staff_id' => $g['staff_id'],
                'role' => $g['role']->value,
                'granted_by' => $g['granted_by'],
            ], $this->directory->pendingGrants()),
        ]);
    }

    public function invite(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        $email = $data === null ? null : AdminJson::string($data, 'email', 254);
        $name = $data === null ? null : AdminJson::string($data, 'full_name', 400);
        $role = $data === null ? null : self::role($data);
        if ($email === null || $name === null || $role === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $staffId = $this->invitations->invite($context->staffId(), $email, $name, $role, RequestClient::of($request));
        } catch (StaffInvitationRefused $e) {
            return ProblemDetails::response($e->reason === StaffInvitationRefused::ALREADY_STAFF ? 409 : 422, $e->reason, RequestId::of($request));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }

        return AdminJson::ok(['staff_id' => $staffId, 'status' => 'invited'], 201);
    }

    /** §6.26: a fresh link to the address stored at invitation; the request names only the member. */
    public function resendInvitation(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->invitationAction($request, fn (string $staffId) => $this->resender->resend($context->staffId(), $staffId, RequestClient::of($request)), 'sent');
    }

    /** §6.27: withdraw an unfinished invitation; links deleted, grants revoked, member disabled. */
    public function cancelInvitation(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->invitationAction($request, fn (string $staffId) => $this->canceller->cancel($context->staffId(), $staffId, RequestClient::of($request)), 'cancelled');
    }

    /** @param \Closure(string): void $action */
    private function invitationAction(HttpRequest $request, \Closure $action, string $done): HttpResponse
    {
        $data = JsonBody::object($request);
        $staffId = $data === null ? null : AdminJson::string($data, 'staff_id', 64);
        if ($staffId === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $action($staffId);
        } catch (StaffInvitationRefused $e) {
            return $e->reason === StaffInvitationRefused::THROTTLED
                ? ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter])
                : ProblemDetails::response(409, $e->reason, RequestId::of($request));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }

        return AdminJson::ok(['status' => $done]);
    }

    /** §6.36: password, authenticator, codes and passkeys removed; a setup link goes to the member's stored address. */
    public function resetSignIn(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        $staffId = $data === null ? null : AdminJson::string($data, 'staff_id', 64);
        $code = $data === null ? null : AdminJson::string($data, 'code', 64);
        if ($staffId === null || $code === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $this->signInReset->reset($context->staffId(), $staffId, $code, RequestClient::of($request));
        } catch (StaffSignInResetRefused $e) {
            return match ($e->reason) {
                StaffSignInResetByAdmin::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) max(1, $e->retryAfter)]),
                StaffSignInResetByAdmin::STEP_UP => ProblemDetails::response(401, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
            };
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }

        return AdminJson::ok(['status' => 'reset']);
    }

    public function grant(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        $staffId = $data === null ? null : AdminJson::string($data, 'staff_id', 64);
        $role = $data === null ? null : self::role($data);
        $code = $data === null ? null : AdminJson::string($data, 'code', 64);
        if ($staffId === null || $role === null || $code === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }

        return $this->change($request, fn (): array => ['status' => $this->roles->grant($context->staffId(), $staffId, $role, $code, RequestClient::of($request))]);
    }

    public function approve(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        $grantId = $data === null ? null : AdminJson::string($data, 'grant_id', 64);
        $code = $data === null ? null : AdminJson::string($data, 'code', 64);
        if ($grantId === null || $code === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }

        return $this->change($request, function () use ($context, $grantId, $code, $request): array {
            $this->roles->approve($context->staffId(), $grantId, $code, RequestClient::of($request));

            return ['status' => 'active'];
        });
    }

    public function revoke(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        $staffId = $data === null ? null : AdminJson::string($data, 'staff_id', 64);
        $role = $data === null ? null : self::role($data);
        $code = $data === null ? null : AdminJson::string($data, 'code', 64);
        if ($staffId === null || $role === null || $code === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }

        return $this->change($request, function () use ($context, $staffId, $role, $code, $request): array {
            $this->roles->revoke($context->staffId(), $staffId, $role, $code, RequestClient::of($request));

            return ['status' => 'revoked'];
        });
    }

    /** @param \Closure(): array<string, string> $change */
    private function change(HttpRequest $request, \Closure $change): HttpResponse
    {
        try {
            return AdminJson::ok($change());
        } catch (StaffRoleChangeRefused $e) {
            return match ($e->reason) {
                StaffRoleChangeRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                StaffRoleChangeRefused::STEP_UP => ProblemDetails::response(403, 'step_up_required', RequestId::of($request)),
                default => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
            };
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    /** @param array<array-key, mixed> $data */
    private static function role(array $data): ?StaffRole
    {
        $value = $data['role'] ?? null;

        return is_string($value) ? StaffRole::tryFrom($value) : null;
    }
}
