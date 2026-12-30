<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\HttpResponse;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Staff\Session\StaffSessions;
use PaxofiCloud\Application\Support\SupportEmails;
use PaxofiCloud\Application\Support\SupportWatch;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Http\HttpRuntime;
use PaxofiCloud\Http\RequestFactory;
use PaxofiCloud\Http\StaffSessionCookie;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Support\MysqlStaffSupportStore;
use PaxofiCloud\Infrastructure\Support\MysqlSupportTicketStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;

/** Support tickets through the real web tier and MySQL (THREAT-MODEL-SUPPORT.md SU-T1, SU-T2, SU-T7, SU-T12). */
final class SupportIntegrationTest extends SignedInRouteTestCase
{
    private const string TICKETS = '/admin-api/v1/support-tickets';

    protected function setUp(): void
    {
        parent::setUp();
        putenv('ADMIN_URL=https://admin.example.test');
        self::pdo()->prepare("INSERT INTO staff_members (id, email, email_lookup, full_name, webauthn_user_handle, status, created_at) VALUES (?, 'staff@example.test', REPEAT('5', 64), 'Bola Staff', REPEAT('s', 32), 'active', NOW(6))")->execute([self::STAFF]);
        self::pdo()->prepare("INSERT INTO staff_role_assignments (id, staff_id, role, status, requested_at, activated_at) VALUES (REPEAT('6', 32), ?, 'support', 'active', NOW(6), NOW(6))")->execute([self::STAFF]);
    }

    protected function tearDown(): void
    {
        putenv('ADMIN_URL');
        parent::tearDown();
    }

