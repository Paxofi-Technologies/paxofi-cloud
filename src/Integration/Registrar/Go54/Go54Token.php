<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Registrar\Go54;

/**
 * go54's hourly request token (THREAT-MODEL-DOMAIN-PRICING.md §9.1, GO-2),
 * as its PHP sample builds it: base64 of the lower-case hex HMAC-SHA256 of
 * the API key, keyed with "<email>:" and the UTC date and hour ("y-m-d H",
 * two-digit year). Only this digest is sent; the API key never is.
 * Native primitives only.
 */
final class Go54Token
{
    public static function compute(string $username, #[\SensitiveParameter] string $apiKey, \DateTimeImmutable $now): string
    {
        $hour = $now->setTimezone(new \DateTimeZone('UTC'))->format('y-m-d H');

        return base64_encode(hash_hmac('sha256', $apiKey, $username . ':' . $hour));
    }
}
