<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Payments\CreditTopUps;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Topping up account credit (THREAT-MODEL-PAYMENTS.md §18):
 *   GET  /api/v1/credit/top-ups/options[?amount=]   limits, gateways and, for an amount, each gateway's fee
 *   GET  /api/v1/credit/top-ups                    what the account added
 *   POST /api/v1/credit/top-ups {amount, gateway}   with an Idempotency-Key header
 * The payment is then polled at /api/v1/payments/detail like any other.
 * Amounts are minor units. The account, person and currency come from the
 * session (TF-2); any other field is refused.
 */
final readonly class CreditTopUpController
{
    private const string AMOUNT = '/^[1-9][0-9]{0,12}$/D';

    public function __construct(private CreditTopUps $topUps, private Sessions $sessions)
    {
    }

    public function options(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $amount = $request->query()['amount'] ?? null;
        if ($amount !== null && (!is_string($amount) || preg_match(self::AMOUNT, $amount) !== 1)) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            return self::json(200, $this->topUps->options($session->identityId, $session->accountId, $amount === null ? null : (int) $amount));
        } catch (PaymentRefused $e) {
            return self::refused($request, $e);
        }
    }

    /** GET /api/v1/credit/top-ups: the account's top-ups for Billing (TF-8). */
    public function history(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }

        return self::json(200, ['top_ups' => $this->topUps->history($session->accountId)]);
    }

    public function start(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        $keys = $data === null ? [] : array_keys($data);
        sort($keys);
        if ($data === null || $keys !== ['amount', 'gateway'] || !is_int($data['amount']) || !is_string($data['gateway'])
            || preg_match('/^[a-z]{1,16}$/D', $data['gateway']) !== 1) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $started = $this->topUps->start(
                $session->identityId,
                $session->accountId,
                $data['amount'],
                $data['gateway'],
                (string) $request->header('idempotency-key'),
                RequestClient::of($request),
            );
        } catch (PaymentRefused $e) {
            return self::refused($request, $e);
        }

        return self::json($started['replayed'] ? 200 : 201, ['payment_id' => $started['payment_id']]);
    }

    private static function refused(HttpRequest $request, PaymentRefused $e): HttpResponse
    {
        $status = match ($e->reason) {
            PaymentRefused::TOO_MANY => 429,
            PaymentRefused::KEY_INVALID => 400,
            PaymentRefused::NOT_OWNER => 403,
            PaymentRefused::KEY_REUSED, PaymentRefused::TOP_UP_OFF, PaymentRefused::CREDIT_LIMIT, PaymentRefused::CREDIT_ON_HOLD, PaymentRefused::BILLING_DETAILS, PaymentRefused::EMAIL_UNCONFIRMED => 409,
            default => 422,
        };
        $headers = $status === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [];

        return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $headers);
    }

    /** @param array<string, mixed> $body */
    private static function json(int $status, array $body): HttpResponse
    {
        return new Response(
            $status,
            ['content-type' => 'application/json', 'cache-control' => 'no-store'],
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
