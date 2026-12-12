<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity\PasswordReset;

use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\PasswordResetStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Identity\Challenge\ChallengeGate;
use PaxofiCloud\Application\Identity\Challenge\ChallengeRequired;
use PaxofiCloud\Application\Identity\Challenge\ChallengeUnavailable;
use PaxofiCloud\Application\Identity\Registration\RegisterCustomer;

/**
 * "Forgot your password?" (SRS IAM-012; threat model D-7, T-25, T-26).
 *
 * The caller always gets the same outcome for a well-formed address. Only an
 * active account gets a link; a pending sign-up, a suspended account and an
 * unknown address get nothing, so the answer reveals no account (D-7). A new
 * request replaces every older unused link.
 */
final readonly class RequestPasswordReset
{
    public const int PER_IP_LIMIT = 10;
    public const int PER_EMAIL_LIMIT = 3;
    public const int WINDOW_SECONDS = 3600;
    /** T-25: a reset link lasts 30 minutes. */
    public const int TOKEN_TTL_SECONDS = 1800;

    public function __construct(
        private PasswordResetStore $identities,
        private EmailOutbox $outbox,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private ChallengeGate $challenge,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data the decoded request body
     * @throws InvalidPasswordReset
     * @throws PasswordResetThrottled
     * @throws ChallengeRequired
     * @throws ChallengeUnavailable
     */
    public function request(array $data, ClientContext $client): void
    {
        $email = self::email($data);

        // Cheap limits first, keyed by hashes only, then the bot check (§6.12).
        $retry = max(
            $this->limiter->hit('password-reset:ip:' . hash('sha256', $client->ip), self::PER_IP_LIMIT, self::WINDOW_SECONDS),
            $this->limiter->hit('password-reset:email:' . $email->hash(), self::PER_EMAIL_LIMIT, self::WINDOW_SECONDS),
        );
        if ($retry > 0) {
            throw new PasswordResetThrottled($retry);
        }
        $this->challenge->assertHuman(ChallengeGate::token($data), ChallengeGate::PASSWORD_RESET, $client->ip);

        $sentTo = $this->transactions->transaction(function () use ($email): ?string {
            $existing = $this->identities->findByEmailLookupForUpdate($email->hash());
            if ($existing === null || $existing['status'] !== 'active') {
                return null;
            }

            $token = RegisterCustomer::newToken();
            $expires = $this->clock->now()->modify('+' . self::TOKEN_TTL_SECONDS . ' seconds');
            $this->identities->replaceResetToken($existing['id'], hash('sha256', $token), $expires);
            $this->outbox->enqueue($email, EmailTemplates::PASSWORD_RESET, ['name' => $existing['full_name'], 'token' => $token]);

            return $existing['id'];
        });
        if (is_string($sentTo)) {
            $this->audit->record(AuditEventType::PASSWORD_RESET_REQUESTED, AuditEvent::SUCCESS, $client, $sentTo);
        }
    }

    /**
     * Exactly `email` (plus the challenge token); anything else makes the request invalid.
     *
     * @param array<array-key, mixed> $data
     * @throws InvalidPasswordReset
     */
    private static function email(array $data): EmailAddress
    {
        $errors = [];
        foreach (array_keys($data) as $key) {
            if ($key !== 'email' && $key !== ChallengeGate::FIELD) {
                $errors[is_string($key) && preg_match('/^[a-z_]{1,32}$/', $key) === 1 ? $key : '_unknown'] = 'unknown_field';
            }
        }
        $raw = $data['email'] ?? null;
        if (!is_string($raw)) {
            throw new InvalidPasswordReset($errors + ['email' => 'required']);
        }
        try {
            $email = new EmailAddress($raw);
        } catch (\InvalidArgumentException) {
            throw new InvalidPasswordReset($errors + ['email' => 'invalid']);
        }
        if ($errors !== []) {
            throw new InvalidPasswordReset($errors);
        }

        return $email;
    }
}
