<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Controllers\Admin;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Hosting\HostingChangeRefused;
use PaxofiCloud\Application\Hosting\HostingDeletionsAdmin;
use PaxofiCloud\Application\Hosting\HostingPlansAdmin;
use PaxofiCloud\Application\Hosting\HostingServersAdmin;
use PaxofiCloud\Application\Hosting\HostingServicesAdmin;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Http\Admin\AdminContext;
use PaxofiCloud\Http\JsonBody;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestClient;
use PaxofiCloud\Http\RequestId;

/** The Hosting plans, Hosting servers and Hosting accounts pages (THREAT-MODEL-HOSTING.md HO-1 to HO-4, HO-34). */
final readonly class AdminHostingController
{
    public function __construct(private HostingPlansAdmin $plans, private HostingServersAdmin $servers, private HostingServicesAdmin $services, private HostingDeletionsAdmin $deletions)
    {
    }

    public function plans(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::read($request, $context, $this->plans->overview(...));
    }

    public function savePlan(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->plans->save(...));
    }

    public function movePlan(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->plans->move(...));
    }

    public function orderPlans(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->plans->reorder(...));
    }

    public function servers(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::read($request, $context, $this->servers->overview(...));
    }

    public function services(HttpRequest $request, AdminContext $context): HttpResponse
    {
        $domain = $request->query()['domain'] ?? '';

        return self::read($request, $context, fn (string $staffId, ClientContext $client): array => $this->services->overview($staffId, $client, is_string($domain) ? $domain : ''));
    }

    public function releaseSuspensions(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->services->release(...));
    }

    public function stopService(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->services->stop(...));
    }

    public function liftStop(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->services->lift(...));
    }

    public function keep(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->services->keep(...));
    }

    public function stopKeeping(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->services->stopKeeping(...));
    }

    public function deletions(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::read($request, $context, $this->deletions->overview(...));
    }

    public function approveDeletions(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->deletions->approve(...));
    }

    public function giveDays(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->services->giveDays(...));
    }

    public function saveServer(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->servers->save(...));
    }

    public function moveServer(HttpRequest $request, AdminContext $context): HttpResponse
    {
        return self::change($request, $context, $this->servers->move(...));
    }

    /** @param \Closure(string, ClientContext): array<string, mixed> $view */
    private static function read(HttpRequest $request, AdminContext $context, \Closure $view): HttpResponse
    {
        try {
            return AdminJson::ok($view($context->staffId(), RequestClient::of($request)));
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        }
    }

    /** @param \Closure(string, ClientContext, array<array-key, mixed>): void $change */
    private static function change(HttpRequest $request, AdminContext $context, \Closure $change): HttpResponse
    {
        $data = JsonBody::object($request);
        if ($data === null) {
            return ProblemDetails::response(400, 'malformed_request', RequestId::of($request));
        }
        try {
            $change($context->staffId(), RequestClient::of($request), $data);
        } catch (StaffPermissionDenied) {
            return ProblemDetails::response(403, 'permission_denied', RequestId::of($request));
        } catch (HostingChangeRefused $e) {
            return match ($e->reason) {
                HostingChangeRefused::THROTTLED => ProblemDetails::response(429, $e->reason, RequestId::of($request), headers: ['retry-after' => (string) $e->retryAfter]),
                HostingChangeRefused::STEP_UP => ProblemDetails::response(403, $e->reason, RequestId::of($request)),
                HostingChangeRefused::NOT_FOUND => ProblemDetails::response(404, $e->reason, RequestId::of($request)),
                HostingChangeRefused::INVALID, HostingChangeRefused::HOST_NOT_ALLOWED => ProblemDetails::response(422, $e->reason, RequestId::of($request)),
                default => ProblemDetails::response(409, $e->reason, RequestId::of($request)),
            };
        }

        return AdminJson::ok(['status' => 'saved']);
    }
}
