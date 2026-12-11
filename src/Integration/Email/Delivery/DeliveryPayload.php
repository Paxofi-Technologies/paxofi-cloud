<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Email\Delivery;

use PaxofiCloud\Application\Email\Delivery\DeliveryEvent;
use PaxofiCloud\Application\Email\Delivery\DeliveryWebhookRejected;

/** Small, strict readers shared by the delivery-report adapters (E-15). */
final class DeliveryPayload
{
    /** @return array<mixed> */
    public static function decode(string $rawBody): array
    {
        try {
            $data = json_decode($rawBody, true, 16, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException) {
            throw new DeliveryWebhookRejected('malformed');
        }
        if (!is_array($data)) {
            throw new DeliveryWebhookRejected('malformed');
        }

        return $data;
    }

    /** @param array<mixed> $data */
    public static function string(array $data, string $key, int $max = 254): ?string
    {
        $value = $data[$key] ?? null;

        return is_string($value) && $value !== '' && strlen($value) <= $max ? $value : null;
    }

    public static function messageId(mixed $value): ?string
    {
        return is_string($value) && preg_match('/^[\x21-\x7e]{1,128}$/', $value) === 1 ? $value : null;
    }

    /** An address-shaped value as its hash; anything else is not a recipient. */
    public static function recipientHash(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value) > 254 || preg_match('/^[^@\s]+@[^@\s]+$/', trim($value)) !== 1) {
            return null;
        }

        return DeliveryEvent::hashRecipient($value);
    }

    public static function isoTime(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,9})?(Z|[+-]\d{2}:\d{2})$/', $value) !== 1) {
            return null;
        }
        // PHP keeps microseconds only; longer fractions (Postmark sends seven digits) are cut.
        $value = (string) preg_replace('/(\.\d{6})\d+/', '$1', $value);
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }

    public static function unixTime(mixed $value): ?\DateTimeImmutable
    {
        if (is_string($value) && preg_match('/^\d{1,12}$/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value <= 0) {
            return null;
        }

        return (new \DateTimeImmutable('@' . $value))->setTimezone(new \DateTimeZone('UTC'));
    }

    public static function dedupeKey(string ...$parts): string
    {
        return hash('sha256', implode("\x1f", $parts));
    }

    /** Constant-time comparison of a presented secret with the configured one. */
    public static function same(#[\SensitiveParameter] string $expected, #[\SensitiveParameter] string $presented): bool
    {
        return hash_equals(hash('sha256', $expected), hash('sha256', $presented));
    }
}
