<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Application\Payments\Transfers\BankTransferAccounts;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Paying into account credit by bank transfer (THREAT-MODEL-PAYMENTS.md §21):
 *   GET  /api/v1/credit/transfer-account   the account's transfer account, if any
 *   POST /api/v1/credit/transfer-account   {} asks Paystack for one (the payments worker does it)
 * The account and member come from the session; a body with any field is refused.
 */
final readonly class BankTransferController
{
    public function __construct(private BankTransferAccounts $transfers, private Sessions $sessions)
    {
    }

    public function show(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            return self::json(200, $this->transfers->show($session->identityId, $session->accountId));
        } catch (PaymentRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function request(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        // Nothing to choose: the only body taken is an empty JSON object.
        if (trim($request->body()) !== '{}') {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $this->transfers->request($session->identityId, $session->accountId, RequestClient::of($request));
        } catch (PaymentRefused $e) {
            return self::refused($request, $e);
        }

        return self::json(202, ['state' => 'requested']);
    }

    private static function refused(HttpRequest $request, PaymentRefused $e): HttpResponse
    {
        $status = match ($e->reason) {
            PaymentRefused::TOO_MANY => 429,
            PaymentRefused::NOT_OWNER => 403,
            PaymentRefused::TRANSFER_ACCOUNTS_OFF, PaymentRefused::TRANSFER_ACCOUNT_EXISTS, PaymentRefused::TRANSFER_CURRENCY,
            PaymentRefused::BILLING_DETAILS, PaymentRefused::EMAIL_UNCONFIRMED => 409,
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