    public function testATicketFromOpeningToDeletion(): void
    {
        $alice = $this->session(self::ALICE_ID, self::ALICE);
        $mallory = $this->session($this->malloryId, $this->mallory);
        $staff = Resolve::get(AppFactory::create(self::basePath())->container(), StaffSessions::class)->issue(self::STAFF, ClientContext::from('198.18.7.7', 'test', null, null, null, 'test'));
        $admin = static fn (string $method, string $path, array $data = []): array => self::body(self::admin($method, $path, $data, $staff->sessionId, $staff->csrfToken), 200);

        // A domain of Alice's: she can write about it; for Mallory it is like one that does not exist.
        $service = $this->hosted('simulate-verified-old.com');
        $ticket = ['department' => 'technical', 'priority' => 'urgent', 'subject' => 'My site is <b>down</b>', 'message' => "Hello,\nplease help. 😀", 'service_type' => 'hosting', 'service_id' => $service];
        $foreign = $this->send($mallory, 'POST /api/v1/support/tickets', $ticket);
        $unknown = $this->send($mallory, 'POST /api/v1/support/tickets', ['service_id' => str_repeat('0', 32)] + $ticket);
        self::assertSame(['service' => 'invalid'], self::body($foreign, 422)['errors']);
        self::assertSame(['service' => 'invalid'], self::body($unknown, 422)['errors']);

        $opened = self::body($this->send($alice, 'POST /api/v1/support/tickets', $ticket), 201);
        self::assertIsArray($opened['ticket']);
        $id = $opened['ticket']['id'];
        self::assertIsString($id);
        self::assertSame(['type' => 'hosting', 'name' => 'simulate-verified-old.com'], $opened['ticket']['service']);
        self::assertSame(["Hello,\nplease help. 😀"], array_column((array) $opened['messages'], 'body'));
        self::assertSame(['support-staff', 'support-ticket'], array_column(self::rows("SELECT template AS v FROM email_outbox WHERE template LIKE 'support-%' ORDER BY template"), 'v'));
        self::assertSame('support', self::rows("SELECT area AS v FROM customer_notices WHERE title LIKE 'We received your support ticket%'")[0]['v'] ?? null);

        // Staff: the queue, a note, and an answer.
        $list = $admin('GET', self::TICKETS, ['search' => 'nobody@example.test']);
        self::assertSame([], $list['tickets']);
        $list = $admin('GET', self::TICKETS, ['assigned' => 'nobody', 'department' => 'technical', 'search' => $opened['ticket']['reference']]);
        self::assertSame([$id], array_column((array) $list['tickets'], 'id'));
        self::assertSame(['open' => 1, 'unassigned' => 1, 'overdue' => 0], $list['counts']);
        $admin('POST', self::TICKETS . '/note', ['id' => $id, 'message' => 'INTERNAL WORDS']);
        $seen = $admin('POST', self::TICKETS . '/reply', ['id' => $id, 'message' => 'It is back now.', 'close' => false]);
        self::assertSame(['INTERNAL WORDS'], array_column((array) $seen['notes'], 'body'));
        self::assertSame(['Alice', 'Bola Staff'], array_column((array) $seen['messages'], 'name'));

        // SU-T2: the note is in no answer to the customer, and neither is the member's name.
        $answers = '';
        foreach ([['GET /api/v1/support/tickets', []], ['GET /api/v1/support/tickets/detail', ['id' => $id]], ['POST /api/v1/support/tickets/reply', ['id' => $id, 'message' => 'Thank you']], ['GET /api/v1/notifications', []]] as [$route, $input]) {
            $answers .= $this->send($alice, $route, $input)->body();
        }
        self::assertStringContainsString('It is back now.', $answers);
        self::assertStringContainsString('PaxofiCloud support', $answers);
        self::assertStringNotContainsString('INTERNAL', $answers);
        self::assertStringNotContainsString('Bola', $answers);
        self::assertSame([], self::body($this->send($mallory, 'GET /api/v1/support/tickets', []), 200)['tickets']);

        // Sorting, closing, and opening again by writing.
        $sorted = $admin('POST', self::TICKETS . '/sort', ['id' => $id, 'department' => 'billing', 'priority' => 'low', 'assigned_to' => self::STAFF]);
        self::assertSame(self::STAFF, ((array) $sorted['ticket'])['assigned_to'] ?? null);
        self::assertSame('closed', ((array) $admin('POST', self::TICKETS . '/close', ['id' => $id])['ticket'])['status'] ?? null);
        self::assertSame('open', ((array) self::body($this->send($alice, 'POST /api/v1/support/tickets/reply', ['id' => $id, 'message' => 'Again']), 200)['ticket'])['status'] ?? null);
        self::body($this->send($alice, 'POST /api/v1/support/tickets/close', ['id' => $id]), 200);

        $admin('POST', '/admin-api/v1/support-replies', ['id' => null, 'title' => 'Hello', 'body' => 'We are on it.']);
        $saved = (array) $admin('GET', self::TICKETS, ['status' => 'closed'])['saved_replies'];
        self::assertSame(['Hello'], array_column($saved, 'title'));
        $admin('POST', '/admin-api/v1/support-replies/remove', ['id' => array_column($saved, 'id')[0] ?? '']);

        // The mail worker: a missed target is told once, and three years after closing everything is gone.
        $clock = new MutableClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        $watch = $this->watch($clock);
        $second = self::body($this->send($alice, 'POST /api/v1/support/tickets', ['service_type' => null, 'service_id' => null] + $ticket), 201);
        self::assertSame(0, $watch->checkTargets());
        $clock->advance('+3700 seconds');
        self::assertSame(1, $watch->checkTargets());
        self::assertSame(0, $watch->checkTargets());
        self::assertSame(0, $watch->deleteOld());
        $clock->advance('+1100 days');
        self::assertSame(1, $watch->deleteOld());
        self::assertSame([((array) $second['ticket'])['id'] ?? null], array_column(self::rows('SELECT id AS v FROM support_tickets'), 'v'));
        self::assertSame([], self::rows('SELECT seq AS v FROM support_notes'));
        self::assertCount(1, self::rows('SELECT seq AS v FROM support_messages'));
    }

    private function watch(MutableClock $clock): SupportWatch
    {
        $container = AppFactory::create(self::basePath())->container();
        [$connection, $repository] = [Resolve::get($container, \Paxofi\Core\Contracts\Connection::class), Resolve::get($container, \Paxofi\Core\Contracts\Repository::class)];
        $tickets = new MysqlSupportTicketStore($connection, $repository);
        $emails = new SupportEmails($tickets, Resolve::get($container, \PaxofiCloud\Application\Contracts\StaffDirectory::class), Resolve::get($container, \PaxofiCloud\Application\Contracts\EmailOutbox::class));

        return new SupportWatch($tickets, new MysqlStaffSupportStore($connection, $repository), $emails, Resolve::get($container, \Paxofi\Core\Contracts\TransactionManager::class), $clock, new RecordingLogger());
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
