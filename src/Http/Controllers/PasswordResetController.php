<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Identity\Challenge\ChallengeRequired;
use PaxofiCloud\Application\Identity\Challenge\ChallengeUnavailable;
use PaxofiCloud\Application\Identity\PasswordReset\InvalidPasswordReset;
use PaxofiCloud\Application\Identity\PasswordReset\PasswordResetThrottled;
use PaxofiCloud\Application\Identity\PasswordReset\RequestPasswordReset;
use PaxofiCloud\Application\Identity\PasswordReset\ResetLinkInvalid;
use PaxofiCloud\Application\Identity\PasswordReset\ResetPassword;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Customer password reset (SRS IAM-012; threat model §6.5).
 *
 *  - POST /api/v1/auth/password-reset/request {"email"} always answers 202
 *    with the same body for a well-formed address (D-7).
 *  - POST /api/v1/auth/password-reset {"token", "password"} sets the new
 *    password. The reset page reads the token from the URL fragment and POSTs
 *    it, so link scanners that only GET never consume it (T-25). No session
 *    is issued: the customer signs in afresh (D-8).
 */
final readonly class PasswordResetController
{
    public function __construct(private RequestPasswordReset $requests, private ResetPassword $resets)
    {
    }

    public function request(HttpRequest $request): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_json', RequestId::of($request));
        }

        try {
            $this->requests->request($data, RequestClient::of($request));
        } catch (InvalidPasswordReset $e) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request), errors: $e->errors);
        } catch (ChallengeRequired) {
            return ProblemDetails::response(403, 'challenge_required', RequestId::of($request));
        } catch (ChallengeUnavailable) {
            return ProblemDetails::response(503, 'challenge_unavailable', RequestId::of($request), headers: ['retry-after' => '30']);
        } catch (PasswordResetThrottled $e) {
            return ProblemDetails::response(429, 'too_many_attempts', RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfterSeconds]);
        }

        return new Response(202, ['content-type' => 'application/json', 'cache-control' => 'no-store'], '{"status":"check_your_email"}');
    }

    public function reset(HttpRequest $request): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_json', RequestId::of($request));
        }

        try {
            $this->resets->reset($data, RequestClient::of($request));
        } catch (InvalidPasswordReset $e) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request), errors: $e->errors);
        } catch (ResetLinkInvalid) {
            return ProblemDetails::response(400, 'reset_link_invalid', RequestId::of($request), 'This link has already been used or has expired.');
        } catch (PasswordResetThrottled $e) {
            return ProblemDetails::response(429, 'too_many_attempts', RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfterSeconds]);
        }

        return new Response(200, ['content-type' => 'application/json', 'cache-control' => 'no-store'], '{"status":"password_reset"}');
    }
}
