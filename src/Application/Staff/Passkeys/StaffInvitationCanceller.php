<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\Passkeys;

use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffDirectory;
use PaxofiCloud\Application\Contracts\StaffPasskeyStore;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;
use PaxofiCloud\Domain\Staff\StaffRole;

/**
 * Cancelling a staff invitation (identity threat model §6.27, T-60). Only
 * for a member who is still `invited`. In one transaction every open link
 * is deleted, every open role grant is revoked and the member becomes
 * `disabled`. Rows are kept, never deleted. Limited per acting manager; audited.
 */
final readonly class StaffInvitationCanceller
{
    public const int PER_ACTOR_PER_HOUR = 10;

    public function __construct(
        private StaffPasskeyStore $store,
        private StaffDirectory $directory,
        private StaffAuthorizer $authorizer,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     * @throws StaffInvitationRefused not_invited or throttled
     */
    public function cancel(string $actorId, string $staffId, ClientContext $client): void
    {
        $this->authorizer->authorize($actorId, Permission::StaffManage, $client);
        $staffId = strtolower($staffId);
        if (preg_match('/^[0-9a-f]{32}$/', $staffId) !== 1) {
            $this->refuse(StaffInvitationRefused::NOT_INVITED, $actorId, null, $client);
        }

        $wait = $this->limiter->hit('staff-invite-cancel:actor:' . $actorId, self::PER_ACTOR_PER_HOUR, 3600);
        if ($wait > 0) {
            $this->refuse(StaffInvitationRefused::THROTTLED, $actorId, $staffId, $client, $wait);
        }

        $cancelled = $this->transactions->transaction(function () use ($staffId, $actorId): bool {
            if ($this->store->invitedMemberForUpdate($staffId) === null) {
                return false;
            }
            $now = $this->clock->now();
            $this->store->cancelOpenInvitations($staffId);
            foreach (StaffRole::cases() as $role) {
                $this->directory->revokeGrant($staffId, $role, $actorId, $now);
            }

            return $this->store->disableInvitedMember($staffId);
        });
        if ($cancelled !== true) {
            $this->refuse(StaffInvitationRefused::NOT_INVITED, $actorId, $staffId, $client);
        }

        $this->audit->record(AuditEventType::STAFF_INVITATION_CANCELLED, AuditEvent::SUCCESS, $client, details: ['actor' => $actorId, 'subject' => $staffId]);
    }

    private function refuse(string $reason, string $actorId, ?string $staffId, ClientContext $client, int $retryAfter = 0): never
    {
        $details = ['actor' => $actorId, 'reason' => $reason, 'via' => 'cancel'];
        if ($staffId !== null) {
            $details['subject'] = $staffId;
        }
        $this->audit->record(AuditEventType::STAFF_INVITATION_REFUSED, AuditEvent::FAILURE, $client, details: $details);

        throw new StaffInvitationRefused($reason, $retryAfter);
    }
}
