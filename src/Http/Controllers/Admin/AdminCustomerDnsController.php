<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Domains\Dns\DnsResendResult;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainRefused;
use PaxofiCloud\Application\Domains\Dns\Outside\StaffOutsideDomains;
use PaxofiCloud\Application\Domains\Dns\StaffDnsRefused;
use PaxofiCloud\Application\Domains\Dns\StaffDomainDns;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** The admin Customer DNS page (THREAT-MODEL-PROVISIONING.md §4.43): read one domain, and send a stuck change again. */
final readonly class AdminCustomerDnsController
{
    public function __construct(private StaffDomainDns $dns, private StaffOutsideDomains $outside)
    {
    }

    /** GET /admin-api/v1/customer-dns?name=<domain name> (PV-359 to PV-361) */
    public function view(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok($this->dns->view($context->staffId(), $request->query()['name'] ?? null, RequestClient::of($request)));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (StaffDnsRefused $e) {
            return self::refused($e, $request);
        }
    }

    /** POST /admin-api/v1/customer-dns/resend (PV-363): change_id, code. */
    public function resend(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $this->dns->resend($context->staffId(), RequestClient::of($request), $data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (StaffDnsRefused $e) {
            return self::refused($e, $request);
        }

        return AdminJson::ok(['status' => 'queued']);
    }

    /** POST /admin-api/v1/customer-dns/outside (PV-411): domain_id, suspend, reason, code. */
    public function changeOutside(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            $this->outside->change($context->staffId(), RequestClient::of($request), JsonBody::object($request) ?? []);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (OutsideDomainRefused $e) {
            $status = match ($e->reason) {
                OutsideDomainRefused::TOO_MANY => 429,
                OutsideDomainRefused::STEP_UP => 403,
                OutsideDomainRefused::NOT_FOUND => 404,
                OutsideDomainRefused::NOT_CHANGED => 409,
                default => 422,
            };

            return ProblemDetails::response($status, $e->reason, RequestId::of($request), headers: $status === 429 ? ['retry-after' => (string) $e->retryAfter] : []);
        }

        return AdminJson::ok(['status' => 'done']);
    }

    private static function refused(StaffDnsRefused $e, HttpRequest $request): HttpResponse
    {
        return match ($e->reason) {
            StaffDnsRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
            StaffDnsRefused::STEP_UP => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
            StaffDnsRefused::NOT_HELD, DnsResendResult::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
            DnsResendResult::NOT_WAITING, DnsResendResult::SUPERSEDED, DnsResendResult::UNAVAILABLE,
            DnsResendResult::SUSPENDED => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
            default => ProblemDetails::response(422, 'validation_failed', RequestId::of($request)),
        };
    }
}
