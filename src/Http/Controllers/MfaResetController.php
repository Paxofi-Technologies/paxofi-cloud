<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Identity\MfaReset\MfaResetRefused;
use PaxofiCloud\Application\Identity\MfaReset\MfaResets;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * The customer's side of a support-led two-step reset (SRS IAM-013; THREAT-MODEL-IDENTITY §6.35):
 *   GET  /api/v1/account/mfa/reset         personal: when an open reset takes effect, or null
 *   POST /api/v1/account/mfa/reset/cancel  personal: cancel it from the Security page
 *   POST /api/v1/auth/mfa-reset/cancel     public: the cancel link from the email (T-79)
 */
final readonly class MfaResetController
{
    public function __construct(private MfaResets $resets, private Sessions $sessions)
    {
    }

    public function status(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $until = $this->resets->pendingUntil($session->identityId);

        return self::json(200, ['reset_scheduled_for' => $until?->setTimezone(new \DateTimeZone('UTC'))->format(\DateTimeInterface::ATOM)]);
    }

    public function cancel(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            $this->resets->cancelByCustomer($session->identityId, RequestClient::of($request));
        } catch (MfaResetRefused $e) {
            return self::refused($request, $e);
        }

        return self::json(200, ['status' => 'mfa_reset_cancelled']);
    }

    public function cancelByLink(HttpRequest $request): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_json', RequestId::of($request));
        }
        try {
            $this->resets->cancelByLink($data, RequestClient::of($request));
        } catch (MfaResetRefused $e) {
            return self::refused($request, $e);
        }

        return self::json(200, ['status' => 'mfa_reset_cancelled']);
    }

    private static function refused(HttpRequest $request, MfaResetRefused $e): HttpResponse
    {
        return match ($e->reason) {
            MfaResetRefused::THROTTLED => ProblemDetails::response(429, 'too_many_attempts', RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfterSeconds]),
            MfaResetRefused::LINK_INVALID => ProblemDetails::response(400, MfaResetRefused::LINK_INVALID, RequestId::of($request), 'This link has already been used or has expired.'),
            MfaResetRefused::NO_OPEN_RESET => ProblemDetails::response(404, MfaResetRefused::NO_OPEN_RESET, RequestId::of($request)),
            default => ProblemDetails::response(400, 'malformed_request', RequestId::of($request)),
        };
    }

    /** @param array<string, string|null> $body */
    private static function json(int $status, array $body): HttpResponse
    {
        return new Response($status, ['content-type' => 'application/json', 'cache-control' => 'no-store'], json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
