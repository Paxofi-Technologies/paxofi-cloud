<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Infrastructure\Secrets\DecryptionFailed;
use PaxofiCloud\Infrastructure\Secrets\ProviderCredentialWriter;
use PaxofiCloud\Infrastructure\Secrets\StoredCredential;
use PaxofiCloud\Integration\Provider\ProviderCredential;
use PaxofiCloud\Integration\Provider\ProviderCredentialSource;

/** A credential store in memory; `unreadable` acts like a changed key ring until the next save. */
final class InMemoryCredentialVault implements ProviderCredentialSource, ProviderCredentialWriter
{
    /** @var array<string, string> credential ID => secret */
    public array $saved = [];
    public bool $unreadable = false;

    public function save(StoredCredential $credential, #[\SensitiveParameter] string $secret, \DateTimeImmutable $reviewDueOn): void
    {
        $this->saved[$credential->id] = $secret;
        $this->unreadable = false;
    }

    public function load(string $credentialId): ProviderCredential
    {
        if ($this->unreadable) {
            throw new DecryptionFailed('Unknown key ID.');
        }

        return new ProviderCredential($credentialId, $this->saved[$credentialId] ?? throw new \OutOfBoundsException('No provider credential.'));
    }
}
