<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Staff\Session\StaffSessions;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Http\HttpRuntime;
use PaxofiCloud\Http\RequestFactory;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Http\StaffSessionCookie;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Tests\Support\ApiContract;
use PaxofiCloud\Tests\Support\TenantIsolationCases;

/**
 * THREAT-MODEL-IDENTITY §6.7 (ACC-002, T-35, T-37): Mallory, a signed-in
 * customer, sends every route that names an object with one of Alice's. Each
 * answer must be exactly the answer for an object that does not exist, and
 * nothing of Alice's may change. Then Alice sends the same request and must
 * get a different answer, which shows that the request reaches the object.
 */
final class TenantIsolationRouteTest extends SignedInRouteTestCase
{
    public function testNoRouteReachesAnotherAccountsObject(): void
    {
        $alice = $this->session(self::ALICE_ID, self::ALICE);
        $mallory = $this->session($this->malloryId, $this->mallory);
        $theirs = $this->objects($alice);
        $before = $this->everythingOfAlice($theirs);
        self::assertGreaterThan(12, count($before), 'the snapshot covers the tables that hold her data');

        $wrong = [];
        $refused = [];
        foreach (TenantIsolationCases::NAMES_AN_OBJECT as $route => $input) {
            $foreign = $this->answer($mallory, $route, $this->fill($input, $theirs));
            $missing = $this->answer($mallory, $route, $this->fill($input, array_map(static fn (string $id): string => substr(bin2hex(random_bytes(32)), 0, strlen($id)), $theirs)));
            $refused[$route] = $foreign;
            if ($foreign !== $missing) {
                $wrong[] = $route . ' tells another account\'s object from a missing one: ' . implode(' ', $foreign) . ' / ' . implode(' ', $missing);
            }
            if ($foreign[0] !== (TenantIsolationCases::NOT_404[$route] ?? 404)) {
                $wrong[] = $route . ' answers ' . implode(' ', $foreign);
            }
        }
        self::assertSame([], $wrong);
        self::assertSame($before, $this->everythingOfAlice($theirs), 'nothing of Alice\'s changed');

        // The control, last because it changes things: for Alice the same request finds the object.
        foreach (TenantIsolationCases::NAMES_AN_OBJECT as $route => $input) {
            $own = $this->answer($alice, $route, $this->fill($input, $theirs));
            if ($own === ($refused[$route] ?? null) || in_array($own[0], [400, 401, 429, 500, 503], true)) {
                $wrong[] = $route . ' does not reach the object for its owner: ' . implode(' ', $own);
            }
        }
        self::assertSame([], $wrong);
    }

    /**
     * docs/engineering/API-CONTRACT.md against real answers, one request per
     * customer route: a good answer has the listed status and fields, and a
     * refusal is a problem document with a listed code and status.
     */
    public function testEveryAnswerKeepsTheContract(): void
    {
        $alice = $this->session(self::ALICE_ID, self::ALICE);
        $theirs = $this->objects($alice);
        $routes = ApiContract::routes();
        $errors = ApiContract::errors();
        // Signing out ends the session, so it goes last.
        uksort($routes, static fn (string $a, string $b): int => str_ends_with($a, '/sign-out') <=> str_ends_with($b, '/sign-out'));
        $wrong = [];
        $good = 0;
        foreach ($routes as $route => $row) {
            $response = $this->send($alice, $route, $this->fill(TenantIsolationCases::NAMES_AN_OBJECT[$route] ?? self::REQUESTS[$route] ?? [], $theirs));
            $status = $response->status();
            $body = json_decode($response->body(), true);
            $seen = $route . ' answered ' . $status . ' ' . substr($response->body(), 0, 200);
            if ($status >= 400) {
                $code = is_array($body) && is_string($body['code'] ?? null) ? $body['code'] : '';
                if ($status >= 500 || !str_starts_with((string) $response->header('content-type'), 'application/problem+json') || !in_array($status, $errors[$code] ?? [], true)) {
                    $wrong[] = $seen;
                }
                continue;
            }
            ++$good;
            $fields = is_array($body) ? array_map(strval(...), array_keys($body)) : [];
            if (!in_array($status, $row['statuses'], true) || array_diff($fields, $row['returns']) !== [] || array_diff($row['returns'], $fields) !== []) {
                $wrong[] = $seen;
            }
        }
        self::assertSame([], $wrong);
        self::assertGreaterThan(55, $good, 'most requests must reach a good answer, or this test compares little');
    }

