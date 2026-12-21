<?php

declare(strict_types=1);

namespace PaxofiCloud\Http;

use Paxofi\Core\Contracts\HttpRequest;

final class RequestId
{
    /** SRS API-008: client-supplied IDs are accepted only in this shape. */
    public const string PATTERN = '/^[A-Za-z0-9-]{8,64}$/';

    /**
     * A fresh server ID: 128 random bits as hex in four dash-separated groups
     * of eight. No run of digits is longer than eight, so an ID can never look
     * like a payment card number to a scanner or a log filter (13 to 19 digits).
     */
    public static function generate(): string
    {
        return implode('-', str_split(bin2hex(random_bytes(16)), 8));
    }

    public static function isValid(string $value): bool
    {
        return preg_match(self::PATTERN, $value) === 1;
    }

    public static function of(HttpRequest $request): ?string
    {
        $id = $request->attributes()['_request_id'] ?? null;

        return is_string($id) ? $id : null;
    }
}
