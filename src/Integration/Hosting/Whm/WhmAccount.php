<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Whm;

use PaxofiCloud\Application\Hosting\FoundHostingAccount;

/** One account in WHM's answer to `listaccts` (THREAT-MODEL-HOSTING.md HO-14, HO-75), read the same way before a change and before a deletion. */
final class WhmAccount
{
    /** Our own user names only (HO-12): nothing else is ever asked for or named. */
    private const string USER = '/^[a-z][a-z0-9]{7}$/D';

    /** @return array{searchtype: string, searchmethod: string, search: string} */
    public static function search(string $userName): array
    {
        return ['searchtype' => 'user', 'searchmethod' => 'exact', 'search' => self::user($userName)];
    }

    public static function user(string $userName): string
    {
        return preg_match(self::USER, $userName) === 1 ? $userName : throw new \InvalidArgumentException('Not a hosting user name of ours.');
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>|null null only for an empty list
     */
    public static function row(array $data, string $userName): ?array
    {
        $rows = WhmValue::rows($data, 'acct');
        if ($rows === []) {
            return null;
        }
        if (count($rows) !== 1 || ($rows[0]['user'] ?? null) !== $userName) {
            throw WhmValue::bad();
        }

        return $rows[0];
    }

    /** @param array<array-key, mixed>|null $row */
    public static function found(?array $row): ?FoundHostingAccount
    {
        if ($row === null) {
            return null;
        }
        $reason = null;
        if (WhmValue::flag($row, 'suspended')) {
            $reason = is_string($row['suspendreason'] ?? null) ? substr($row['suspendreason'], 0, 255) : '';
        }

        return new FoundHostingAccount(strtolower(WhmValue::text($row, 'domain')), WhmValue::text($row, 'plan'), $reason);
    }

    private function __construct()
    {
    }
}
