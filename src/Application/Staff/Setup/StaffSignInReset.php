<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\Setup;

use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\StaffCredentialStore;
use PaxofiCloud\Application\Contracts\StaffPasskeyStore;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Staff\Passkeys\PasskeyTokens;
use PaxofiCloud\Application\Staff\Passkeys\StaffInvitations;
use PaxofiCloud\Application\Staff\Session\StaffSessions;

/**
 * Operator reset of a staff member's sign-in (THREAT-MODEL-IDENTITY.md §6.30,
 * T-64): for a member who lost the authenticator phone and has no recovery
 * code or passkey left. From the host (CLI) for anyone; from the Staff page
 * through StaffSignInResetByAdmin (§6.36), which decides who may reset whom.
 *
 * In one transaction the member goes back to invited, the password,
 * authenticator and recovery codes are removed, every passkey is disabled and
 * a fresh 24-hour setup link replaces any open one. Then every session ends.
 * Roles are kept. The link goes only to the stored address and is never
 * returned, so operator output cannot leak it.
 */
final readonly class StaffSignInReset
{
    public const string NOT_ACTIVE = 'not_active';

    public function __construct(
        private StaffPasskeyStore $members,
        private StaffCredentialStore $credentials,
        private StaffSessions $sessions,
        private TransactionManager $transactions,
        private EmailOutbox $outbox,
        private Clock $clock,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param string|null $adminId the staff manager who asked on the Staff page; null for an operator on the host
     * @param (\Closure(string): bool)|null $allowed asked again with the member's row locked; false refuses
     * @return string the member's staff ID
     * @throws StaffSignInResetRefused when no active member has this address
     */
    public function reset(string $email, ClientContext $client, ?string $adminId = null, ?\Closure $allowed = null): string
    {
        try {
            $address = new EmailAddress($email);
        } catch (\InvalidArgumentException) {
            $this->refuse($client, $adminId);
        }

        $token = PasskeyTokens::newToken();
        $staffId = $this->transactions->transaction(function () use ($address, $token, $adminId, $allowed): ?string {
            $member = $this->members->activeMemberWithEmailForUpdate($address->hash());
            if ($member === null || ($allowed !== null && !$allowed($member['staff_id']))) {
                return null;
            }
            $now = $this->clock->now();
            if (!$this->members->returnToInvited($member['staff_id'], $now)) {
                return null;
            }
            $this->credentials->clearSignIn($member['staff_id']);
            $this->members->cancelOpenInvitations($member['staff_id']);
            $this->members->addInvitation(hash('sha256', $token), $member['staff_id'], null, $now, $now->modify('+' . StaffInvitations::TTL_SECONDS . ' seconds'));
            // T-64: the stored address and name only.
            $this->outbox->enqueue(new EmailAddress($member['email']), EmailTemplates::STAFF_SIGN_IN_RESET, ['name' => $member['full_name'], 'token' => $token, 'by' => $adminId === null ? 'operator' : 'admin']);

            return $member['staff_id'];
        });
        if (!is_string($staffId)) {
            $this->refuse($client, $adminId);
        }

        $ended = $this->sessions->revokeAllExcept($staffId, null);
        $this->audit->record(AuditEventType::STAFF_SIGN_IN_RESET, AuditEvent::SUCCESS, $client, details: ['subject' => $staffId] + self::via($adminId) + ['sessions_ended' => $ended]);

        return $staffId;
    }

    /** @throws StaffSignInResetRefused */
    private function refuse(ClientContext $client, ?string $adminId): never
    {
        $this->audit->record(AuditEventType::STAFF_SIGN_IN_RESET_REFUSED, AuditEvent::FAILURE, $client, details: ['reason' => self::NOT_ACTIVE] + self::via($adminId));

        throw new StaffSignInResetRefused(self::NOT_ACTIVE);
    }

    /** @return array<string, string> */
    private static function via(?string $adminId): array
    {
        return $adminId === null ? ['via' => 'operator'] : ['via' => 'console', 'actor' => $adminId];
    }
}
