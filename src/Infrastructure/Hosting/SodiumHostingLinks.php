<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Hosting;

use PaxofiCloud\Application\Contracts\HostingLinkSealer;
use PaxofiCloud\Infrastructure\Secrets\SealedBox;

/** libsodium sealed boxes with a new key pair per request (THREAT-MODEL-HOSTING.md HO-16). */
final readonly class SodiumHostingLinks implements HostingLinkSealer
{
    public function newKey(): array
    {
        return SealedBox::generateKeyPair();
    }

    public function seal(string $publicKey, #[\SensitiveParameter] string $link): string
    {
        return SealedBox::forSealing($publicKey)->seal($link);
    }

    public function open(#[\SensitiveParameter] string $secretKey, string $sealed): ?string
    {
        $raw = base64_decode($secretKey, true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_BOX_SECRETKEYBYTES) {
            return null;
        }
        try {
            return SealedBox::forOpening(base64_encode(sodium_crypto_box_publickey_from_secretkey($raw)), $secretKey)->open($sealed);
        } catch (\UnexpectedValueException|\InvalidArgumentException) {
            return null;
        }
    }
}
