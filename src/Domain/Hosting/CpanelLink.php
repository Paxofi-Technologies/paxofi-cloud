<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/** Checks a one-time cPanel link before a customer is sent to it (THREAT-MODEL-HOSTING.md HO-17, H-04). */
final readonly class CpanelLink
{
    private const int PORT = 2083;
    private const int MAX_LENGTH = 1000;

    /** The link as given, or null when it does not lead to cPanel on that very server. */
    public static function checked(#[\SensitiveParameter] string $link, string $hostName): ?string
    {
        // Printable ASCII only, and none of the characters browsers and parsers read differently.
        if (strlen($link) > self::MAX_LENGTH || preg_match('/^[\x21-\x7e]+$/D', $link) !== 1 || preg_match('/[\\\\"\'<>`{}|^]/', $link) === 1) {
            return null;
        }
        $parts = parse_url($link);
        if ($parts === false || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') !== $hostName || ($parts['port'] ?? 0) !== self::PORT
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || preg_match('#^/cpsess[0-9]{4,20}/login/?$#D', $parts['path'] ?? '') !== 1
            || preg_match('/(^|&)session=[^&]+/', $parts['query'] ?? '') !== 1) {
            return null;
        }

        return $link;
    }
}
