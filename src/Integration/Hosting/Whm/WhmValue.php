<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Hosting\Whm;

use PaxofiCloud\Application\Contracts\HostingServerUnreadable;

/** Reads single values from a WHM answer strictly: anything not in the documented form is a bad answer (THREAT-MODEL-HOSTING.md HO-76). */
final class WhmValue
{
    private const string NUMBER = '/^[0-9]{1,15}(?:\.[0-9]{1,6})?$/D';

    /**
     * @param array<array-key, mixed> $data
     * @return list<array<array-key, mixed>>
     */
    public static function rows(array $data, string $key): array
    {
        $rows = $data[$key] ?? null;
        if (!is_array($rows) || !array_is_list($rows)) {
            throw self::bad();
        }
        $clean = [];
        foreach ($rows as $row) {
            $clean[] = is_array($row) ? $row : throw self::bad();
        }

        return $clean;
    }

    /** @param array<array-key, mixed> $row */
    public static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_string($value) && $value !== '' && strlen($value) <= 255 ? $value : throw self::bad();
    }

    /** @param array<array-key, mixed> $row */
    public static function flag(array $row, string $key): bool
    {
        return match ($row[$key] ?? null) {
            1, '1' => true,
            0, '0' => false,
            default => throw self::bad(),
        };
    }

    /**
     * A size or count, rounded up. $unit is a letter the server may write behind it ("14M").
     *
     * @param array<array-key, mixed> $row
     */
    public static function number(array $row, string $key, string $unit = ''): int
    {
        $value = $row[$key] ?? null;
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }
        if (is_string($value) && $unit !== '' && str_ends_with($value, $unit)) {
            $value = substr($value, 0, -strlen($unit));
        }
        if (!is_string($value) || preg_match(self::NUMBER, $value) !== 1) {
            throw self::bad();
        }

        return (int) ceil((float) $value);
    }

    /**
     * A limit: null when the server writes "unlimited".
     *
     * @param array<array-key, mixed> $row
     */
    public static function limit(array $row, string $key, string $unit = ''): ?int
    {
        return ($row[$key] ?? null) === 'unlimited' ? null : self::number($row, $key, $unit);
    }

    public static function bad(): HostingServerUnreadable
    {
        return new HostingServerUnreadable(HostingServerUnreadable::BAD_ANSWER);
    }

    private function __construct()
    {
    }
}
