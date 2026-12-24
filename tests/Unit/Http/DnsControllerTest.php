<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Domains\Dns\DomainDns;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Controllers\DnsController;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDnsZoneStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/** The DNS endpoints need a session, and CSRF to change anything (domain management threat model DM-2, DM-14, DM-15). */
final class DnsControllerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string OTHER = 'a2000000000000000000000000000002';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string ME = 'd1000000000000000000000000000001';

    private InMemoryDnsZoneStore $store;
    private Sessions $sessions;
    private DnsController $controller;

    protected function setUp(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-15T09:00:00Z'));
        $domains = new InMemoryDomainPrivacyStore();
        $domains->domain(self::DOMAIN, self::ACCOUNT, 'example.com', 'domainnameapi', simulated: true);
        $this->store = new InMemoryDnsZoneStore($domains);
        $this->sessions = new Sessions(new InMemorySessionStore(), $clock);
        $this->controller = new DnsController(new DomainDns($this->store, $domains, $clock, AuditFixtures::trail(new InMemoryAuditLog())), $this->sessions);
    }

    private function signIn(string $account = self::ACCOUNT): IssuedSession
    {
        return $this->sessions->issue(self::ME, $account, AuditFixtures::client());
    }

    /** @param array<string, mixed> $body */
    private function post(string $action, ?IssuedSession $session, array $body, ?string $csrf = null): HttpResponse
    {
        $headers = ['content-type' => 'application/json'];
        if ($session !== null) {
            $headers['cookie'] = SessionCookie::NAME . '=' . $session->sessionId;
            $headers['x-csrf-token'] = $csrf ?? $session->csrfToken;
        }
        $request = new Request('POST', '/api/v1/domains/dns/records', $headers, (string) json_encode($body));

        return match ($action) {
            'add' => $this->controller->addRecord($request),
            'update' => $this->controller->updateRecord($request),
            'email' => $this->controller->setUpEmail($request),
            'preview' => $this->controller->previewEmail($request),
            default => $this->controller->deleteRecord($request),
        };
    }

    private function get(?IssuedSession $session, string $domainId = self::DOMAIN): HttpResponse
    {
        $headers = $session === null ? [] : ['cookie' => SessionCookie::NAME . '=' . $session->sessionId];

        return $this->controller->zone(new Request('GET', '/api/v1/domains/dns', $headers, '', ['domain_id' => $domainId]));
    }

    /** @return array<mixed> */
    private static function zone(HttpResponse $response): array
    {
        $body = json_decode($response->body(), true);
        self::assertIsArray($body);
        $zone = $body['zone'] ?? null;
        self::assertIsArray($zone);

        return $zone;
    }

    /** @return list<array<mixed>> */
    private static function records(HttpResponse $response): array
    {
        $records = self::zone($response)['records'] ?? null;
        self::assertIsArray($records);
        $list = [];
        foreach ($records as $record) {
            self::assertIsArray($record);
            $list[] = $record;
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    private static function record(array $fields = []): array
    {
        return ['domain_id' => self::DOMAIN] + $fields + ['name' => 'www', 'type' => 'A', 'value' => '192.0.2.1'];
    }

    public function testReadingNeedsASessionAndChangingNeedsCsrfToo(): void
    {
        self::assertSame(401, $this->get(null)->status());
        self::assertSame(401, $this->post('add', null, self::record())->status());
        $session = $this->signIn();
        self::assertSame(403, $this->post('add', $session, self::record(), 'wrong-token')->status());
        self::assertSame([], $this->store->records);

        $added = $this->post('add', $session, self::record());
        self::assertSame(202, $added->status());
        self::assertSame('no-store', $added->header('cache-control'));
        $zone = self::zone($added);
        self::assertSame([true, true], [$zone['pending'], $zone['editable']]);

        $read = $this->get($session);
        self::assertSame(200, $read->status());
        self::assertCount(1, self::records($read));
    }

    public function testRecordsAreUpdatedAndDeletedById(): void
    {
        $session = $this->signIn();
        $id = self::records($this->post('add', $session, self::record()))[0]['id'] ?? null;
        self::assertIsString($id);

        $updated = $this->post('update', $session, self::record(['record_id' => $id, 'value' => '192.0.2.2']));
        self::assertSame(202, $updated->status());
        self::assertSame('192.0.2.2', self::records($updated)[0]['value'] ?? null);

        $deleted = $this->post('delete', $session, ['domain_id' => self::DOMAIN, 'record_id' => $id]);
        self::assertSame(202, $deleted->status());
        self::assertSame([], self::records($deleted));
        self::assertSame(404, $this->post('delete', $session, ['domain_id' => self::DOMAIN, 'record_id' => $id])->status());
    }

    public function testRefusalsMapToStatuses(): void
    {
        $session = $this->signIn();
        self::assertSame(400, $this->post('add', $session, self::record(['extra' => 1]))->status());
        self::assertSame(400, $this->get($session, 'not-an-id')->status());

        $invalid = $this->post('add', $session, self::record(['value' => 'nope', 'ttl' => 5]));
        self::assertSame(422, $invalid->status());
        self::assertStringContainsString('validation_failed', $invalid->body());
        self::assertStringContainsString('out_of_range', $invalid->body());

        self::assertSame(202, $this->post('add', $session, self::record())->status());
        $duplicate = $this->post('add', $session, self::record());
        self::assertSame(409, $duplicate->status());
        self::assertStringContainsString('dns_record_duplicate', $duplicate->body());

        // DM-2: another account's domain is the same 404 as an unknown one, for reads and writes.
        $theirs = $this->signIn(self::OTHER);
        self::assertSame(404, $this->get($theirs)->status());
        self::assertSame(404, $this->post('add', $theirs, self::record(['name' => 'api']))->status());
        self::assertSame(404, $this->get($session, 'f9999999999999999999999999999999')->status());
    }

    public function testTheRateLimitSaysWhenToTryAgain(): void
    {
        $session = $this->signIn();
        for ($i = 0; $i < DomainDns::LIMIT; $i++) {
            self::assertSame(202, $this->post('add', $session, self::record(['name' => 'h' . $i]))->status());
        }

        $limited = $this->post('add', $session, self::record(['name' => 'one-more']));
        self::assertSame(429, $limited->status());
        self::assertSame((string) DomainDns::WINDOW_SECONDS, $limited->header('retry-after'));
    }

    /** THREAT-MODEL-PROVISIONING.md PV-366, PV-368. */
    public function testEmailSetUpNeedsASessionAndCsrfAndIsShownFirst(): void
    {
        $body = ['domain_id' => self::DOMAIN, 'provider' => 'google'];
        $session = $this->signIn();
        foreach (['preview', 'email'] as $action) {
            self::assertSame(401, $this->post($action, null, $body)->status());
            self::assertSame(403, $this->post($action, $session, $body, 'wrong-token')->status());
            self::assertSame(404, $this->post($action, $this->signIn(self::OTHER), $body + ($action === 'email' ? ['plan' => str_repeat('0', 64)] : []))->status());
        }
        self::assertSame(422, $this->post('preview', $session, ['provider' => 'microsoft'] + $body)->status());

        $shown = $this->post('preview', $session, $body);
        self::assertSame([200, 'no-store', []], [$shown->status(), $shown->header('cache-control'), $this->store->records]);
        $decoded = json_decode($shown->body(), true);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['email']);
        self::assertSame(409, $this->post('email', $session, $body + ['plan' => str_repeat('0', 64)])->status());
        $applied = $this->post('email', $session, $body + ['plan' => $decoded['email']['plan']]);
        self::assertSame(202, $applied->status());
        self::assertCount(2, self::records($applied));
    }
}
