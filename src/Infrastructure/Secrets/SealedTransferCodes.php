<?php

declare(strict_types=1);

namespace PaxofiCloud\Infrastructure\Secrets;

use PaxofiCloud\Application\Domains\TransferIn\TransferCodeSealer;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferCodeOpener;

/**
 * Transfer codes sealed to the provider worker's credential intake key
 * (THREAT-MODEL-PROVISIONING.md PV-261; provider connections PC-1, PC-6).
 * The web tier is built with the public key only and can seal but never open;
 * the provider worker opens. The domain is sealed with the code and checked
 * on opening, so a sealed code copied to another line is refused.
 */
final readonly class SealedTransferCodes implements TransferCodeSealer, TransferCodeOpener
{
    private const string PREFIX = 'transfer-in-v1';

    public function __construct(private SealedBox $box)
    {
    }

    public function seal(string $domain, #[\SensitiveParameter] string $code): string
    {
        return $this->box->seal(json_encode(['p' => self::PREFIX, 'd' => $domain, 'c' => $code], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    public function open(string $sealed, string $domain): ?string
    {
        try {
            $data = json_decode($this->box->open($sealed), true, 3, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($data) || ($data['p'] ?? null) !== self::PREFIX || !is_string($data['d'] ?? null) || !is_string($data['c'] ?? null)
            || !hash_equals($data['d'], $domain) || preg_match('/^[\x21-\x7E]{6,64}$/', $data['c']) !== 1) {
            return null;
        }

        return $data['c'];
    }
}
