<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Domains\NameServers\DomainNameServers;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacy;
use PaxofiCloud\Application\Identity\Mfa\MfaSettings;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Http\Controllers\DomainsController;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Tests\Support\CountingPasswordHasher;
use PaxofiCloud\Tests\Support\FixedSwitchReader;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainNameServerStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryIdentityStore;
use PaxofiCloud\Tests\Support\InMemoryMfaStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\MfaFixtures;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** The name server change endpoint needs a session, CSRF and a fresh password (THREAT-MODEL-PROVISIONING.md PV-166; PV-T96). */
final class DomainsControllerNameServersTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string ME = 'd1000000000000000000000000000001';
    private const string PASSWORD = 'correct horse battery staple';

    private InMemoryDomainPrivacyStore $domains;
    private InMemoryAuditLog $audit;
    private Sessions $sessions;
    private FixedSwitchReader $switches;
    private DomainsController $controller;

    protected function setUp(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-14T09:00:00Z'));
        $this->domains = new InMemoryDomainPrivacyStore();
        $this->domains->domain(self::DOMAIN, self::ACCOUNT, 'example.com', 'domainnameapi');
        $this->audit = new InMemoryAuditLog();
        $hasher = new CountingPasswordHasher();
        $identities = new InMemoryIdentityStore();
        $identities->identities[self::ME] = [
            'id' => self::ME, 'email' => 'ada@example.ng', 'lookup' => (new EmailAddress('ada@example.ng'))->hash(), 'full_name' => 'Ada Okafor',
            'phone' => '+2348012345678', 'password_hash' => $hasher->hash(self::PASSWORD), 'status' => 'active', 'terms' => '2026-10-01', 'verified_at' => null, 'account_id' => self::ACCOUNT,
        ];
        // Most tests here sign in without two-step; PV-394 lets staff allow that.
        $this->switches = new FixedSwitchReader(OperatingSwitch::PasswordOnlyDomainChanges);
        $stepUp = new MfaSettings(new InMemoryMfaStore(), $identities, $hasher, new ScriptedRateLimiter(), $clock, MfaFixtures::crypto(), AuditFixtures::trail(), AuditFixtures::alerts(), $this->switches);
        $this->sessions = new Sessions(new InMemorySessionStore(), $clock);
        $trail = AuditFixtures::trail($this->audit);
        $this->controller = new DomainsController(
            new DomainPrivacy($this->domains, $clock, $trail),
            $this->sessions,
            null,
            new DomainNameServers(new InMemoryDomainNameServerStore($this->domains), $this->domains, $clock, $trail),
            $stepUp,
        );
    }

    private function signIn(): IssuedSession
    {
        return $this->sessions->issue(self::ME, self::ACCOUNT, AuditFixtures::client());
    }

    /** @param array<string, mixed> $body */
    private function post(?IssuedSession $session, array $body, ?string $csrf = null): HttpResponse
    {
        $headers = ['content-type' => 'application/json'];
        if ($session !== null) {
            $headers['cookie'] = SessionCookie::NAME . '=' . $session->sessionId;
            $headers['x-csrf-token'] = $csrf ?? $session->csrfToken;
        }

        return $this->controller->changeNameServers(new Request('POST', '/api/v1/domains/nameservers', $headers, (string) json_encode($body)));
    }

    /** @return array<string, mixed> */
    private function body(string $password = self::PASSWORD): array
    {
        return ['domain_id' => self::DOMAIN, 'nameservers' => ['ns1.host.net', 'ns2.host.net'], 'password' => $password];
    }

    public function testASessionCsrfAndTheRightPasswordAreAllNeeded(): void
    {
        self::assertSame(401, $this->post(null, $this->body())->status());
        $session = $this->signIn();
        self::assertSame(403, $this->post($session, $this->body(), 'wrong-token')->status());

        $wrong = $this->post($session, $this->body('not the password'));
        self::assertSame(422, $wrong->status());
        self::assertStringContainsString('validation_failed', $wrong->body());
        $missing = $this->post($session, ['domain_id' => self::DOMAIN, 'nameservers' => ['ns1.host.net', 'ns2.host.net']]);
        self::assertSame(422, $missing->status());
        self::assertSame([], $this->domains->nameServerChanges, 'nothing is queued without the step-up');

        $ok = $this->post($session, $this->body());
        self::assertSame(202, $ok->status());
        self::assertStringNotContainsString(self::PASSWORD, $ok->body());
        self::assertCount(1, $this->domains->nameServerChanges);
        // The password is never written to the change or the audit log.
        self::assertStringNotContainsString(self::PASSWORD, (string) json_encode($this->domains->nameServerChanges));
        self::assertStringNotContainsString(self::PASSWORD, (string) json_encode(array_map(static fn ($e): array => $e->details, $this->audit->events)));
    }

    /** PV-393, PV-T170: without two-step verification, the right password alone is refused unless staff allow it. */
    public function testTwoStepIsRequiredUnlessStaffAllowPasswordOnly(): void
    {
        $this->switches->on = [];
        $response = $this->post($this->signIn(), $this->body());
        self::assertSame(403, $response->status());
        self::assertStringContainsString('two_step_required', $response->body());
        self::assertSame([], $this->domains->nameServerChanges, 'nothing is queued');
    }

    public function testRefusalsMapToStatuses(): void
    {
        $session = $this->signIn();
        self::assertSame(202, $this->post($session, $this->body())->status());
        $pending = $this->post($session, ['nameservers' => ['a.b.co', 'c.d.co']] + $this->body());
        self::assertSame(409, $pending->status());
        self::assertStringContainsString('nameservers_change_pending', $pending->body());

        $unknown = $this->post($session, ['domain_id' => 'f9999999999999999999999999999999'] + $this->body());
        self::assertSame(404, $unknown->status());
        $glue = $this->post($session, ['nameservers' => ['ns1.example.com', 'ns2.example.com']] + $this->body());
        self::assertSame(422, $glue->status());
        self::assertStringContainsString('nameserver_needs_glue', $glue->body());
        self::assertSame(400, $this->post($session, ['extra' => 1] + $this->body())->status());
    }
}
