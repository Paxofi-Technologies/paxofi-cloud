<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\Passkeys;

use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffPasskeyStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Domain\Staff\Permission;

/**
 * Resending a staff invitation (identity threat model §6.26, T-59). Only for
 * a member who is still `invited`; the fresh link goes to the address stored
 * at invitation, never one in the request, and every older link is cancelled
 * in the same transaction. Limited per member and per acting manager; audited.
 */
final readonly class StaffInvitationResender
{
    public const int PER_MEMBER_PER_HOUR = 3;
    public const int PER_ACTOR_PER_HOUR = 10;

    public function __construct(
        private StaffPasskeyStore $store,
        private StaffAuthorizer $authorizer,
        private TransactionManager $transactions,
        private EmailOutbox $outbox,
        private RateLimiter $limiter,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @throws \PaxofiCloud\Application\Staff\StaffPermissionDenied
     * @throws StaffInvitationRefused not_invited or throttled
     */
    public function resend(string $actorId, string $staffId, ClientContext $client): void
    {
        $this->authorizer->authorize($actorId, Permission::StaffManage, $client);
        $staffId = strtolower($staffId);
        if (preg_match('/^[0-9a-f]{32}$/', $staffId) !== 1) {
            $this->refuse(StaffInvitationRefused::NOT_INVITED, $actorId, null, $client);
        }

        $wait = max(
            $this->limiter->hit('staff-invite-resend:actor:' . $actorId, self::PER_ACTOR_PER_HOUR, 3600),
            $this->limiter->hit('staff-invite-resend:member:' . $staffId, self::PER_MEMBER_PER_HOUR, 3600),
        );
        if ($wait > 0) {
            $this->refuse(StaffInvitationRefused::THROTTLED, $actorId, $staffId, $client, $wait);
        }

        $token = PasskeyTokens::newToken();
        $sent = $this->transactions->transaction(function () use ($staffId, $actorId, $token): bool {
            $member = $this->store->invitedMemberForUpdate($staffId);
            if ($member === null) {
                return false;
            }
            $now = $this->clock->now();
            $this->store->cancelOpenInvitations($staffId);
            $this->store->addInvitation(hash('sha256', $token), $staffId, $actorId, $now, $now->modify('+' . StaffInvitations::TTL_SECONDS . ' seconds'));
            // T-59: always the stored address and name, never anything from the request.
            $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::STAFF_INVITATION, ['name' => $member['full_name'], 'token' => $token]);

            return true;
        });
        if ($sent !== true) {
            $this->refuse(StaffInvitationRefused::NOT_INVITED, $actorId, $staffId, $client);
        }

        $this->audit->record(AuditEventType::STAFF_INVITATION_RESENT, AuditEvent::SUCCESS, $client, details: ['actor' => $actorId, 'subject' => $staffId]);
    }

    private function refuse(string $reason, string $actorId, ?string $staffId, ClientContext $client, int $retryAfter = 0): never
    {
        $details = ['actor' => $actorId, 'reason' => $reason, 'via' => 'resend'];
        if ($staffId !== null) {
            $details['subject'] = $staffId;
        }
        $this->audit->record(AuditEventType::STAFF_INVITATION_REFUSED, AuditEvent::FAILURE, $client, details: $details);

        throw new StaffInvitationRefused($reason, $retryAfter);
    }
}
