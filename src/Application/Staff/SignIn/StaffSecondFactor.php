<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\SignIn;

use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Contracts\Clock;
use PaxofiCloud\Application\Contracts\StaffCredentialStore;
use PaxofiCloud\Application\Identity\Mfa\MfaCrypto;
use PaxofiCloud\Application\Identity\Mfa\RecoveryCodes;
use PaxofiCloud\Application\Identity\Mfa\Totp;
use PaxofiCloud\Application\Staff\Passkeys\StaffStepUpTokens;

/**
 * A staff member's authenticator code (each time step once, T-13) or one of
 * their recovery codes (§6.20). The secret is bound to the staff ID, so a
 * customer's envelope can never decrypt as a staff secret.
 *
 * At step-up (§6.28, T-61) either one is accepted in place of the other:
 * six digits are an authenticator code, anything else must be a well-formed
 * recovery code. A recovery code used there is audited and emailed. A
 * passkey step-up token (§6.29, T-63) is also accepted, once.
 */
final readonly class StaffSecondFactor
{
    public function __construct(
        private StaffCredentialStore $store,
        private MfaCrypto $crypto,
        private Clock $clock,
        private ?StaffRecoveryCodeAlerts $alerts = null,
        private ?StaffStepUpTokens $stepUpTokens = null,
    ) {
    }

    /**
     * The check behind every staff step-up: a current authenticator code or
     * one unused recovery code (spent on success), or a passkey step-up token.
     */
    public function verifyStepUp(string $staffId, #[\SensitiveParameter] string $code, ClientContext $client): bool
    {
        if (preg_match('/^\d{6}$/', $code) === 1) {
            return $this->verifyCode($staffId, $code);
        }
        if (StaffStepUpTokens::looksLikeToken($code)) {
            return $this->stepUpTokens?->redeem($staffId, $code) ?? false;
        }
        if (strlen($code) > 64 || RecoveryCodes::normalise($code) === null || !$this->verifyRecoveryCode($staffId, $code)) {
            return false;
        }
        $this->alerts?->used($staffId, $client);

        return true;
    }

    public static function associatedData(string $staffId): string
    {
        return 'staff-totp:' . $staffId;
    }

    public function verifyCode(string $staffId, #[\SensitiveParameter] string $code): bool
    {
        $totp = $this->store->totp($staffId);
        if ($totp === null || !$totp['confirmed']) {
            return false;
        }
        $secret = $this->crypto->secrets->decrypt($totp['secret_envelope'], self::associatedData($staffId));
        $step = Totp::match($secret, $code, $this->clock->now(), $totp['last_used_step']);

        // The store re-checks the step atomically, so two requests racing with one code cannot both pass.
        return $step !== null && $this->store->recordTotpStep($staffId, $step);
    }

    public function verifyRecoveryCode(string $staffId, #[\SensitiveParameter] string $code): bool
    {
        $hash = $this->crypto->recoveryCodes->hash($code);

        return $hash !== null && $this->store->useRecoveryCode($staffId, $hash, $this->clock->now());
    }
}
