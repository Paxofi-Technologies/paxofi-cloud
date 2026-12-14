<?php

declare(strict_types=1);

namespace PaxofiCloud\Integration\Email;

use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\EmailQuota;
use PaxofiCloud\Application\Email\QuotaReading;
use PaxofiCloud\Integration\Provider\Http\MalformedProviderResponse;
use PaxofiCloud\Integration\Provider\Http\ProviderRequest;
use PaxofiCloud\Integration\Provider\Http\ProviderTransport;
use PaxofiCloud\Integration\Provider\Http\TransportFailure;
use PaxofiCloud\Integration\Provider\ProviderCredential;

/**
 * Reads Brevo's remaining email credits from GET /v3/account (email threat
 * model E-18, M-35 to M-38). Shape taken from Brevo's official PHP SDK: a
 * `plan` list of items with `type`, `creditsType` and `credits`. Only the
 * `sendLimit` items that are not `sms` are read; the account's email, names,
 * company and address are never looked at, logged or returned. Anything
 * unexpected is "unknown": null, with one log line and a fixed reason code.
 */
final readonly class BrevoAccountQuota implements EmailQuota
{
    private const int MAX_PLAN_ITEMS = 20;

    public function __construct(
        private ProviderTransport $transport,
        private ProviderCredential $apiKey,
        private Logger $logger,
    ) {
    }

    public function remaining(): ?QuotaReading
    {
        try {
            $response = $this->transport->send(BrevoEmailSender::BASE_URL, ProviderRequest::get('/account'), $this->apiKey);
        } catch (TransportFailure) {
            return $this->unknown('unreachable');
        }
        if (!$response->isSuccess()) {
            return $this->unknown(match (true) {
                $response->status === 401, $response->status === 403 => 'unauthorised',
                $response->status === 429 => 'rate_limited',
                default => 'http_error',
            }, $response->status);
        }
        try {
            $plans = $response->json()['plan'] ?? null;
        } catch (MalformedProviderResponse) {
            return $this->unknown('malformed');
        }

        return self::read($plans) ?? $this->unknown('no_send_credits');
    }

    /** The reading from the `plan` value, or null when it is not usable. */
    public static function read(mixed $plans): ?QuotaReading
    {
        if (!is_array($plans) || !array_is_list($plans) || count($plans) > self::MAX_PLAN_ITEMS) {
            return null;
        }
        $total = 0;
        $found = false;
        $allFree = true;
        foreach ($plans as $plan) {
            if (!is_array($plan) || ($plan['creditsType'] ?? null) !== 'sendLimit') {
                continue;
            }
            $type = $plan['type'] ?? null;
            if (!is_string($type) || $type === 'sms') {
                continue;
            }
            $credits = $plan['credits'] ?? null;
            if (!is_int($credits) && !is_float($credits)) {
                return null;
            }
            if (!is_finite((float) $credits) || $credits < 0) {
                return null;
            }
            $found = true;
            $allFree = $allFree && $type === 'free';
            $total = min(QuotaReading::MAX_CREDITS, $total + (int) min(QuotaReading::MAX_CREDITS, floor((float) $credits)));
        }

        return $found ? new QuotaReading($total, $allFree) : null;
    }

    private function unknown(string $reason, ?int $status = null): null
    {
        $this->logger->warning('email.quota_check_failed', array_filter(['source' => 'brevo', 'reason' => $reason, 'status' => $status], static fn (mixed $v): bool => $v !== null));

        return null;
    }
}
