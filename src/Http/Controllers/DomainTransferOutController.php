<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Domains\TransferOut\DomainTransferOut;
use PaxofiCloud\Application\Domains\TransferOut\DomainTransferOutRefused;
use PaxofiCloud\Application\Identity\Mfa\InvalidMfaInput;
use PaxofiCloud\Application\Identity\Mfa\MfaNotEnabled;
use PaxofiCloud\Application\Identity\Mfa\MfaSettings;
use PaxofiCloud\Application\Identity\Mfa\MfaThrottled;
use PaxofiCloud\Application\Identity\Mfa\MfaUnavailable;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Domain lock and transfer out (THREAT-MODEL-PROVISIONING.md §4.33):
 *   GET  /api/v1/domains/transfer-out?domain_id=      the lock and transfer-out view (PV-276, PV-285)
 *   POST /api/v1/domains/lock {domain_id, locked}      lock, or unlock after a step-up (PV-273)
 *   POST /api/v1/domains/transfer-code {domain_id}     email the code to the account owner, after a step-up (PV-273, PV-278)
 * No response ever carries a transfer code.
 */
final readonly class DomainTransferOutController
{
    private const array PROOF = ['password' => true, 'code' => true, 'recovery_code' => true];

    public function __construct(private DomainTransferOut $transferOut, private Sessions $sessions, private MfaSettings $stepUp)
    {
    }

    public function view(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $domainId = $request->query()['domain_id'] ?? null;
        if (!is_string($domainId)) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        $view = $this->transferOut->view($session->accountId, $domainId);

        return $view === null
            ? ProblemDetails::response(404, DomainTransferOutRefused::NOT_FOUND, RequestId::of($request))
            : self::json(200, ['transfer_out' => $view->toArray()]);
    }

    public function lock(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        $client = RequestClient::of($request);
        $proof = array_intersect_key($data, self::PROOF);
        $input = array_diff_key($data, $proof);
        // PV-273: unlocking needs a fresh step-up; locking only makes the domain safer.
        if (($input['locked'] ?? null) !== true) {
            $refused = $this->stepUp($request, $session->identityId, $proof, 'domain_unlock');
            if ($refused !== null) {
                return $refused;
            }
        } elseif ($proof !== []) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            return self::json(202, ['transfer_out' => $this->transferOut->setLock($session->identityId, $session->accountId, $client, $input)->toArray()]);
        } catch (DomainTransferOutRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function code(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        $proof = array_intersect_key($data, self::PROOF);
        $refused = $this->stepUp($request, $session->identityId, $proof, 'domain_transfer_code');
        if ($refused !== null) {
            return $refused;
        }
        try {
            return self::json(202, ['transfer_out' => $this->transferOut->requestCode($session->identityId, $session->accountId, RequestClient::of($request), array_diff_key($data, $proof))->toArray()]);
        } catch (DomainTransferOutRefused $e) {
            return self::refused($request, $e);
        }
    }

    /** @param array<array-key, mixed> $proof */
    private function stepUp(HttpRequest $request, string $identityId, #[\SensitiveParameter] array $proof, string $action): ?HttpResponse
    {
        try {
            $this->stepUp->domainStepUp($identityId, $proof, RequestClient::of($request), $action);
        } catch (InvalidMfaInput $e) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request), errors: $e->errors);
        } catch (MfaThrottled $e) {
            return ProblemDetails::response(429, 'too_many_attempts', RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfterSeconds]);
        } catch (MfaUnavailable) {
            return ProblemDetails::response(503, 'mfa_unavailable', RequestId::of($request));
        } catch (MfaNotEnabled) {
            // PV-393: unlocking and transfer codes need two-step verification on, unless staff allow password-only changes.
            return ProblemDetails::response(403, 'two_step_required', RequestId::of($request));
        }

        return null;
    }

    private static function refused(HttpRequest $request, DomainTransferOutRefused $e): HttpResponse
    {
        $status = match ($e->reason) {
            DomainTransferOutRefused::MALFORMED => 400,
            DomainTransferOutRefused::NOT_FOUND => 404,
            DomainTransferOutRefused::PENDING, DomainTransferOutRefused::UNCHANGED, DomainTransferOutRefused::UNAVAILABLE, DomainTransferOutRefused::RECENT_EMAIL_CHANGE, DomainTransferOutRefused::RECENT_RECOVERY, DomainTransferOutRefused::CONTACT_SUPPORT, DomainTransferOutRefused::RECENTLY_LINKED,
            DomainTransferOutRefused::SUSPENDED => 409,
            DomainTransferOutRefused::TOO_MANY => 429,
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
