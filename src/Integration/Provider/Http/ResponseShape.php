<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Provider\Http;

/**
 * The value-free shape of a JSON reply (THREAT-MODEL-DOMAIN-PRICING.md GO-10,
 * GO-T9): field names and value types only, never a value. Used to learn an
 * undocumented provider's response format without storing account data.
 *
 * `{"balance": 1500, "items": [{"tld": "ng"}]}` becomes
 * `{balance:number,items:list[1]<{tld:string}>}`. Field names are cut to 40
 * characters and anything outside [A-Za-z0-9_.-] becomes `?`; objects show at
 * most 40 fields, lists their first element, nesting stops at 6 levels, and
 * the whole shape at 4,000 characters.
 */
final class ResponseShape
{
    public const int MAX_DEPTH = 6;
    public const int MAX_FIELDS = 40;
    public const int MAX_NAME = 40;
    public const int MAX_LENGTH = 4000;

    /** The shape of a JSON body, or null if the body is not JSON. */
    public static function of(string $body): ?string
    {
        if (trim($body) === '') {
            return null;
        }
        try {
            $decoded = json_decode($body, false, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            return null;
        }
        $shape = self::describe($decoded, 0);

        return strlen($shape) > self::MAX_LENGTH ? substr($shape, 0, self::MAX_LENGTH - 3) . '...' : $shape;
    }

    private static function describe(mixed $value, int $depth): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => 'bool',
            is_int($value), is_float($value) => 'number',
            is_string($value) => 'string',
            is_array($value) => self::list($value, $depth),
            $value instanceof \stdClass => self::object($value, $depth),
            default => '?',
        };
    }

    /** @param array<array-key, mixed> $value */
    private static function list(array $value, int $depth): string
    {
        $head = 'list[' . count($value) . ']';
        if ($value === [] || $depth >= self::MAX_DEPTH) {
            return $head;
        }

        return $head . '<' . self::describe(reset($value), $depth + 1) . '>';
    }

    private static function object(\stdClass $value, int $depth): string
    {
        $fields = get_object_vars($value);
        if ($depth >= self::MAX_DEPTH) {
            return '{...' . count($fields) . '}';
        }
        $parts = [];
        foreach (array_slice($fields, 0, self::MAX_FIELDS, true) as $name => $field) {
            $parts[] = self::name((string) $name) . ':' . self::describe($field, $depth + 1);
        }
        if (count($fields) > self::MAX_FIELDS) {
            $parts[] = '...+' . (count($fields) - self::MAX_FIELDS);
        }

        return '{' . implode(',', $parts) . '}';
    }

    private static function name(string $name): string
    {
        $clean = preg_replace('/[^A-Za-z0-9_.-]/', '?', substr($name, 0, self::MAX_NAME));

        return $clean === null || $clean === '' ? '?' : $clean;
    }
}
