<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http\Middleware;

use Paxofi\Core\Contracts\HttpRequest;
use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Request;
use Paxofi\Core\Http\Response;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Domain\Identity\CustomerRole;
use PaxofiCloud\Http\CustomerRoutes;
use PaxofiCloud\Http\Middleware\CustomerRoleMiddleware;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\CallableHandler;
use PaxofiCloud\Tests\Support\InMemoryAccountRoles;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-IDENTITY §6.33: the customer API's role gate (T-67 to T-69). */
final class CustomerRoleMiddlewareTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string IDENTITY = 'd1000000000000000000000000000001';

    private Sessions $sessions;
    private InMemoryAccountRoles $roles;
    private RecordingLogger $logger;
    private CustomerRoleMiddleware $gate;
    private int $handled = 0;

    protected function setUp(): void
    {
        $this->sessions = new Sessions(new InMemorySessionStore(), new MutableClock(new \DateTimeImmutable('2026-12-14T09:00:00Z')));
        $this->roles = new InMemoryAccountRoles();
        $this->logger = new RecordingLogger();
        $sessions = $this->sessions;
        $roles = $this->roles;
        $this->gate = new CustomerRoleMiddleware(static fn (): Sessions => $sessions, static fn (): InMemoryAccountRoles => $roles, $this->logger);
    }

    private function signIn(?CustomerRole $role): IssuedSession
    {
        $this->roles->set(self::ACCOUNT, self::IDENTITY, $role);

        return $this->sessions->issue(self::IDENTITY, self::ACCOUNT, AuditFixtures::client());
    }

    private function send(string $method, string $path, ?IssuedSession $session, ?string $csrf = null): HttpResponse
    {
        $headers = [];
        if ($session !== null) {
            $headers['cookie'] = SessionCookie::NAME . '=' . $session->sessionId;
            $headers['x-csrf-token'] = $csrf ?? $session->csrfToken;
        }
        $request = (new Request($method, $path . '?page=1', $headers))->withAttribute('_request_id', 'req-12345678');

        return $this->gate->process($request, new CallableHandler(function (HttpRequest $r): HttpResponse {
            $this->handled++;

            return new Response(200, [], 'ok');
        }));
    }

    /** @return iterable<string, array{string, string, list<string>}> */
    public static function routes(): iterable
    {
        $all = ['owner', 'admin', 'billing', 'technical', 'read_only'];
        yield 'domains list' => ['GET', '/api/v1/domains', $all];
        yield 'change privacy' => ['POST', '/api/v1/domains/privacy', ['owner', 'admin', 'technical']];
        yield 'read an owner contact (provisioning PV-389)' => ['GET', '/api/v1/domains/contact', ['owner', 'admin', 'technical']];
        yield 'place order' => ['POST', '/api/v1/checkout/orders', ['owner', 'admin']];
        yield 'cart' => ['GET', '/api/v1/cart', ['owner', 'admin']];
        yield 'pay' => ['POST', '/api/v1/payments', ['owner', 'admin', 'billing']];
        yield 'invoice pdf' => ['GET', '/api/v1/orders/invoice/pdf', ['owner', 'admin', 'billing', 'read_only']];
        yield 'cancel' => ['POST', '/api/v1/orders/cancel', ['owner', 'admin']];
        yield 'billing details' => ['POST', '/api/v1/account/billing', ['owner']];
    }

    /** @param list<string> $allowed */
    #[DataProvider('routes')]
    public function testEachRoleReachesOnlyWhatItsPermissionsAllow(string $method, string $path, array $allowed): void
    {
        foreach (CustomerRole::cases() as $role) {
            $this->handled = 0;
            $response = $this->send($method, $path, $this->signIn($role));
            if (in_array($role->value, $allowed, true)) {
                self::assertSame(200, $response->status(), $role->value);
                self::assertSame(1, $this->handled);
            } else {
                self::assertSame(403, $response->status(), $role->value);
                self::assertStringContainsString('account_role_forbidden', $response->body());
                self::assertStringNotContainsString($role->value, $response->body(), 'the refusal names neither role nor permission');
                self::assertSame(0, $this->handled, 'the controller never runs for a denied caller');
            }
        }
    }

    public function testAMemberRemovedFromTheAccountLosesAccessOnTheNextRequest(): void
    {
        $session = $this->signIn(CustomerRole::Owner);
        self::assertSame(200, $this->send('GET', '/api/v1/orders', $session)->status());
        $this->roles->set(self::ACCOUNT, self::IDENTITY, null);
        self::assertSame(403, $this->send('GET', '/api/v1/orders', $session)->status(), 'T-68: no membership, no access');
        $this->roles->set(self::ACCOUNT, self::IDENTITY, CustomerRole::ReadOnly);
        self::assertSame(403, $this->send('POST', '/api/v1/domains/privacy', $session)->status(), 'T-68: a lowered role applies at once');
    }

    public function testARouteMissingFromTheTableIsNotFoundBeforeAnyController(): void
    {
        $response = $this->send('GET', '/api/v1/not-in-the-table', $this->signIn(CustomerRole::Owner));
        self::assertSame(404, $response->status());
        self::assertStringContainsString('route_not_found', $response->body());
        self::assertSame(0, $this->handled);
        self::assertSame(404, $this->send('DELETE', '/api/v1/orders', $this->signIn(CustomerRole::Owner))->status(), 'a known path with a method not in the table');
    }

    public function testPublicAndPersonalRoutesNeedNoRole(): void
    {
        self::assertSame(200, $this->send('GET', '/api/v1/catalogue', null)->status());
        self::assertSame(200, $this->send('POST', '/api/v1/auth/sign-in', null)->status());
        $session = $this->signIn(null);
        self::assertSame(200, $this->send('GET', '/api/v1/account/sessions', $session)->status(), 'personal routes are the identity\'s own');
        self::assertSame(0, $this->roles->reads, 'no role lookup for public or personal routes');
    }

    public function testSessionAndCsrfAreCheckedBeforeTheRole(): void
    {
        self::assertSame(401, $this->send('GET', '/api/v1/orders', null)->status());
        $response = $this->send('POST', '/api/v1/domains/privacy', $this->signIn(CustomerRole::Owner), 'wrong-token');
        self::assertSame(403, $response->status());
        self::assertStringContainsString('csrf_token_invalid', $response->body());
        self::assertSame(0, $this->handled);
    }

    public function testADenialIsLoggedWithoutPersonalData(): void
    {
        $this->send('POST', '/api/v1/checkout/orders', $this->signIn(CustomerRole::Technical));
        $denials = array_values(array_filter($this->logger->records, static fn (array $r): bool => $r['message'] === 'account.permission_denied'));
        self::assertCount(1, $denials);
        self::assertSame(['route' => 'POST /api/v1/checkout/orders', 'permission' => 'orders.place', 'role' => 'technical', 'identity_id' => self::IDENTITY], $denials[0]['context']);
    }

    public function testOtherPathsAreNotTouched(): void
    {
        self::assertSame(200, $this->send('GET', '/health/live', null)->status());
        self::assertSame(200, $this->send('POST', '/admin-api/v1/anything', null)->status());
        self::assertNull(CustomerRoutes::rule('GET', '/admin-api/v1/anything'));
    }
}
