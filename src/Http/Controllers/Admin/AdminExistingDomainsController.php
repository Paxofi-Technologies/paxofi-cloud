<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Domains\Existing\DomainAssignments;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainRefused;
use PaxofiCloud\Application\Domains\Existing\ExistingDomainsAdmin;
use PaxofiCloud\Application\Domains\Existing\RenewalGuardAdmin;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** The Existing domains page (THREAT-MODEL-EXISTING-DOMAINS.md ED-17 to ED-19). */
final readonly class AdminExistingDomainsController
{
    public function __construct(private ExistingDomainsAdmin $domains, private DomainAssignments $assignments, private RenewalGuardAdmin $renewals)
    {
    }

    public function overview(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok($this->domains->overview($context->staffId(), RequestClient::of($request), $request->query()));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    public function sync(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->domains->sync(...));
    }

    public function hide(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->domains->hide(...));
    }

    /** The answer to a search is personal data, so it goes in the body, never the address. */
    public function customers(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok(['customers' => $this->assignments->customers($context->staffId(), RequestClient::of($request), JsonBody::object($request) ?? [])]);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (ExistingDomainRefused $e) {
            return self::refusal($request, $e);
        }
    }

    public function check(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->assignments->check(...));
    }

    public function assign(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->assignments->assign(...));
    }

    public function unassign(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->assignments->unassign(...));
    }

    public function decide(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->assignments->decide(...));
    }

    public function sharedEmail(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->assignments->sharedEmail(...));
    }

    public function renewalOff(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->renewals->turnOff(...));
    }

    public function renewalClosed(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->renewals->close(...));
    }

    public function renewalChecked(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->renewals->checked(...));
    }

    /** @param \Closure(string, ClientContext, array<array-key, mixed>): void $change */
    private static function change(HttpRequest $request, AdminContext $context, \Closure $change): HttpResponse
    {
        try {
            $change($context->staffId(), RequestClient::of($request), JsonBody::object($request) ?? []);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (ExistingDomainRefused $e) {
            return self::refusal($request, $e);
        }

        return AdminJson::ok(['status' => 'saved']);
    }

    private static function refusal(HttpRequest $request, ExistingDomainRefused $e): HttpResponse
    {
        return match ($e->reason) {
            ExistingDomainRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
            ExistingDomainRefused::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
            ExistingDomainRefused::INVALID => ProblemDetails::response(422, $e->reason, RequestId::of($request)),
            ExistingDomainRefused::STEP_UP, ExistingDomainRefused::SAME_STAFF => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
            default => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
        };
    }
}
