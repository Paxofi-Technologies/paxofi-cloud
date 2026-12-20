<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Identity\EmailChange\ConfirmEmailChange;
use PaxofiCloud\Application\Identity\EmailChange\EmailChangeRefused;
use PaxofiCloud\Application\Identity\EmailChange\RequestEmailChange;
use PaxofiCloud\Application\Identity\EmailChange\RevertEmailChange;
use PaxofiCloud\Application\Identity\Mfa\InvalidMfaInput;
use PaxofiCloud\Application\Identity\Mfa\MfaThrottled;
use PaxofiCloud\Application\Identity\Mfa\MfaUnavailable;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Customer email change (SRS IAM-015; THREAT-MODEL-IDENTITY §6.34):
 *   POST /api/v1/account/email {email, password, code|recovery_code}  personal: a session, CSRF, step-up
 *   POST /api/v1/auth/email-change/confirm {token}                    public: the link from the new inbox
 *   POST /api/v1/auth/email-change/revert {token}                     public: the undo link from the old inbox
 * No response names an address or says whether one is taken (T-71).
 */
final readonly class EmailChangeController
{
    public function __construct(
        private RequestEmailChange $requests,
        private ConfirmEmailChange $confirmations,
        private RevertEmailChange $reverts,
        private Sessions $sessions,
    ) {
    }

    public function request(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $this->requests->request($session->identityId, $data, RequestClient::of($request));
        } catch (EmailChangeRefused $e) {
            return self::refused($request, $e);
        } catch (InvalidMfaInput $e) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request), errors: $e->errors);
        } catch (MfaThrottled $e) {
            return ProblemDetails::response(429, 'too_many_attempts', RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfterSeconds]);
        } catch (MfaUnavailable) {
            return ProblemDetails::response(503, 'mfa_unavailable', RequestId::of($request));
        }

        return self::json(202, '{"status":"check_new_email"}');
    }

    public function confirm(HttpRequest $request): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_json', RequestId::of($request));
        }
        try {
            $this->confirmations->confirm($data, RequestClient::of($request));
        } catch (EmailChangeRefused $e) {
            return self::refused($request, $e);
        }

        return self::json(200, '{"status":"email_changed"}');
    }

    public function revert(HttpRequest $request): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_json', RequestId::of($request));
        }
        try {
            $this->reverts->revert($data, RequestClient::of($request));
        } catch (EmailChangeRefused $e) {
            return self::refused($request, $e);
        }

        return self::json(200, '{"status":"email_change_reverted"}');
    }

    private static function refused(HttpRequest $request, EmailChangeRefused $e): HttpResponse
    {
        return match ($e->reason) {
            EmailChangeRefused::INVALID => ProblemDetails::response(422, 'validation_failed', RequestId::of($request), errors: $e->errors),
            EmailChangeRefused::THROTTLED => ProblemDetails::response(429, 'too_many_attempts', RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfterSeconds]),
            EmailChangeRefused::LINK_INVALID => ProblemDetails::response(400, EmailChangeRefused::LINK_INVALID, RequestId::of($request), 'This link has already been used or has expired.'),
            EmailChangeRefused::COOLDOWN, EmailChangeRefused::UNAVAILABLE, EmailChangeRefused::ACCOUNT_UNAVAILABLE => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
            default => ProblemDetails::response(400, 'malformed_request', RequestId::of($request)),
        };
    }

    private static function json(int $status, string $body): HttpResponse
    {
        return new Response($status, ['content-type' => 'application/json', 'cache-control' => 'no-store'], $body);
    }
}
