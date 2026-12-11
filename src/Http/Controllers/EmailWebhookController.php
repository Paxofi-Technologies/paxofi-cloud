<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Email\Delivery\DeliveryReports;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * POST /webhooks/email/{brevo,postmark,resend} on the web tier (email threat
 * model E-15). The raw body goes to the provider's check untouched. Answers
 * carry nothing a caller could probe with.
 */
final readonly class EmailWebhookController
{
    private const array CODES = [
        400 => 'webhook_malformed',
        401 => 'webhook_credentials_invalid',
        404 => 'not_found',
        429 => 'rate_limited',
    ];

    public function __construct(private DeliveryReports $reports)
    {
    }

    public function brevo(HttpRequest $request): HttpResponse
    {
        return $this->handle('brevo', $request);
    }

    public function postmark(HttpRequest $request): HttpResponse
    {
        return $this->handle('postmark', $request);
    }

    public function resend(HttpRequest $request): HttpResponse
    {
        return $this->handle('resend', $request);
    }

    private function handle(string $provider, HttpRequest $request): HttpResponse
    {
        $headers = [];
        foreach ($request->headers() as $name => $values) {
            // A repeated credential header is not trusted: only a single value counts.
            if (count($values) === 1) {
                $headers[strtolower((string) $name)] = $values[0];
            }
        }
        $status = $this->reports->receive($provider, $request->body(), $headers, RequestClient::of($request));
        if ($status === 200) {
            return new Response(200, ['content-type' => 'application/json', 'cache-control' => 'no-store'], '{"received":true}');
        }

        return ProblemDetails::response($status, self::CODES[$status] ?? 'webhook_malformed', RequestId::of($request));
    }
}
