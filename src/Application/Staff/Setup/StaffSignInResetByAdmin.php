<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\Setup;

use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffManagerAlerts;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * "Reset sign-in" on the Staff page (THREAT-MODEL-IDENTITY.md §6.36, T-83,
 * T-84): a staff manager with a fresh code sends an active member back to
 * set up, with the same effect as the operator reset (§6.30).
 *
 * Never for oneself, and never for a member who can manage staff or waits
 * for a role that can: one stolen admin session must not lock out the other
 * admins. Those keep the operator reset.
 */
final readonly class StaffSignInResetByAdmin
{
    public const string NOT_ACTIVE = StaffSignInReset::NOT_ACTIVE;
    public const string OWN_SIGN_IN = 'own_sign_in';
    public const string ADMIN_MEMBER = 'admin_member';
    public const string STEP_UP = 'step_up_failed';
    public const string THROTTLED = 'too_many_attempts';

    public const int ATTEMPTS_PER_HOUR = 5;
    public const int PER_MEMBER_A_DAY = 2;

    /** @param \Closure(string, string, ClientContext): bool $stepUp verifies the acting manager's fresh code */
    public function __construct(
        private StaffSignInReset $reset,
        private StaffAuthorizer $authorizer,
        private StaffDirectory $directory,
        private \Closure $stepUp,
        private RateLimiter $limiter,
        private StaffManagerAlerts $alerts,
        private AuditTrail $audit,
    ) {
    }

    /** @throws StaffSignInResetRefused|\PaxofiCloud\Application\Staff\StaffPermissionDenied */
    public function reset(string $adminId, string $staffId, #[\SensitiveParameter] string $code, ClientContext $client): void
    {
        $this->authorizer->authorize($adminId, Permission::StaffManage, $client);
        $member = null;
        foreach ($this->directory->members() as $m) {
            if ($m['id'] === $staffId && $m['status'] === 'active') {
                $member = $m;
            }
        }
        if ($member === null) {
            $this->refuse(self::NOT_ACTIVE, $adminId, null, $client);
        }
        if (hash_equals($adminId, $staffId)) {
            $this->refuse(self::OWN_SIGN_IN, $adminId, $staffId, $client);
        }
        if (!self::allowed($this->directory, $staffId)) {
            $this->refuse(self::ADMIN_MEMBER, $adminId, $staffId, $client);
        }
        // Before the code, so wrong codes count too.
        $retry = $this->limiter->hit('staff:sign_in_reset:' . $adminId, self::ATTEMPTS_PER_HOUR, 3600);
        if ($retry > 0) {
            $this->refuse(self::THROTTLED, $adminId, $staffId, $client, $retry);
        }
        if (!($this->stepUp)($adminId, $code, $client)) {
            $this->refuse(self::STEP_UP, $adminId, $staffId, $client);
        }
        $retry = $this->limiter->hit('staff:sign_in_reset_member:' . $staffId, self::PER_MEMBER_A_DAY, 86400);
        if ($retry > 0) {
            $this->refuse(self::THROTTLED, $adminId, $staffId, $client, $retry);
        }

        // A role may have been given since the check above.
        $this->reset->reset($member['email'], $client, $adminId, fn (string $id): bool => $id === $staffId && self::allowed($this->directory, $id));

        $names = array_column($this->directory->members(), 'full_name', 'id');
        // Every admin, also the one who did it: a stolen session is noticed by its owner.
        $this->alerts->send(EmailTemplates::STAFF_SIGN_IN_RESET_NOTICE, ['staff_name' => $member['full_name'], 'by_name' => $names[$adminId] ?? '']);
    }

    /** No open or waiting grant that manages staff. */
    public static function allowed(StaffDirectory $directory, string $staffId): bool
    {
        foreach (StaffRole::cases() as $role) {
            if (in_array(Permission::StaffManage, $role->permissions(), true) && $directory->hasOpenGrant($staffId, $role)) {
                return false;
            }
        }

        return true;
    }

    /** @throws StaffSignInResetRefused */
    private function refuse(string $reason, string $adminId, ?string $staffId, ClientContext $client, int $retryAfter = 0): never
    {
        $details = ['reason' => $reason, 'via' => 'console', 'actor' => $adminId];
        if ($staffId !== null) {
            $details['subject'] = $staffId;
        }
        $this->audit->record(AuditEventType::STAFF_SIGN_IN_RESET_REFUSED, AuditEvent::FAILURE, $client, details: $details);
        throw new StaffSignInResetRefused($reason, $retryAfter);
    }
}
