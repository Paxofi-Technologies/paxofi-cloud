<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Domains\Abuse\DomainAbuseHoldRefused;
use PaxofiCloud\Application\Domains\Abuse\DomainAbuseHolds;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacyRefused;
use PaxofiCloud\Application\Domains\Privacy\StaffDomainPrivacy;
use PaxofiCloud\Application\Provisioning\FraudRelease;
use PaxofiCloud\Application\Provisioning\FraudReleaseRefused;
use PaxofiCloud\Application\Provisioning\StaffJobActionRefused;
use PaxofiCloud\Application\Provisioning\StaffJobActions;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * Staff act on a provisioning job that needs staff (THREAT-MODEL-PROVISIONING.md §4.2, PV-25 to PV-31), release an order
 * held for fraud review (§4.7, PV-60 to PV-64), ask for a registered domain to be made private (§4.15, PV-123), and
 * place, record and lift abuse holds (§4.39, PV-336 to PV-338).
 */
final readonly class AdminProvisioningJobsController
{
    public function __construct(private StaffJobActions $actions, private FraudRelease $release, private ?StaffDomainPrivacy $domainPrivacy = null, private ?DomainAbuseHolds $abuseHolds = null)
    {
    }

    /** POST /admin-api/v1/domains/make-private (PV-123): never public. */
    public function makeDomainPrivate(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null || $this->domainPrivacy === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $domain = $this->domainPrivacy->makePrivate($context->staffId(), RequestClient::of($request), $data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (DomainPrivacyRefused $e) {
            return match ($e->reason) {
                DomainPrivacyRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                DomainPrivacyRefused::STEP_UP => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                DomainPrivacyRefused::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
                DomainPrivacyRefused::PENDING, DomainPrivacyRefused::UNCHANGED, DomainPrivacyRefused::UNAVAILABLE, DomainPrivacyRefused::SUSPENDED => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(422, 'validation_failed', RequestId::of($request)),
            };
        }

        return AdminJson::ok(['domain' => $domain->toStaffArray()]);
    }

    /** POST /admin-api/v1/domains/abuse-hold (PV-336): domain_id, category, reason, code. */
    public function placeAbuseHold(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->abuseHold($request, $context, 'place');
    }

    /** POST /admin-api/v1/domains/abuse-hold/registrar (PV-337): domain_id, code. */
    public function recordRegistrarHold(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->abuseHold($request, $context, 'registrar');
    }

    /** POST /admin-api/v1/domains/abuse-hold/release (PV-338): domain_id, reason, code; a second person. */
    public function releaseAbuseHold(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->abuseHold($request, $context, 'release');
    }

    private function abuseHold(HttpRequest $request, AdminContext $context, string $action): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null || $this->abuseHolds === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $hold = null;
            if ($action === 'release') {
                $this->abuseHolds->release($context->staffId(), RequestClient::of($request), $data);
            } else {
                $hold = ($action === 'place'
                    ? $this->abuseHolds->place($context->staffId(), RequestClient::of($request), $data)
                    : $this->abuseHolds->recordRegistrarHold($context->staffId(), RequestClient::of($request), $data))->toStaffArray();
            }
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (DomainAbuseHoldRefused $e) {
            return match ($e->reason) {
                DomainAbuseHoldRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                DomainAbuseHoldRefused::STEP_UP => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                DomainAbuseHoldRefused::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
                DomainAbuseHoldRefused::ALREADY_HELD, DomainAbuseHoldRefused::NOT_HELD, DomainAbuseHoldRefused::SAME_STAFF,
                DomainAbuseHoldRefused::ALREADY_RECORDED => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(422, 'validation_failed', RequestId::of($request)),
            };
        }

        return AdminJson::ok(['abuse_hold' => $hold]);
    }

    /** POST /admin-api/v1/orders/jobs/action */
    public function action(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $action = $this->actions->act($context->staffId(), RequestClient::of($request), $data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (StaffJobActionRefused $e) {
            return match ($e->reason) {
                StaffJobActionRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                StaffJobActionRefused::STEP_UP => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                StaffJobActionRefused::JOB_NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
                StaffJobActionRefused::JOB_NOT_WAITING, StaffJobActionRefused::NOT_ALLOWED, StaffJobActionRefused::CONFIRM_REQUIRED => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(422, 'validation_failed', RequestId::of($request)),
            };
        }

        return AdminJson::ok(['action' => $action->value]);
    }

    /** POST /admin-api/v1/orders/jobs/make-private (PV-108 (2)) */
    public function makePrivate(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $this->actions->makePrivate($context->staffId(), RequestClient::of($request), $data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (StaffJobActionRefused $e) {
            return match ($e->reason) {
                StaffJobActionRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                StaffJobActionRefused::STEP_UP => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                StaffJobActionRefused::JOB_NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
                StaffJobActionRefused::JOB_NOT_WAITING, StaffJobActionRefused::NOT_ALLOWED, StaffJobActionRefused::ALREADY_PRIVATE,
                StaffJobActionRefused::PRIVACY_NOT_OFFERED => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(422, 'validation_failed', RequestId::of($request)),
            };
        }

        return AdminJson::ok(['privacy' => 'private']);
    }

    /** POST /admin-api/v1/orders/release */
    public function release(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(422, 'validation_failed', RequestId::of($request));
        }
        try {
            $jobs = $this->release->release($context->staffId(), RequestClient::of($request), $data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (FraudReleaseRefused $e) {
            return match ($e->reason) {
                FraudReleaseRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                FraudReleaseRefused::STEP_UP => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                FraudReleaseRefused::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
                FraudReleaseRefused::NOT_HELD, FraudReleaseRefused::NOT_PAID, FraudReleaseRefused::REFUND_OPEN => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(422, 'validation_failed', RequestId::of($request)),
            };
        }

        return AdminJson::ok(['status' => 'fulfilling', 'jobs' => $jobs]);
    }
}
