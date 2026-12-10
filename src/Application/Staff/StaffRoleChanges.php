<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * Role changes from the Staff page (identity threat model §6.31, T-65): a
 * fresh authenticator code, recovery code or passkey step-up token for every
 * add, remove and approve, at most 5 tries per staff manager per 15 minutes,
 * checked before StaffRoles applies its own rules (§6.16).
 */
final readonly class StaffRoleChanges
{
    private const int STEP_UP_ATTEMPTS = 5;
    private const int STEP_UP_WINDOW = 900;

    /** @param \Closure(string, string, ClientContext): bool $verifyCode staff ID, code, client (§6.28, §6.29) */
    public function __construct(
        private StaffRoles $roles,
        private StaffAuthorizer $authorizer,
        private RateLimiter $limiter,
        private \Closure $verifyCode,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @return 'active'|'pending'
     * @throws StaffPermissionDenied|StaffRoleChangeRefused
     */
    public function grant(string $actorId, string $staffId, StaffRole $role, string $code, ClientContext $client): string
    {
        $this->confirm($actorId, $code, $client);

        return $this->roles->grant($actorId, $staffId, $role, $client);
    }

    /** @throws StaffPermissionDenied|StaffRoleChangeRefused */
    public function approve(string $actorId, string $grantId, string $code, ClientContext $client): void
    {
        $this->confirm($actorId, $code, $client);
        $this->roles->approve($actorId, $grantId, $client);
    }

    /** @throws StaffPermissionDenied|StaffRoleChangeRefused */
    public function revoke(string $actorId, string $staffId, StaffRole $role, string $code, ClientContext $client): void
    {
        $this->confirm($actorId, $code, $client);
        $this->roles->revoke($actorId, $staffId, $role, $client);
    }

    /**
     * The role catalogue the Staff page shows, read from the code that is
     * enforced (§6.31), so the screen and the rules cannot drift.
     *
     * @return list<array{role: string, second_approver: bool, permissions: list<string>}>
     */
    public static function catalogue(): array
    {
        return array_map(static fn (StaffRole $role): array => [
            'role' => $role->value,
            'second_approver' => $role->needsSecondApprover(),
            'permissions' => array_map(static fn (Permission $p): string => $p->value, $role->permissions()),
        ], StaffRole::cases());
    }

    private function confirm(string $actorId, string $code, ClientContext $client): void
    {
        $this->authorizer->authorize($actorId, Permission::StaffManage, $client);
        $retry = $this->limiter->hit('staff:role_change:' . $actorId, self::STEP_UP_ATTEMPTS, self::STEP_UP_WINDOW);
        if ($retry > 0) {
            throw new StaffRoleChangeRefused(StaffRoleChangeRefused::THROTTLED, $retry);
        }
        if (!($this->verifyCode)($actorId, $code, $client)) {
            $this->audit->record(AuditEventType::STAFF_ROLE_CHANGE_REFUSED, AuditEvent::FAILURE, $client, details: ['actor' => $actorId, 'reason' => StaffRoleChangeRefused::STEP_UP]);

            throw new StaffRoleChangeRefused(StaffRoleChangeRefused::STEP_UP);
        }
    }
}
