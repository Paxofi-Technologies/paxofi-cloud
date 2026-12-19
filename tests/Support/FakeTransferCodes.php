<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

use PaxofiCloud\Application\Domains\TransferIn\TransferCodeSealer;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferCodeOpener;

/** Reversible stand-in for the sealed box: base64url of "domain|code", long enough for the line's shape rule. */
final class FakeTransferCodes implements TransferCodeSealer, TransferCodeOpener
{
    public int $sealed = 0;

    public function seal(string $domain, #[\SensitiveParameter] string $code): string
    {
        $this->sealed++;

        return rtrim(strtr(base64_encode(str_pad($domain . '|' . $code, 40, '#')), '+/', '-_'), '=');
    }

    public function open(string $sealed, string $domain): ?string
    {
        $plain = rtrim((string) base64_decode(strtr($sealed, '-_', '+/'), true), '#');
        [$d, $c] = array_pad(explode('|', $plain, 2), 2, '');

        return $d === $domain && $c !== '' ? $c : null;
    }
}
