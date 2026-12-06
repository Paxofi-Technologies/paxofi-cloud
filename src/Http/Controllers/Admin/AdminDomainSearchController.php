<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Domains\DomainLookupTest;
use PaxofiCloud\Application\Domains\DomainSearchAdmin;
use PaxofiCloud\Application\Domains\DomainSearchChangeRefused;
use PaxofiCloud\Application\Domains\LookupCoverage;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/**
 * The Domain search page (THREAT-MODEL-DOMAIN-SEARCH.md DS-21 to DS-23), its
 * "Test a lookup" tool (DS-28) and the lookup coverage and health report
 * (DS-29 to DS-31).
 */
final readonly class AdminDomainSearchController
{
    public function __construct(
        private DomainSearchAdmin $admin,
        private ?DomainLookupTest $test = null,
        private ?LookupCoverage $coverage = null,
    ) {
    }

    public function coverage(HttpRequest $request, AdminContext $context): HttpResponse
    {
        if ($this->coverage === null) {
            return ProblemDetails::response(404, 'not_found', RequestId::of($request));
        }
        try {
            return AdminJson::ok($this->coverage->report($context->staffId(), RequestClient::of($request)));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    /** Queues a test; answers {id} to poll with testResult. */
    public function startTest(HttpRequest $request, AdminContext $context): HttpResponse
    {
        if ($this->test === null) {
            return ProblemDetails::response(404, 'not_found', RequestId::of($request));
        }
        $data = JsonBody::object($request);
        if ($data === null || array_keys($data) !== ['domain']) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        $id = null;
        $refused = $this->guard($request, function () use ($context, $request, $data, &$id): void {
            $id = $this->test->request($context->staffId(), RequestClient::of($request), $data['domain']);
        });

        return $refused ?? AdminJson::ok(['id' => $id]);
    }

    public function testResult(HttpRequest $request, AdminContext $context): HttpResponse
    {
        if ($this->test === null) {
            return ProblemDetails::response(404, 'not_found', RequestId::of($request));
        }
        try {
            return AdminJson::ok($this->test->result($context->staffId(), RequestClient::of($request), $request->query()['id'] ?? null));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    public function overview(HttpRequest $request, AdminContext $context): HttpResponse
    {
        try {
            return AdminJson::ok($this->admin->overview($context->staffId(), RequestClient::of($request)));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    public function saveSettings(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->change($request, fn (array $data) => $this->admin->saveSettings($context->staffId(), RequestClient::of($request), $data));
    }

    public function saveLookup(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return $this->change($request, fn (array $data) => $this->admin->saveLookup($context->staffId(), RequestClient::of($request), $data));
    }

    /** @param \Closure(array<array-key, mixed>): void $change */
    private function change(HttpRequest $request, \Closure $change): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }

        return $this->guard($request, static fn () => $change($data)) ?? AdminJson::ok(['status' => 'saved']);
    }

    /**
     * Runs an action and maps a refusal to its response; null when it went through.
     *
     * @param \Closure(): void $action
     */
    private function guard(HttpRequest $request, \Closure $action): ?HttpResponse
    {
        try {
            $action();
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (DomainSearchChangeRefused $e) {
            return match ($e->reason) {
                DomainSearchChangeRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                DomainSearchChangeRefused::STEP_UP => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(422, $e->reason, RequestId::of($request)),
            };
        }

        return null;
    }
}
