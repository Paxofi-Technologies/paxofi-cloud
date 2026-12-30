<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Controllers\OutsideDomainsController;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryHostingSalesStore;
use PaxofiCloud\Tests\Support\InMemoryOutsideDomainStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\OutsideDomainFixtures;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-409: the routes need a session, and CSRF to change anything. */
final class OutsideDomainsControllerTest extends TestCase
{
    private InMemoryOutsideDomainStore $store;
    private InMemoryHostingSalesStore $switch;
    private Sessions $sessions;
    private OutsideDomainsController $controller;

    protected function setUp(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2027-02-01T09:00:00Z'));
        $this->store = new InMemoryOutsideDomainStore();
        $this->switch = new InMemoryHostingSalesStore('on');
        $this->sessions = new Sessions(new InMemorySessionStore(), $clock);
        $this->controller = new OutsideDomainsController(OutsideDomainFixtures::domains($this->store, $this->switch, $clock, new InMemoryAuditLog()), $this->sessions);
    }

    /** @param array<string, mixed> $body */
    private function post(string $action, ?IssuedSession $session, array $body, ?string $csrf = null): HttpResponse
    {
        $headers = ['content-type' => 'application/json'] + ($session === null ? [] : ['cookie' => SessionCookie::NAME . '=' . $session->sessionId, 'x-csrf-token' => $csrf ?? $session->csrfToken]);
        $request = new Request('POST', '/api/v1/domains/outside', $headers, (string) json_encode($body));

        return match ($action) {
            'add' => $this->controller->add($request),
            'check' => $this->controller->check($request),
            default => $this->controller->remove($request),
        };
    }

    /** @return array{int, mixed} */
    private static function problem(HttpResponse $response): array
    {
        $body = json_decode($response->body(), true);

        return [$response->status(), is_array($body) ? $body['code'] ?? null : null];
    }

    public function testEveryAnswerIsTheWholeList(): void
    {
        $me = $this->sessions->issue('d1000000000000000000000000000001', 'a1000000000000000000000000000001', AuditFixtures::client());
        $added = $this->post('add', $me, ['domain' => 'shop.com']);
        $id = (string) array_key_first($this->store->domains);
        self::assertSame(200, $added->status());
        self::assertSame('no-store', $added->header('cache-control'));
        $list = $this->controller->list(new Request('GET', '/api/v1/domains/outside', ['cookie' => SessionCookie::NAME . '=' . $me->sessionId], ''));
        self::assertSame($added->body(), $list->body());
        self::assertStringContainsString('"state":"checking"', $this->post('check', $me, ['id' => $id])->body());
        self::assertStringContainsString('"domains":[]', $this->post('remove', $me, ['id' => $id])->body());
        self::assertSame([404, 'domain_not_found'], self::problem($this->post('remove', $me, ['id' => $id])));
    }

    public function testRefusals(): void
    {
        $me = $this->sessions->issue('d1000000000000000000000000000001', 'a1000000000000000000000000000001', AuditFixtures::client());
        self::assertSame(401, $this->post('add', null, ['domain' => 'shop.com'])->status());
        self::assertSame(401, $this->controller->list(new Request('GET', '/api/v1/domains/outside', [], ''))->status());
        self::assertSame(403, $this->post('add', $me, ['domain' => 'shop.com'], 'wrong')->status());
        self::assertSame([400, 'malformed_request'], self::problem($this->post('add', $me, ['domain' => 'shop.com', 'account_id' => 'x'])));
        self::assertSame([422, 'invalid_domain'], self::problem($this->post('add', $me, ['domain' => 'nothing'])));
        $this->switch->level = 'off';
        self::assertSame([409, 'outside_dns_closed'], self::problem($this->post('add', $me, ['domain' => 'shop.com'])));
        $this->switch->level = 'on';
        for ($i = 0; $i < 30; $i++) {
            $last = $this->post('add', $me, ['domain' => 'nothing']);
        }
        self::assertSame(429, $last->status());
        self::assertSame('3600', $last->header('retry-after'));
        self::assertSame([], $this->store->domains);
    }
}
