<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Payments\Paystack;

use PaxofiCloud\Application\Payments\WebhookRejected;

/**
 * Checks `Paystack-Signature: t=<unix seconds>,v1=<key id>:<signature>`
 * (THREAT-MODEL-PAYMENTS.md RK-5). Each signature is a lower-case hex
 * HMAC-SHA512 over the time, a full stop and the raw body, keyed with the
 * whole signing secret, `whsec_` included. While a secret is being replaced
 * there are two, and any match is enough. Unknown fields are ignored, as
 * Paystack asks. A retry is signed again with a new time.
 */
final class PaystackSignature
{
    public const int TOLERANCE_SECONDS = 300;
    private const int MAX_HEADER_BYTES = 2_048;
    private const int MAX_SIGNATURES = 5;

    /** @throws WebhookRejected signature_invalid, signature_expired */
    public static function check(string $rawBody, string $header, #[\SensitiveParameter] string $secret, int $now): void
    {
        if (strlen($header) > self::MAX_HEADER_BYTES) {
            throw new WebhookRejected('signature_invalid');
        }
        $time = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$name, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($name === 't') {
                if ($time !== null || preg_match('/^[1-9][0-9]{0,11}$/D', $value) !== 1) {
                    throw new WebhookRejected('signature_invalid');
                }
                $time = $value;
            } elseif ($name === 'v1') {
                $signatures[] = explode(':', $value, 2)[1] ?? '';
            }
        }
        if ($time === null || $signatures === [] || count($signatures) > self::MAX_SIGNATURES) {
            throw new WebhookRejected('signature_invalid');
        }
        $expected = hash_hmac('sha512', $time . '.' . $rawBody, $secret);
        $matches = false;
        foreach ($signatures as $signature) {
            $matches = hash_equals($expected, $signature) || $matches;
        }
        if (!$matches) {
            throw new WebhookRejected('signature_invalid');
        }
        // Only a genuine webhook can be told that it is late.
        if (abs($now - (int) $time) > self::TOLERANCE_SECONDS) {
            throw new WebhookRejected('signature_expired');
        }
    }
}
