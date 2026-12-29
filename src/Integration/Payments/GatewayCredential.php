<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Payments;

use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Domain\Payments\GatewayKeyGuard;
use PaxofiCloud\Domain\Payments\GatewayMode;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * A decrypted gateway credential (PY-2): the JSON the intake stored, read
 * into named fields. The secret key must be of the mode this environment
 * allows, checked before every call (PY-4); the values never appear in debug
 * output and the object refuses serialisation.
 */
final class GatewayCredential
{
    private const string HASH = '/^[\x21-\x7E]{32,128}$/D';

    private function __construct(
        private readonly string $credentialId,
        private readonly string $secretKey,
        private readonly ?string $webhookHash,
        private readonly ?string $signingSecret,
    ) {
    }

    /** @throws GatewayUnavailable credential_invalid, key_mode_mismatch */
    public static function from(Gateway $gateway, ProviderCredential $stored, GatewayMode $required): self
    {
        try {
            $fields = json_decode($stored->reveal(), true, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new GatewayUnavailable('credential_invalid');
        }
        $key = is_array($fields) ? ($fields['secret_key'] ?? null) : null;
        // RK-7: the old single test key works until its replacement is entered; a restricted key never comes alone.
        $oldTestKey = $gateway === Gateway::Paystack && is_string($key) && str_starts_with($key, 'sk_test_');
        $expected = match (true) {
            $gateway === Gateway::Flutterwave => ['secret_key', 'webhook_secret_hash'],
            $oldTestKey => ['secret_key'],
            default => ['secret_key', 'webhook_signing_secret'],
        };
        if (!is_array($fields) || array_keys($fields) !== $expected) {
            throw new GatewayUnavailable('credential_invalid');
        }
        $hash = $fields['webhook_secret_hash'] ?? null;
        $signing = $fields['webhook_signing_secret'] ?? null;
        if (!is_string($key) || GatewayKeyGuard::modeOf($gateway, $key) === null) {
            throw new GatewayUnavailable('credential_invalid');
        }
        if ($gateway === Gateway::Flutterwave && (!is_string($hash) || preg_match(self::HASH, $hash) !== 1)) {
            throw new GatewayUnavailable('credential_invalid');
        }
        if ($signing !== null && (!is_string($signing) || preg_match(ProviderConnection::PAYSTACK_SIGNING_FORMAT, $signing) !== 1)) {
            throw new GatewayUnavailable('credential_invalid');
        }
        if (!GatewayKeyGuard::allows($gateway, $key, $required)) {
            throw new GatewayUnavailable('key_mode_mismatch');
        }

        return new self($stored->credentialId, $key, is_string($hash) ? $hash : null, $signing);
    }

    /** The secret key as the transport's bearer credential. */
    public function bearer(): ProviderCredential
    {
        return new ProviderCredential($this->credentialId, $this->secretKey);
    }

    /** Paystack's webhook signing secret (RK-4); null while the old test key is stored. */
    public function signingSecret(): ?string
    {
        return $this->signingSecret;
    }

    /** The old test key, which signs the deprecated header itself (RK-7). */
    public function oldSigningKey(): string
    {
        return $this->signingSecret === null ? $this->secretKey : throw new \LogicException('A signing secret is stored (RK-6).');
    }

    /** Flutterwave's static secret hash, sent back in `verif-hash`. */
    public function webhookHash(): string
    {
        return $this->webhookHash ?? throw new GatewayUnavailable('credential_invalid');
    }

    public function __debugInfo(): array
    {
        return ['credentialId' => $this->credentialId, 'secretKey' => '[redacted]', 'webhookHash' => '[redacted]', 'signingSecret' => '[redacted]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Gateway credentials must not be serialised.');
    }
}
