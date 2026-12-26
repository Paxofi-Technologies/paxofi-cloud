<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Contracts;

/** Seals a cPanel link to the browser that asked (THREAT-MODEL-HOSTING.md HO-16). */
interface HostingLinkSealer
{
    /** @return array{public: string, secret: string} base64 */
    public function newKey(): array;

    public function seal(string $publicKey, #[\SensitiveParameter] string $link): string;

    /** Null when the key is not the one the link was sealed to. */
    public function open(#[\SensitiveParameter] string $secretKey, string $sealed): ?string;
}