    /** THREAT-MODEL-HOSTING.md HO-93, HO-94, H-41: who can order in each setting. */
    public function testHostingSalesDecidesWhoCanOrder(): void
    {
        $alice = $this->session(self::ALICE_ID, self::ALICE);
        $mallory = $this->session($this->malloryId, $this->mallory);
        self::pdo()->prepare('INSERT INTO hosting_test_customers (account_id, added_by, added_at) VALUES (?, ?, NOW(6))')->execute([self::ALICE, self::STAFF]);

        $seen = [];
        foreach (['on', 'test', 'off'] as $level) {
            self::pdo()->prepare("UPDATE operating_switches SET order_level = ?, is_on = ? WHERE switch_key = 'hosting_sales'")->execute([$level, $level === 'on' ? 1 : 0]);
            foreach (['alice' => $alice, 'mallory' => $mallory] as $name => $session) {
                $body = json_decode($this->send($session, 'GET /api/v1/hosting/plans', [])->body(), true);
                self::assertIsArray($body);
                self::assertIsArray($body['plans']);
                self::assertSame($body['available'], $body['plans'] !== []);
                $proof = $this->send($session, 'POST /api/v1/hosting/domain-proof', ['domain' => 'simulate-verified-more.com', 'check' => false]);
                self::assertSame($body['available'] === true ? 200 : 422, $proof->status(), $proof->body());
                $seen[$level][$name] = $body['available'];
            }
        }
        self::assertSame(['on' => ['alice' => true, 'mallory' => true], 'test' => ['alice' => true, 'mallory' => false], 'off' => ['alice' => false, 'mallory' => false]], $seen);
    }

    /** T-31: a customer's session is nothing to the staff console, and a staff member's is nothing to the customer API. */
    public function testCustomerAndStaffSessionsAreNotInterchangeable(): void
    {
        putenv('ADMIN_URL=https://admin.example.test');
        try {
            self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, webauthn_user_handle, status, created_at) VALUES (?, 'staff@example.test', REPEAT('5', 64), 'Staff', REPEAT('s', 32), 'active', NOW(6))")->execute([self::STAFF]);
            $customer = $this->session(self::ALICE_ID, self::ALICE);
            $staff = Resolve::get(AppFactory::create(self::basePath())->container(), StaffSessions::class)->issue(self::STAFF, ClientContext::from('198.18.7.7', 'test', null, null, null, 'test'));
            self::assertSame(200, $this->read('cloud.example.test', '/api/v1/auth/session', SessionCookie::NAME, $customer->sessionId));
            self::assertSame(200, $this->read('admin.example.test', '/admin-api/v1/notifications', StaffSessionCookie::NAME, $staff->sessionId));
            foreach ([SessionCookie::NAME, StaffSessionCookie::NAME] as $cookie) {
                foreach (['/admin-api/v1/notifications', '/admin-api/v1/orders', '/admin-api/v1/refunds', '/admin-api/v1/staff'] as $path) {
                    self::assertSame(401, $this->read('admin.example.test', $path, $cookie, $customer->sessionId), $path);
                }
                foreach (['/api/v1/auth/session', '/api/v1/orders', '/api/v1/domains'] as $path) {
                    self::assertSame(401, $this->read('cloud.example.test', $path, $cookie, $staff->sessionId), $path);
                }
            }
        } finally {
            putenv('ADMIN_URL');
        }
    }

    private function read(string $host, string $path, string $cookie, string $sessionId): int
    {
        $server = ['REQUEST_METHOD' => 'GET', 'REQUEST_URI' => $path, 'REMOTE_ADDR' => '198.18.8.8', 'HTTP_HOST' => $host, 'HTTP_COOKIE' => $cookie . '=' . $sessionId];

        return (new HttpRuntime(AppFactory::create(self::basePath())))->handle((new RequestFactory())->fromGlobals($server, []))->status();
    }

    /**
     * @param array<string, mixed> $input
     * @return array{int, string} the status, and the body without the request's own ID
     */
    private function answer(IssuedSession $as, string $route, array $input): array
    {
        $response = $this->send($as, $route, $input);

        return [$response->status(), (string) preg_replace('/[a-f0-9]{8}(?:-[a-f0-9]{8}){3}/', 'request', $response->body())];
    }
}
