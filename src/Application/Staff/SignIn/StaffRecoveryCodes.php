<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\SignIn;

use Paxofi\Core\Contracts\PasswordHasher;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Audit\AuditEvent;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\RateLimiter;
use PaxofiCloud\Application\Contracts\StaffCredentialStore;
use PaxofiCloud\Application\Identity\Mfa\MfaCrypto;
use PaxofiCloud\Application\Identity\Mfa\RecoveryCodes;

/**
 * A staff member's own recovery codes (THREAT-MODEL-IDENTITY.md §6.28, T-62):
 * how many are left, and a new set of 10 that replaces the old one. A new set
 * needs the member's password and a current authenticator code or an unused
 * recovery code in the same request. The plain codes leave only in the return
 * value of `regenerate`, once.
 */
final readonly class StaffRecoveryCodes
{
    public const int ATTEMPTS = 5;
    public const int WINDOW_SECONDS = 900;

    public function __construct(
        private StaffCredentialStore $credentials,
        private ?MfaCrypto $crypto,
        private ?StaffSecondFactor $secondFactor,
        private PasswordHasher $hasher,
        private TransactionManager $transactions,
        private RateLimiter $limiter,
        private AuditTrail $audit,
        private StaffRecoveryCodeAlerts $alerts,
    ) {
    }

    /** @return array{totp_enabled: bool, recovery_codes_left: int} */
    public function status(string $staffId): array
    {
        $enabled = ($this->credentials->totp($staffId)['confirmed'] ?? false) === true;

        return ['totp_enabled' => $enabled, 'recovery_codes_left' => $enabled ? $this->credentials->recoveryCodesLeft($staffId) : 0];
    }

    /**
     * @return list<string> the new codes, shown once
     * @throws StaffRecoveryCodesRefused
     */
    public function regenerate(string $staffId, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $code, ClientContext $client): array
    {
        $retry = $this->limiter->hit('staff:recovery_codes:' . $staffId, self::ATTEMPTS, self::WINDOW_SECONDS);
        if ($retry > 0) {
            $this->refuse(StaffRecoveryCodesRefused::THROTTLED, $staffId, $client, $retry);
        }
        $crypto = $this->crypto;
        if ($crypto === null || $this->secondFactor === null) {
            $this->refuse(StaffRecoveryCodesRefused::UNAVAILABLE, $staffId, $client);
        }
        if (!$this->status($staffId)['totp_enabled']) {
            $this->refuse(StaffRecoveryCodesRefused::NOT_SET_UP, $staffId, $client);
        }
        // The password first, so a wrong password never spends a recovery code.
        $hash = $this->credentials->passwordHash($staffId);
        if ($hash === null || strlen($password) > 1024 || !$this->hasher->verify($password, $hash)
            || !$this->secondFactor->verifyStepUp($staffId, $code, $client)) {
            $this->refuse(StaffRecoveryCodesRefused::STEP_UP, $staffId, $client);
        }

        $codes = RecoveryCodes::generate();
        $hashes = array_map(static fn (string $c): string => (string) $crypto->recoveryCodes->hash($c), $codes);
        if (!$this->transactions->transaction(fn (): bool => $this->credentials->replaceRecoveryCodes($staffId, $hashes))) {
            $this->refuse(StaffRecoveryCodesRefused::NOT_SET_UP, $staffId, $client);
        }
        $this->alerts->regenerated($staffId, $client);

        return $codes;
    }

    /** @throws StaffRecoveryCodesRefused */
    private function refuse(string $reason, string $staffId, ClientContext $client, int $retryAfter = 0): never
    {
        $this->audit->record(AuditEventType::STAFF_RECOVERY_CODES_REFUSED, AuditEvent::FAILURE, $client, details: ['subject' => $staffId, 'reason' => $reason]);

        throw new StaffRecoveryCodesRefused($reason, $retryAfter);
    }
}
