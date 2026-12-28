<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Support;

/** Reads the tables of docs/engineering/API-CONTRACT.md, so the tests compare the code with the page people read. */
final class ApiContract
{
    /** @return array<string, array{access: string, takes: string, statuses: list<int>, returns: list<string>}> route => its row; `returns` is empty when the answer is not JSON */
    public static function routes(): array
    {
        $routes = [];
        foreach (self::rows('/^\| `((?:GET|POST) \/api\/v1[^`]*)` \| ([^|]+) \| ([^|]+) \| ([0-9, ]+) \| ([^|]+) \|$/m') as [, $route, $access, $takes, $statuses, $returns]) {
            preg_match_all('/`([a-z_]+)`/', $returns, $fields);
            $routes[$route] = ['access' => $access, 'takes' => $takes, 'statuses' => self::numbers($statuses), 'returns' => $fields[1]];
        }

        return $routes;
    }

    /** @return array<string, list<int>> error code => the statuses it is sent with */
    public static function errors(): array
    {
        $errors = [];
        foreach (self::rows('/^\| `([a-z_]+)` \| ([0-9, ]+) \| [^|]+ \|$/m') as [, $code, $statuses]) {
            $errors[$code] = self::numbers($statuses);
        }

        return $errors;
    }

    public static function text(): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . '/docs/engineering/API-CONTRACT.md');
    }

    /** @return list<int> */
    private static function numbers(string $list): array
    {
        return array_map(intval(...), explode(', ', trim($list)));
    }

    /** @return list<array<string>> */
    private static function rows(string $pattern): array
    {
        preg_match_all($pattern, self::text(), $rows, PREG_SET_ORDER);

        return $rows;
    }
}
