<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity\PasswordReset;

use Paxofi\Core\Contracts\PasswordHasher;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\BreachedPasswordCheck;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\PasswordResetStore;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Identity\Registration\RegistrationInput;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Identity\SignIn\SignInAlerts;

/**
 * Sets a new password from a reset link (SRS IAM-012; threat model D-2, D-8,
 * T-25, T-27).
 *
 * The token is looked up by its SHA-256 only, consumed atomically with the
 * password change and can never be used twice. A reset ends every session
 * and signs nobody in: the customer signs in afresh, so two-step
 * verification still applies (D-8). Every link failure looks the same.
 */
final readonly class ResetPassword
{
    public const array FIELDS = ['token', 'password'];
    public const int PER_IP_LIMIT = 20;
    public const int WINDOW_SECONDS = 3600;

    public function __construct(
        private PasswordResetStore $identities,
        private PasswordHasher $hasher,
        private BreachedPasswordCheck $breaches,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private Sessions $sessions,
        private SignInAlerts $alerts,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data the decoded request body
     * @throws InvalidPasswordReset
     * @throws ResetLinkInvalid
     * @throws PasswordResetThrottled
     */
    public function reset(#[\SensitiveParameter] array $data, ClientContext $client): void
    {
        [$token, $password] = self::input($data);

        // Only well-formed attempts count, and they count before the hash (T-11).
        $retry = $this->limiter->hit('password-reset:submit:ip:' . hash('sha256', $client->ip), self::PER_IP_LIMIT, self::WINDOW_SECONDS);
        if ($retry > 0) {
            throw new PasswordResetThrottled($retry);
        }

        // T-06, as at sign-up. Checked before the link is used, so a refused
        // password leaves the link working for a second try.
        if ($this->breaches->isBreached($password) === true) {
            throw new InvalidPasswordReset(['password' => 'breached']);
        }

        $passwordHash = $this->hasher->hash($password);
        $identityId = $this->transactions->transaction(function () use ($token, $passwordHash): ?string {
            $identityId = $this->identities->consumeResetToken(hash('sha256', $token), $this->clock->now());
            if ($identityId !== null) {
                $this->identities->completeReset($identityId, $passwordHash);
            }

            return $identityId;
        });
        if (!is_string($identityId)) {
            throw new ResetLinkInvalid();
        }

        // D-8: every session ends; nothing new is issued here.
        $ended = $this->sessions->revokeAll($identityId);
        $this->audit->record(AuditEventType::PASSWORD_RESET, AuditEvent::SUCCESS, $client, $identityId, null, ['sessions_ended' => $ended]);
        $this->alerts->securityChanged($identityId, $client, 'password_reset');
    }

    /**
     * Exactly `token` and `password`. A token that cannot be ours is reported
     * as an unusable link; password errors use the sign-up codes (IAM-003).
     *
     * @param array<array-key, mixed> $data
     * @return array{string, string}
     * @throws InvalidPasswordReset
     * @throws ResetLinkInvalid
     */
    private static function input(#[\SensitiveParameter] array $data): array
    {
        $errors = [];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::FIELDS, true)) {
                $errors[is_string($key) && preg_match('/^[a-z_]{1,32}$/', $key) === 1 ? $key : '_unknown'] = 'unknown_field';
            }
        }
        $password = $data['password'] ?? null;
        $passwordError = RegistrationInput::passwordError($password);
        if ($passwordError !== null) {
            $errors['password'] = $passwordError;
        }
        if ($errors !== [] || !is_string($password)) {
            throw new InvalidPasswordReset($errors);
        }

        $token = $data['token'] ?? null;
        if (!is_string($token) || preg_match('/^[A-Za-z0-9_-]{43}$/', $token) !== 1) {
            throw new ResetLinkInvalid();
        }

        return [$token, $password];
    }
}
