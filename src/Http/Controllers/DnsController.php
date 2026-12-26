<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Domains\Dns\DomainDns;
use PaxofiCloud\Application\Domains\Dns\DomainDnsRefused;
use PaxofiCloud\Application\Domains\Dns\DnsZoneView;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Authenticated;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * A customer domain's DNS records (domain management threat model DM-2,
 * DM-14, DM-15):
 *   GET  /api/v1/domains/dns?domain_id=                                   the records and where their changes stand
 *   POST /api/v1/domains/dns/records {domain_id, name, type, ttl, value, ...}           add a record
 *   POST /api/v1/domains/dns/records/update {domain_id, record_id, name, type, ...}     change a record
 *   POST /api/v1/domains/dns/records/delete {domain_id, record_id}                      remove a record
 *   POST /api/v1/domains/dns/email/preview {domain_id, provider, ...}                   what an email set-up would change
 *   POST /api/v1/domains/dns/email {domain_id, provider, ..., plan, replace}            apply it (PV-366 to PV-373)
 *   POST /api/v1/domains/dns/hosting/preview {domain_id, mail?}                         what sending the domain to its hosting would change
 *   POST /api/v1/domains/dns/hosting {domain_id, mail, plan, replace}                   apply it (THREAT-MODEL-HOSTING.md HO-38)
 * Reads need `domains.view`, changes `domains.manage` (CustomerRoutes).
 * Scoped by the session's account in SQL; another account's domain is 404,
 * the same as an unknown id. A POST needs the CSRF token; its answer is 202,
 * because the DNS servers are brought in line by the provider worker.
 */
final readonly class DnsController
{
    public function __construct(private DomainDns $dns, private Sessions $sessions)
    {
    }

    public function zone(HttpRequest $request): HttpResponse
    {
        $session = Authenticated::session($request, $this->sessions, write: false);
        if ($session instanceof HttpResponse) {
            return $session;
        }
        try {
            $zone = $this->dns->view($session->accountId, $request->query()['domain_id'] ?? null);
        } catch (DomainDnsRefused $e) {
            return self::refused($request, $e);
        }

        return self::json(200, $zone);
    }

    public function addRecord(HttpRequest $request): HttpResponse
    {
        return $this->change($request, 'add');
    }

    public function updateRecord(HttpRequest $request): HttpResponse
    {
        return $this->change($request, 'update');
    }

    public function deleteRecord(HttpRequest $request): HttpResponse
    {
        return $this->change($request, 'delete');
    }

    public function setUpEmail(HttpRequest $request): HttpResponse
    {
        return $this->change($request, 'email');
    }

    public function setUpHosting(HttpRequest $request): HttpResponse
    {
        return $this->change($request, 'hosting');
    }

    /** PV-368: a POST because it carries the set-up's fields; it writes nothing. */
    public function previewEmail(HttpRequest $request): HttpResponse
    {
        return $this->preview($request, 'email');
    }

    /** HO-38: like the email preview, it writes nothing. */
    public function previewHosting(HttpRequest $request): HttpResponse
    {
        return $this->preview($request, 'hosting');
    }

    /** @param 'email'|'hosting' $what */
    private function preview(HttpRequest $request, string $what): HttpResponse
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
            $plan = $what === 'email' ? $this->dns->previewEmail($session->accountId, $data) : $this->dns->previewHosting($session->accountId, $data);
        } catch (DomainDnsRefused $e) {
            return self::refused($request, $e);
        }

        return self::body(200, [$what => $plan]);
    }

    /** @param 'add'|'update'|'delete'|'email'|'hosting' $action */
    private function change(HttpRequest $request, string $action): HttpResponse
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
        try {
            $zone = match ($action) {
                'add' => $this->dns->add($session->identityId, $session->accountId, $client, $data),
                'update' => $this->dns->update($session->identityId, $session->accountId, $client, $data),
                'delete' => $this->dns->delete($session->identityId, $session->accountId, $client, $data),
                'email' => $this->dns->setUpEmail($session->identityId, $session->accountId, $client, $data),
                'hosting' => $this->dns->setUpHosting($session->identityId, $session->accountId, $client, $data),
            };
        } catch (DomainDnsRefused $e) {
            return self::refused($request, $e);
        }

        return self::json(202, $zone);
    }

    private static function refused(HttpRequest $request, DomainDnsRefused $e): HttpResponse
    {
        $status = match ($e->reason) {
            DomainDnsRefused::MALFORMED => 400,
            DomainDnsRefused::NOT_FOUND, DomainDnsRefused::RECORD_NOT_FOUND => 404,
            DomainDnsRefused::INVALID => 422,
            DomainDnsRefused::TOO_MANY => 429,
            default => 409,
        };
        $headers = $status === 429 ? ['retry-after' => (string) max(1, $e->retryAfter)] : [];
        if ($status === 422) {
            return ProblemDetails::response($status, $e->reason, RequestId::of($request), errors: $e->errors);
        }

        return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $headers);
    }

    private static function json(int $status, DnsZoneView $zone): HttpResponse
    {
        return self::body($status, ['zone' => $zone->toArray()]);
    }

    /** @param array<string, mixed> $body */
    private static function body(int $status, array $body): HttpResponse
    {
        return new Response(
            $status,
            ['content-type' => 'application/json', 'cache-control' => 'no-store'],
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        );
    }
}
