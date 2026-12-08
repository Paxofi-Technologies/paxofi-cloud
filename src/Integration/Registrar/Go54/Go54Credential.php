<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Providers\ProviderConnection;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * The stored go54 secret is the JSON {username, api_key} written by the
 * provider worker (GO-2). The username (the reseller account email) travels
 * in the `username` header; the API key never travels: it only feeds the
 * hourly token (Go54Token).
 */
final class Go54Credential
{
    private function __construct(
        private readonly string $username,
        private readonly string $apiKey,
    ) {
    }

    /** @throws RegistrarUnavailable credential_invalid */
    public static function from(ProviderCredential $stored): self
    {
        try {
            $fields = json_decode($stored->reveal(), true, 2, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new RegistrarUnavailable('credential_invalid');
        }
        if (!is_array($fields) || array_keys($fields) !== ['username', 'api_key']) {
            throw new RegistrarUnavailable('credential_invalid');
        }
        ['username' => $username, 'api_key' => $apiKey] = $fields;
        if (!is_string($username) || strlen($username) > 254 || preg_match(ProviderConnection::GO54_USERNAME_FORMAT, $username) !== 1
            || !is_string($apiKey) || preg_match(ProviderConnection::GO54_KEY_FORMAT, $apiKey) !== 1) {
            throw new RegistrarUnavailable('credential_invalid');
        }

        return new self($username, $apiKey);
    }

    /**
     * The two authentication headers for a request made at $now.
     *
     * @return array{username: string, token: string}
     */
    public function headers(\DateTimeImmutable $now): array
    {
        return ['username' => $this->username, 'token' => Go54Token::compute($this->username, $this->apiKey, $now)];
    }

    public function __debugInfo(): array
    {
        return ['username' => '[redacted]', 'apiKey' => '[redacted]'];
    }

    public function __serialize(): array
    {
        throw new \LogicException('Registrar credentials must not be serialised.');
    }
}
