<?php

declare(strict_types=1);

namespace PaxofiCloud\Domain\Hosting;

/**
 * HO-4: a server's name must end in the one suffix fixed in the deploy
 * settings, so a stolen staff session cannot add a server that collects the
 * WHM token. Without a suffix no server can be added.
 */
final class ServerHostName
{
    public static function isOurs(string $hostName, string $suffix): bool
    {
        if ($suffix === '' || !self::wellFormed($suffix) || !self::wellFormed($hostName)) {
            return false;
        }

        return str_ends_with($hostName, '.' . $suffix);
    }

    private static function wellFormed(string $name): bool
    {
        return strlen($name) <= 190
            && preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)+$/D', $name) === 1
            && preg_match('/\.\d+$/D', $name) !== 1;
    }

    private function __construct()
    {
    }
}
