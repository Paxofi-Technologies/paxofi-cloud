<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Staff\Passkeys;

use PaxofiCloud\Application\Contracts\CeremonyStore;

/**
 * The short-lived token a passkey step-up returns (THREAT-MODEL-IDENTITY.md
 * §6.29, T-63). It stands in for the authenticator code once: 256 random
 * bits, stored only as a hash, bound to one member, valid 2 minutes, and
 * spent on first use whether or not the action then succeeds.
 */
final readonly class StaffStepUpTokens
{
    public const int TTL_SECONDS = 120;
    private const string PURPOSE = 'step_up_token';

    public function __construct(private CeremonyStore $store)
    {
    }

    public function issue(string $staffId): string
    {
        $token = PasskeyTokens::newToken();
        $this->store->put(self::key($token), ['purpose' => self::PURPOSE, 'staff_id' => $staffId], self::TTL_SECONDS);

        return $token;
    }

    /** True once for a token issued to this member; the token is gone afterwards. */
    public function redeem(string $staffId, #[\SensitiveParameter] string $token): bool
    {
        if (!PasskeyTokens::isToken($token)) {
            return false;
        }
        $state = $this->store->take(self::key($token));

        return $state !== null
            && ($state['purpose'] ?? '') === self::PURPOSE
            && hash_equals($state['staff_id'] ?? '', $staffId);
    }

    public static function looksLikeToken(string $value): bool
    {
        return PasskeyTokens::isToken($value);
    }

    /** A separate key space from ceremony IDs, so a ceremony ID can never redeem as a token. */
    private static function key(string $token): string
    {
        return hash('sha256', 'staff-step-up-token:' . $token);
    }
}
