<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity\EmailChange;

use Paxofi\Core\Contracts\PasswordHasher;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailChangeStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Identity\SignIn\SignInAlerts;

/**
 * The old address undoes a change within 48 hours (SRS IAM-015; threat model
 * §6.34, T-70, T-72, T-73).
 *
 * Whoever moved the address knew the password, so the undo also replaces the
 * password with one nobody knows and ends every session. The owner then sets
 * a new password through "Forgot your password?", which now reaches the
 * restored address. Two-step verification is left as it is (R-7).
 */
final readonly class RevertEmailChange
{
    public const int PER_IP_LIMIT = 20;
    public const int WINDOW_SECONDS = 3600;
    public const string REVERTED_CHANGE = 'email_change_reverted';

    public function __construct(
        private EmailChangeStore $store,
        private PasswordHasher $hasher,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private Sessions $sessions,
        private SignInAlerts $alerts,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data the decoded request body: exactly `token`
     * @throws EmailChangeRefused
     */
    public function revert(#[\SensitiveParameter] array $data, ClientContext $client): void
    {
        $token = EmailChangeToken::from($data);
        $retry = $this->limiter->hit('email-change:revert:ip:' . hash('sha256', $client->ip), self::PER_IP_LIMIT, self::WINDOW_SECONDS);
        if ($retry > 0) {
            throw EmailChangeRefused::throttled($retry);
        }

        // A password nobody knows, hashed before the transaction so no lock waits on Argon2id.
        $voidPassword = $this->hasher->hash(base64_encode(random_bytes(32)));
        $identityId = $this->transactions->transaction(function () use ($token, $voidPassword): string {
            $now = $this->clock->now();
            $change = $this->store->consumeUndo(hash('sha256', $token), $now);
            if ($change === null) {
                throw new EmailChangeRefused(EmailChangeRefused::LINK_INVALID);
            }
            // T-72: reserved, so this only fails if something bypassed the reservation.
            if ($this->store->addressHeldByAnother($change['old_email_lookup'], $change['identity_id'])) {
                throw new EmailChangeRefused(EmailChangeRefused::UNAVAILABLE);
            }
            $this->store->applyUndo($change['change_id'], $change['identity_id'], $change['old_email'], $change['old_email_lookup'], $voidPassword, $now);

            return $change['identity_id'];
        });

        $ended = $this->sessions->revokeAll($identityId);
        $this->audit->record(AuditEventType::EMAIL_CHANGE_REVERTED, AuditEvent::SUCCESS, $client, $identityId, null, ['sessions_ended' => $ended]);
        $this->alerts->securityChanged($identityId, $client, self::REVERTED_CHANGE);
    }
}
