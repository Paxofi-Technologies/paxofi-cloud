<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Staff\Session\StaffSessions;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Http\CustomerRoutes;
use PaxofiCloud\Http\HttpRuntime;
use PaxofiCloud\Http\RequestFactory;
use PaxofiCloud\Http\StaffSessionCookie;
use PaxofiCloud\Infrastructure\Abuse\MysqlAbuseReportStore;
use PaxofiCloud\Infrastructure\Container\Resolve;

/** Abuse reports through the real web tier and MySQL (THREAT-MODEL-ABUSE-REPORTS.md AB-T3, AB-T7, AB-T11). */
final class AbuseReportsIntegrationTest extends SignedInRouteTestCase
{
    private const string REPORTS = '/admin-api/v1/abuse-reports';
    private const array REPORT = ['kind' => 'phishing', 'address' => 'https://login.simulate-verified-old.com/<b>bank</b>', 'details' => "It copies my bank. 😀\n<script>x</script>", 'name' => 'Ada Obi', 'email' => 'ada@example.test'];

    protected function setUp(): void
    {
        parent::setUp();
        putenv('ADMIN_URL=https://admin.example.test');
        self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, webauthn_user_handle, status, created_at) VALUES (?, 'staff@example.test', REPEAT('5', 64), 'Bola Staff', REPEAT('s', 32), 'active', NOW(6))")->execute([self::STAFF]);
        self::pdo()->prepare("INSERT INTO staff_role_assignments (id, staff_id, role, status, requested_at, activated_at) VALUES (REPEAT('6', 32), ?, 'abuse', 'active', NOW(6), NOW(6))")->execute([self::STAFF]);
    }

    protected function tearDown(): void
    {
        putenv('ADMIN_URL');
        parent::tearDown();
    }

    public function testAReportFromTheFormToDeletion(): void
    {
        self::pdo()->exec("DELETE FROM operating_switches WHERE switch_key = 'abuse_form'");
        self::assertSame(['open' => false], self::body(self::visitor('GET'), 200));
        self::assertSame('abuse_form_closed', self::body(self::visitor('POST', self::REPORT), 409)['code']);
        self::pdo()->exec("INSERT INTO operating_switches (switch_key, scope, is_on, changed_at, changed_by) VALUES ('abuse_form', '', 1, NOW(6), 'test')");
        self::assertSame(['open' => true], self::body(self::visitor('GET'), 200));

        // A new address each time, so the daily limit of receipts is never met.
        $mine = ['email' => bin2hex(random_bytes(6)) . '@example.test'] + self::REPORT;
        // Ours and somebody else's get the same kind of answer.
        $service = $this->hosted('simulate-verified-old.com');
        self::assertNotSame('', $service);
        $ours = self::body(self::visitor('POST', $mine), 201);
        $other = self::body(self::visitor('POST', ['address' => 'not-ours.example'] + $mine), 201);
        self::assertSame(['reference'], array_keys($ours));
        self::assertSame(array_keys($ours), array_keys($other));
        self::assertSame(['details' => 'required'], self::body(self::visitor('POST', ['details' => ''] + self::REPORT), 422)['errors']);
        self::assertSame(['_unknown' => 'unknown_field'], self::body(self::visitor('POST', ['state' => 'closed'] + self::REPORT), 422)['errors']);
        self::assertSame(['abuse-receipt', 'abuse-receipt', 'abuse-staff', 'abuse-staff'], array_column(self::rows("SELECT template AS v FROM email_outbox WHERE template LIKE 'abuse-%' ORDER BY template"), 'v'));

        $staff = Resolve::get(AppFactory::create(self::basePath())->container(), StaffSessions::class)->issue(self::STAFF, ClientContext::from('198.18.7.7', 'test', null, null, null, 'test'));
        $admin = static fn (string $method, string $path, array $data = [], int $status = 200): array => self::body(self::admin($method, $path, $data, $staff->sessionId, $staff->csrfToken), $status);
        $list = $admin('GET', self::REPORTS, ['search' => 'login.simulate-verified-old.com']);
        self::assertSame([$ours['reference']], array_column((array) $list['reports'], 'reference'));
        self::assertSame(['open' => 2, 'taken' => 0, 'overdue' => 0], $list['counts']);
        self::assertSame(2, ((array) $admin('GET', '/admin-api/v1/attention-counts')['counts'])['abuse-reports'] ?? null);
        $id = ((array) ((array) $list['reports'])[0])['id'];
        self::assertIsString($id);
        $detail = $admin('GET', self::REPORTS . '/detail', ['id' => $id]);
        self::assertSame(self::REPORT['details'], ((array) $detail['report'])['details']);
        self::assertContains('simulate-verified-old.com', array_column((array) $detail['ours'], 'name'));
        self::assertContains('hosting', array_column((array) $detail['ours'], 'type'));

        self::assertSame('taken', ((array) $admin('POST', self::REPORTS . '/take', ['id' => $id])['report'])['state']);
        $closed = (array) $admin('POST', self::REPORTS . '/close', ['id' => $id, 'result' => 'acted', 'note' => 'Hosting stopped.'])['report'];
        self::assertSame(['closed', 'Bola Staff', 'acted', 'Hosting stopped.'], [$closed['state'], $closed['closed_by'], $closed['result'], $closed['note']]);
        self::assertSame('report_closed', $admin('POST', self::REPORTS . '/take', ['id' => $id], 409)['code']);
        $entered = (array) $admin('POST', self::REPORTS, self::REPORT)['report'];
        self::assertSame(['Bola Staff', 'open'], [$entered['entered_by'], $entered['state']]);
        // The report stopped nothing.
        self::assertSame('active', self::rows("SELECT state AS v FROM hosting_services WHERE domain = 'simulate-verified-old.com'")[0]['v'] ?? null);

        // The mail worker: two open ones become late, once; three years later the closed one goes.
        $container = AppFactory::create(self::basePath())->container();
        $store = new MysqlAbuseReportStore(Resolve::get($container, \Paxofi\Core\Contracts\Connection::class), Resolve::get($container, \Paxofi\Core\Contracts\Repository::class));
        $later = new \DateTimeImmutable('+2 hours');
        self::assertSame(2, $store->markMissed($later));
        self::assertSame(0, $store->markMissed($later));
        self::assertSame(0, $store->deleteClosedBefore(new \DateTimeImmutable('-3 years'), 50));
        self::assertSame(1, $store->deleteClosedBefore(new \DateTimeImmutable('+1 day'), 50));
        self::assertCount(2, self::rows('SELECT id AS v FROM abuse_reports'));
    }

    /** AB-6: no customer route reads a report; the only two are the form's own. */
    public function testCustomersHaveOnlyTheForm(): void
    {
        self::assertSame(['GET /api/v1/abuse-reports', 'POST /api/v1/abuse-reports'], array_values(array_filter(array_keys(CustomerRoutes::RULES), static fn (string $route): bool => str_contains($route, 'abuse'))));
        self::assertSame(401, self::admin('GET', self::REPORTS, [], str_repeat('0', 64), 'x')->status());
    }

    /** @param array<string, mixed> $data */
    private static function visitor(string $method, array $data = []): HttpResponse
    {
        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        fwrite($stream, $method === 'GET' ? '' : json_encode($data, JSON_THROW_ON_ERROR));
        rewind($stream);
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => '/api/v1/abuse-reports', 'REMOTE_ADDR' => '198.18.' . random_int(0, 255) . '.' . random_int(1, 254), 'HTTP_ORIGIN' => self::ORIGIN, 'CONTENT_TYPE' => 'application/json'];

        return (new HttpRuntime(AppFactory::create(self::basePath())))->handle((new RequestFactory())->fromGlobals($server, [], $stream));
    }

    /** @param array<array-key, mixed> $data */
    private static function admin(string $method, string $path, array $data, string $sessionId, string $csrf): HttpResponse
    {
        $server = ['REQUEST_METHOD' => $method, 'REQUEST_URI' => $path . ($method === 'GET' && $data !== [] ? '?' . http_build_query($data) : ''), 'REMOTE_ADDR' => '198.18.8.8', 'HTTP_HOST' => 'admin.example.test',
            'HTTP_COOKIE' => StaffSessionCookie::NAME . '=' . $sessionId, 'HTTP_ORIGIN' => 'https://admin.example.test', 'HTTP_X_CSRF_TOKEN' => $csrf, 'CONTENT_TYPE' => 'application/json'];

        $stream = fopen('php://memory', 'w+b');
        self::assertNotFalse($stream);
        fwrite($stream, $method === 'GET' ? '' : json_encode($data, JSON_THROW_ON_ERROR));
        rewind($stream);

        return (new HttpRuntime(AppFactory::create(self::basePath())))->handle((new RequestFactory())->fromGlobals($server, $method === 'GET' ? $data : [], $stream));
    }

    /** @return array<array-key, mixed> */
    private static function body(HttpResponse $response, int $status): array
    {
        self::assertSame($status, $response->status(), $response->body());
        $body = json_decode($response->body(), true);
        self::assertIsArray($body);

        return $body;
    }
}
