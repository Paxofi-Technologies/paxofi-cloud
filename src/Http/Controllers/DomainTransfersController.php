<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Domains\TransferIn\DomainTransferIn;
use PaxofiCloud\Application\Domains\TransferIn\DomainTransferInRefused;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Transfers in (THREAT-MODEL-PROVISIONING.md §4.32):
 *   GET  /api/v1/domains/transfer-in?domain=      the transfer quote (PV-258, PV-270)
 *   POST /api/v1/domains/transfer-in {domain, auth_code, privacy, public_consent, accept_terms, contact_consent} + Idempotency-Key   place a transfer order
 *   GET  /api/v1/domains/transfers                 the account's transfers of the last 90 days (PV-270)
 * The transfer code is read from the body only to be sealed; it is never
 * echoed, logged or put in a problem detail (PV-261).
 */
final readonly class DomainTransfersController
{
    private const array FIELDS = ['domain', 'auth_code', 'privacy', 'public_consent', 'accept_terms', 'contact_consent'];

    public function __construct(private DomainTransferIn $transfers, private Sessions $sessions)
    {
    }

    public function quote(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $domain = $request->query()['domain'] ?? null;
        if (!is_string($domain) || strlen($domain) > 260) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            return self::json(200, ['transfer' => $this->transfers->quote($session->accountId, $domain)]);
        } catch (DomainTransferInRefused $e) {
            return self::refused($request, $e);
        }
    }

    public function place(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: true);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        $data = JsonBody::object($request);
        // PV-258: the body names the domain, the code, the privacy choice and the terms, nothing else.
        if ($data === null || array_diff(array_keys($data), self::FIELDS) !== []
            || !is_string($data['domain'] ?? null) || !is_string($data['auth_code'] ?? null)
            || !is_string($data['privacy'] ?? 'private') || !is_bool($data['public_consent'] ?? false) || !is_bool($data['accept_terms'] ?? null)
            || !is_bool($data['contact_consent'] ?? false)) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        $privacy = WhoisPrivacy::tryFrom((string) ($data['privacy'] ?? 'private'));
        if ($privacy === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $placed = $this->transfers->place(
                $session->identityId,
                $session->accountId,
                $data['domain'],
                $data['auth_code'],
                $privacy,
                $data['public_consent'] ?? false,
                $data['accept_terms'],
                (string) $request->header('idempotency-key'),
                RequestClient::of($request),
                ($data['contact_consent'] ?? false) === true,
            );
        } catch (DomainTransferInRefused $e) {
            return self::refused($request, $e);
        }

        return self::json($placed['replayed'] ? 200 : 201, [
            'order_id' => $placed['order_id'],
            'order_number' => $placed['order_number'],
            'invoice_number' => $placed['invoice_number'],
            'status' => 'pending_payment',
        ]);
    }

    public function list(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }

        return self::json(200, ['transfers' => $this->transfers->list($session->accountId)]);
    }

    private static function refused(HttpRequest $request, DomainTransferInRefused $e): HttpResponse
    {
        $status = match ($e->reason) {
            DomainTransferInRefused::NOT_ALLOWED => 403,
            DomainTransferInRefused::KEY_INVALID => 400,
            DomainTransferInRefused::TOO_MANY, DomainTransferInRefused::BUSY => 429,
            DomainTransferInRefused::PENDING, DomainTransferInRefused::ALREADY_WITH_US, DomainTransferInRefused::KEY_REUSED => 409,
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
