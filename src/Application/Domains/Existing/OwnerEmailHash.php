<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Domains\Existing;

/**
 * A keyed hash of an owner's email (THREAT-MODEL-EXISTING-DOMAINS.md ED-3):
 * two equal addresses can be found without keeping either. The key is derived
 * from the provider worker's own key ring, so no other process can make one.
 */
final readonly class OwnerEmailHash
{
    private string $key;

    /** @param string $keyId names the key, so hashes made with an older one are read again */
    public function __construct(public string $keyId, #[\SensitiveParameter] string $masterKey)
    {
        $this->key = hash_hmac('sha256', 'existing-domains.owner-email.v1', $masterKey, true);
    }

    public function of(#[\SensitiveParameter] string $email): string
    {
        return hash_hmac('sha256', strtolower($email), $this->key);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['keyId' => $this->keyId, 'key' => '[redacted]'];
    }
}
