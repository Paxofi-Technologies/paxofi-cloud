<?php

declare(strict_types=1);

namespace PaxofiCloud\Http\Middleware;

use Paxofi\Core\Contracts\HttpHandler;
use Paxofi\Core\Contracts\HttpMiddleware;
use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Contracts\Logger;
use PaxofiCloud\Application\Contracts\AccountRoles;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\CustomerRoutes;
use PaxofiCloud\Http\ProblemDetails;
use PaxofiCloud\Http\RequestId;
use PaxofiCloud\Http\SessionCookie;

/**
 * The customer API's role gate (THREAT-MODEL-IDENTITY §6.33, T-67 to T-69).
 * Before any controller runs: a route not in CustomerRoutes is 404; a route
 * that needs a permission needs a session, the CSRF token on writes, and a
 * role in the session's account, read now, that carries the permission.
 */
final readonly class CustomerRoleMiddleware implements HttpMiddleware
{
    private const string PREFIX = '/api/v1/';

    /**
     * @param \Closure(): Sessions $sessions
     * @param \Closure(): AccountRoles $roles
     */
    public function __construct(private \Closure $sessions, private \Closure $roles, private Logger $logger)
    {
    }

    public function process(HttpRequest $request, HttpHandler $handler): HttpResponse
    {
        $path = parse_url($request->uri(), PHP_URL_PATH);
        if (!is_string($path) || !str_starts_with($path, self::PREFIX)) {
            return $handler->handle($request);
        }
        $rule = CustomerRoutes::rule($request->method(), $path);
        if ($rule === null) {
            return ProblemDetails::response(404, 'route_not_found', RequestId::of($request));
        }
        $permission = CustomerRoutes::permission($rule);
        if ($permission === null) {
            return $handler->handle($request);
        }

        $sessions = ($this->sessions)();
        $session = $sessions->resume(SessionCookie::read($request));
        if ($session === null) {
            return ProblemDetails::response(401, 'not_signed_in', RequestId::of($request), headers: ['cache-control' => 'no-store']);
        }
        $write = $request->method() !== 'GET' && $request->method() !== 'HEAD';
        if ($write && !$sessions->csrfMatches($session, $request->header('x-csrf-token'))) {
            return ProblemDetails::response(403, 'csrf_token_invalid', RequestId::of($request));
        }
        $role = ($this->roles)()->roleOf($session->accountId, $session->identityId);
        if ($role === null || !$role->can($permission)) {
            // §6.33: logged, not audited, so denials cannot flood the audit log.
            $this->logger->warning('account.permission_denied', [
                'route' => $request->method() . ' ' . $path,
                'permission' => $permission->value,
                'role' => $role === null ? 'none' : $role->value,
                'identity_id' => $session->identityId,
            ]);

            return ProblemDetails::response(403, 'account_role_forbidden', RequestId::of($request));
        }

        return $handler->handle($request);
    }
}
