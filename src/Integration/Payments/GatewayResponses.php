<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Payments;

use PaxofiCloud\Application\Payments\GatewayRefundRefused;
use PaxofiCloud\Application\Payments\GatewayUnavailable;
use PaxofiCloud\Integration\Provider\Http\ExactJson;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;

/** Shared, fixed-reason reading of gateway HTTP answers (PY-19). Numbers stay exact text (ExactJson). */
final class GatewayResponses
{
    public const int MAX_BODY_BYTES = 262_144;

    /** Classifies statuses that are failures whatever the body says. */
    public static function failIfUnusable(int $status): void
    {
        if (in_array($status, [301, 302, 307, 308, 401, 403], true)) {
            throw new GatewayUnavailable('unauthorised');
        }
        if ($status === 429) {
            throw new GatewayUnavailable('rate_limited');
        }
        if ($status >= 500 || $status < 200) {
            throw new GatewayUnavailable('provider_error');
        }
    }

    /**
     * Known causes of a refused refund, checked in order against the
     * gateway's message, code and type (lower case). First match wins.
     */
    private const array REFUSALS = [
        'refused_already_refunded' => '/fully (reversed|refunded)|already (been )?(reversed|refunded)|has been (reversed|refunded)|nothing (left )?to refund/',
        'refused_low_balance' => '/insufficient|not enough (funds|balance)|balance/',
        'refused_not_settled' => '/not (yet )?settled|settlement|pending|still processing|(cannot|can\'t) be refunded (yet|at this time|now)|try again later/',
        'refused_currency' => '/currency/',
        'refused_amount' => '/amount|exceed/',
        'refused_unknown_payment' => '/transaction (was )?not found|transaction does not exist|(no|invalid|unknown) transaction|not found/',
        'refused_not_allowed' => '/not (allowed|permitted|enabled|supported)|permission|disabled|test mode|live mode|kyc|compliance/',
    ];

    /**
     * A refund the gateway refused (a 4xx not handled by failIfUnusable),
     * as one fixed reason code (PY-19, PT-54). The gateway's text is read
     * only here, to pick the code, and is never kept or logged.
     */
    public static function refundRefusal(int $status, string $body): GatewayRefundRefused
    {
        try {
            $document = self::document($body);
        } catch (GatewayUnavailable) {
            return new GatewayRefundRefused(GatewayRefundRefused::UNRECOGNISED, $status);
        }
        $text = '';
        foreach (['message', 'code', 'type'] as $key) {
            if (is_string($document[$key] ?? null)) {
                $text .= ' ' . substr($document[$key], 0, 500);
            }
        }
        // Codes such as `refunds_not_enabled` read like the message words.
        $text = strtr(strtolower($text), '_-', '  ');
        foreach (self::REFUSALS as $reason => $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return new GatewayRefundRefused($reason, $status);
            }
        }

        return new GatewayRefundRefused(GatewayRefundRefused::UNRECOGNISED, $status);
    }

    /** @return array<array-key, mixed> */
    public static function document(string $body): array
    {
        if (strlen($body) > self::MAX_BODY_BYTES) {
            throw new GatewayUnavailable('malformed');
        }
        try {
            return ExactJson::decode($body, 16);
        } catch (MalformedProviderResponse) {
            throw new GatewayUnavailable('malformed');
        }
    }

    /**
     * The URL is https on exactly one of the gateway's checkout hosts, with nothing that could smuggle another destination.
     *
     * @param list<string> $hosts
     */
    public static function checkoutUrl(mixed $url, array $hosts): string
    {
        if (!is_string($url) || strlen($url) > 512 || preg_match('/[\x00-\x20\x7F"<>\\\\]/', $url) === 1) {
            throw new GatewayUnavailable('unexpected_checkout_url');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || !in_array(strtolower($parts['host'] ?? ''), $hosts, true)
            || isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])) {
            // Only the host name of a plain https link is kept, for diagnosis; never the path or query (checkout token).
            $plain = is_array($parts) && ($parts['scheme'] ?? null) === 'https' && !isset($parts['port']) && !isset($parts['user']) && !isset($parts['pass']);
            throw new GatewayUnavailable('unexpected_checkout_url', $plain ? strtolower($parts['host'] ?? '') : null);
        }

        return $url;
    }

    /** Gateway transaction IDs are positive integers; kept as text (Paystack: unsigned 64-bit). */
    public static function transactionId(mixed $id): ?string
    {
        return is_string($id) && preg_match('/^[1-9][0-9]{0,19}$/D', $id) === 1 ? $id : null;
    }

    /** The reference of a listed payment: ours, or any other company's text cut to a harmless length. */
    public static function reference(mixed $value): string
    {
        return is_string($value) ? substr($value, 0, 100) : '';
    }

    /**
     * The rows of a list answer.
     *
     * @param array<array-key, mixed> $document
     * @return list<array<array-key, mixed>>
     */
    public static function list(array $document): array
    {
        $data = $document['data'] ?? null;
        if (!is_array($data) || !array_is_list($data)) {
            throw new GatewayUnavailable('malformed');
        }
        $rows = [];
        foreach ($data as $item) {
            $rows[] = is_array($item) ? $item : throw new GatewayUnavailable('malformed');
        }

        return $rows;
    }

    public static function timestamp(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || strlen($value) > 40 || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            return null;
        }
        try {
            return (new \DateTimeImmutable($value))->setTimezone(new \DateTimeZone('UTC'));
        } catch (\Exception) {
            return null;
        }
    }
}
