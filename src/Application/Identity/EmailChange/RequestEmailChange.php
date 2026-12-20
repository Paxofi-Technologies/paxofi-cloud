<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Identity\EmailChange;

use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\EmailChangeStore;
use PaxofiCloud\Application\Contracts\EmailOutbox;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Identity\Mfa\InvalidMfaInput;
use PaxofiCloud\Application\Identity\Mfa\MfaSettings;
use PaxofiCloud\Application\Identity\Mfa\MfaThrottled;
use PaxofiCloud\Application\Identity\Mfa\MfaUnavailable;
use PaxofiCloud\Application\Identity\Registration\RegisterCustomer;
use PaxofiCloud\Application\Identity\SignIn\SignInAlerts;

/**
 * A signed-in customer asks to move their sign-in address (SRS IAM-015;
 * threat model §6.34, T-70, T-71, T-74).
 *
 * The password and, while two-step verification is on, a code are checked in
 * the same request. A free address gets a 24-hour confirmation link; a taken
 * or reserved one gets nothing, and the caller cannot tell the difference.
 * The current address is told either way.
 */
final readonly class RequestEmailChange
{
    public const string STEP_UP_ACTION = 'email_change';
    public const int PER_IDENTITY_LIMIT = 5;
    public const int PER_ADDRESS_LIMIT = 3;
    public const int WINDOW_SECONDS = 3600;
    /** T-73: a confirmation link lasts 24 hours. */
    public const int TOKEN_TTL_SECONDS = 86_400;
    public const string REQUESTED_CHANGE = 'email_change_requested';
    private const array PROOF = ['password' => true, 'code' => true, 'recovery_code' => true];

    public function __construct(
        private EmailChangeStore $store,
        private EmailOutbox $outbox,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private Clock $clock,
        private MfaSettings $stepUp,
        private SignInAlerts $alerts,
        private AuditTrail $audit,
    ) {
    }

    /**
     * @param array<array-key, mixed> $data the decoded request body: email, password, code or recovery_code
     * @throws EmailChangeRefused
     * @throws InvalidMfaInput
     * @throws MfaThrottled
     * @throws MfaUnavailable
     */
    public function request(string $identityId, #[\SensitiveParameter] array $data, ClientContext $client): void
    {
        $proof = array_intersect_key($data, self::PROOF);
        $email = self::email(array_diff_key($data, self::PROOF));

        // T-74: cheap limits before the Argon2id check; keys hold hashes only.
        $retry = $this->limiter->hit('email-change:identity:' . $identityId, self::PER_IDENTITY_LIMIT, self::WINDOW_SECONDS);
        if ($retry > 0) {
            throw EmailChangeRefused::throttled($retry);
        }
        $this->stepUp->stepUp($identityId, $proof, $client, self::STEP_UP_ACTION);
        $retry = $this->limiter->hit('email-change:address:' . $email->hash(), self::PER_ADDRESS_LIMIT, self::WINDOW_SECONDS);
        if ($retry > 0) {
            throw EmailChangeRefused::throttled($retry);
        }

        $sent = $this->transactions->transaction(function () use ($identityId, $email): bool {
            $now = $this->clock->now();
            $identity = $this->store->identityForUpdate($identityId);
            if ($identity === null || $identity['status'] !== 'active') {
                throw new EmailChangeRefused(EmailChangeRefused::ACCOUNT_UNAVAILABLE);
            }
            if (hash_equals(hash('sha256', strtolower($identity['email'])), $email->hash())) {
                throw EmailChangeRefused::invalid(['email' => 'unchanged']);
            }
            // T-72: one change at a time, so an undo link restores what its email says.
            if ($this->store->undoWindowOpen($identityId, $now)) {
                throw new EmailChangeRefused(EmailChangeRefused::COOLDOWN);
            }
            // T-71: a taken or reserved address gets nothing; the answer is the same.
            if ($this->store->addressUnavailable($email->hash(), $now)) {
                return false;
            }
            $token = RegisterCustomer::newToken();
            $this->store->replaceRequest($identityId, hash('sha256', $token), $email->value, $email->hash(), $now->modify('+' . self::TOKEN_TTL_SECONDS . ' seconds'));
            $this->outbox->enqueue($email, EmailTemplates::EMAIL_CHANGE_CONFIRM, ['name' => $identity['full_name'], 'token' => $token]);

            return true;
        });

        $this->audit->record(
            AuditEventType::EMAIL_CHANGE_REQUESTED,
            $sent ? AuditEvent::SUCCESS : AuditEvent::FAILURE,
            $client,
            $identityId,
            null,
            $sent ? [] : ['reason' => 'address_unavailable'],
        );
        // §6.34: the current address hears about it before anything changes.
        $this->alerts->securityChanged($identityId, $client, self::REQUESTED_CHANGE);
    }

    /**
     * Exactly `email` once the step-up fields are removed.
     *
     * @param array<array-key, mixed> $data
     * @throws EmailChangeRefused
     */
    private static function email(array $data): EmailAddress
    {
        $errors = [];
        foreach (array_keys($data) as $key) {
            if ($key !== 'email') {
                $errors[is_string($key) && preg_match('/^[a-z_]{1,32}$/', $key) === 1 ? $key : '_unknown'] = 'unknown_field';
            }
        }
        $raw = $data['email'] ?? null;
        if (!is_string($raw)) {
            throw EmailChangeRefused::invalid($errors + ['email' => 'required']);
        }
        try {
            $email = new EmailAddress($raw);
        } catch (\InvalidArgumentException) {
            throw EmailChangeRefused::invalid($errors + ['email' => 'invalid']);
        }
        if ($errors !== []) {
            throw EmailChangeRefused::invalid($errors);
        }

        return $email;
    }
}
