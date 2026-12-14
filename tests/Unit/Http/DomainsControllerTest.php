<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacy;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Http\Controllers\DomainsController;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PHPUnit\Framework\TestCase;

/** The customer's Domains API (THREAT-MODEL-PROVISIONING.md PV-114; PV-T73, PV-T75). */
final class DomainsControllerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string OTHER = 'a2000000000000000000000000000002';
    private const string DOMAIN = 'f1000000000000000000000000000001';

    private InMemoryDomainPrivacyStore $store;
    private Sessions $sessions;
    private DomainsController $controller;

    protected function setUp(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-14T09:00:00Z'));
        $this->store = new InMemoryDomainPrivacyStore();
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com');
        $this->sessions = new Sessions(new InMemorySessionStore(), $clock);
        $this->controller = new DomainsController(new DomainPrivacy($this->store, $clock, AuditFixtures::trail(new InMemoryAuditLog())), $this->sessions);
    }

    private function signIn(string $account = self::ACCOUNT): IssuedSession
    {
        return $this->sessions->issue('d1000000000000000000000000000001', $account, AuditFixtures::client());
    }

    /** @param array<string, mixed> $body */
    private function post(?IssuedSession $session, array $body, ?string $csrf = null): \Paxofi\Core\Contracts\HttpResponse
    {
        $headers = ['content-type' => 'application/json'];
        if ($session !== null) {
            $headers['cookie'] = SessionCookie::NAME . '=' . $session->sessionId;
            $headers['x-csrf-token'] = $csrf ?? $session->csrfToken;
        }

        return $this->controller->changePrivacy(new Request('POST', '/api/v1/domains/privacy', $headers, (string) json_encode($body)));
    }

    /** @return array<array-key, mixed> */
    private static function json(\Paxofi\Core\Contracts\HttpResponse $response): array
    {
        $data = json_decode($response->body(), true);
        self::assertIsArray($data);

        return $data;
    }

    public function testTheListIsTheSessionAccountsDomainsOnly(): void
    {
        $mine = $this->signIn();
        $response = $this->controller->list(new Request('GET', '/api/v1/domains', ['cookie' => SessionCookie::NAME . '=' . $mine->sessionId], '', ['page' => '1']));
        self::assertSame(200, $response->status());
        $body = self::json($response);
        $domains = $body['domains'] ?? null;
        self::assertIsArray($domains);
        $first = $domains[0] ?? null;
        self::assertIsArray($first);
        self::assertSame('example.com', $first['name'] ?? null);
        self::assertSame('no-store', $response->header('cache-control'));

        $theirs = $this->signIn(self::OTHER);
        $other = self::json($this->controller->list(new Request('GET', '/api/v1/domains', ['cookie' => SessionCookie::NAME . '=' . $theirs->sessionId])));
        self::assertSame([], $other['domains']);

        self::assertSame(401, $this->controller->list(new Request('GET', '/api/v1/domains'))->status());
    }

    public function testAChangeNeedsASessionAndItsCsrfToken(): void
    {
        $body = ['domain_id' => self::DOMAIN, 'privacy' => 'public', 'consent' => true];
        self::assertSame(401, $this->post(null, $body)->status());
        self::assertSame(403, $this->post($this->signIn(), $body, str_repeat('x', 43))->status(), 'PV-T75: a cross-site request has no token');
        self::assertSame([], $this->store->changes);

        $response = $this->post($this->signIn(), $body);
        self::assertSame(202, $response->status());
        $domain = self::json($response)['domain'] ?? null;
        self::assertIsArray($domain);
        $change = $domain['change'] ?? null;
        self::assertIsArray($change);
        self::assertSame(JobState::Queued->value, $change['state'] ?? null);
    }

    public function testRefusalsMapToStatusesAndFixedCodes(): void
    {
        $session = $this->signIn();
        $cases = [
            [['domain_id' => self::DOMAIN, 'privacy' => 'public', 'consent' => false], 422, 'whois_consent_required'],
            [['domain_id' => self::DOMAIN, 'privacy' => 'private', 'consent' => false], 409, 'privacy_unchanged'],
            [['domain_id' => self::DOMAIN, 'privacy' => 'x', 'consent' => false], 400, 'malformed_request'],
        ];
        foreach ($cases as [$body, $status, $code]) {
            $response = $this->post($session, $body);
            self::assertSame($status, $response->status(), $code);
            self::assertStringContainsString($code, $response->body());
        }
        $other = $this->post($this->signIn(self::OTHER), ['domain_id' => self::DOMAIN, 'privacy' => 'public', 'consent' => true]);
        self::assertSame(404, $other->status(), 'PV-T73: another account\'s domain is not found');
    }
}
