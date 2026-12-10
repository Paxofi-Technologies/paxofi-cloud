<?php

declare(strict_types=1);

namespace PaxofiCloud\Application\Provisioning\Registration;

/**
 * A full domain name as we register it: lower-case LDH or punycode labels,
 * at least two, 253 characters at most, no all-digit extension. Checked
 * before a name reaches a registrar request or a request path (PV-24).
 */
final class DomainNames
{
    private const string PATTERN = '/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/';

    public static function isValid(string $domain): bool
    {
        return strlen($domain) <= 253
            && preg_match(self::PATTERN, $domain) === 1
            && preg_match('/\.[0-9]+$/', $domain) !== 1;
    }

    /** The extension: everything after the first label ("example.com.ng" → "com.ng"). */
    public static function extension(string $domain): string
    {
        return explode('.', $domain, 2)[1] ?? '';
    }
}
