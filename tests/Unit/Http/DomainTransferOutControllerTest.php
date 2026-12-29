<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Domains\TransferOut\DomainTransferOut;
use PaxofiCloud\Application\Email\EmailAddress;
use PaxofiCloud\Application\Identity\Mfa\MfaSettings;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Http\Controllers\DomainTransferOutController;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Tests\Support\CountingPasswordHasher;
use PaxofiCloud\Tests\Support\FixedSwitchReader;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainLocks;
use PaxofiCloud\Tests\Support\InMemoryIdentityStore;
use PaxofiCloud\Tests\Support\InMemoryMfaStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\MfaFixtures;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** Lock and transfer code endpoints (THREAT-MODEL-PROVISIONING.md PV-273; PV-T134): session, CSRF, a step-up for unlock and code, never a code in a response. */
final class DomainTransferOutControllerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string DOMAIN = 'f1000000000000000000000000000001';
    private const string ME = 'd1000000000000000000000000000001';
    private const string PASSWORD = 'correct horse battery staple';

    private InMemoryDomainLocks $store;
    private InMemoryAuditLog $audit;
    private Sessions $sessions;
    private FixedSwitchReader $switches;
    private DomainTransferOutController $controller;

    protected function setUp(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-19T09:00:00Z'));
        $this->store = new InMemoryDomainLocks();
        $this->store->domain(self::DOMAIN, self::ACCOUNT, 'example.com');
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
        $this->controller = new DomainTransferOutController(
            new DomainTransferOut($this->store, $clock, AuditFixtures::trail($this->audit), DomainTransferOut::availableIn('staging')),
            $this->sessions,
            $stepUp,
        );
    }

    private function signIn(): IssuedSession
    {
        return $this->sessions->issue(self::ME, self::ACCOUNT, AuditFixtures::client());
    }

    /** @param array<string, mixed> $body */
    private function post(string $action, ?IssuedSession $session, array $body, ?string $csrf = null): HttpResponse
    {
        $headers = ['content-type' => 'application/json'];
        if ($session !== null) {
            $headers['cookie'] = SessionCookie::NAME . '=' . $session->sessionId;
            $headers['x-csrf-token'] = $csrf ?? $session->csrfToken;
        }
        $request = new Request('POST', '/api/v1/domains/' . $action, $headers, (string) json_encode($body));

        return $action === 'lock' ? $this->controller->lock($request) : $this->controller->code($request);
    }

    public function testUnlockAndCodeNeedAStepUpAndLockDoesNot(): void
    {
        self::assertSame(401, $this->post('lock', null, ['domain_id' => self::DOMAIN, 'locked' => false])->status());
        $session = $this->signIn();
        self::assertSame(403, $this->post('lock', $session, ['domain_id' => self::DOMAIN, 'locked' => false], 'wrong')->status());
        self::assertSame(422, $this->post('lock', $session, ['domain_id' => self::DOMAIN, 'locked' => false])->status());
        self::assertSame(422, $this->post('transfer-code', $session, ['domain_id' => self::DOMAIN, 'password' => 'nope'])->status());
        self::assertSame([], $this->store->requests, 'nothing is queued without the step-up');

        self::assertSame(202, $this->post('lock', $session, ['domain_id' => self::DOMAIN, 'locked' => true])->status());
        self::assertSame(400, $this->post('lock', $session, ['domain_id' => self::DOMAIN, 'locked' => true, 'password' => self::PASSWORD])->status());
    }

    /** PV-393, PV-T170: without two-step verification, unlock and code are refused unless staff allow password-only changes; lock is not. */
    public function testUnlockAndCodeNeedTwoStepUnlessStaffAllowPasswordOnly(): void
    {
        $this->switches->on = [];
        $session = $this->signIn();
        foreach (['lock' => ['locked' => false], 'transfer-code' => []] as $action => $extra) {
            $response = $this->post($action, $session, ['domain_id' => self::DOMAIN, 'password' => self::PASSWORD, ...$extra]);
            self::assertSame(403, $response->status(), $action);
            self::assertStringContainsString('two_step_required', $response->body());
        }
        self::assertSame([], $this->store->requests, 'nothing is queued');
        self::assertSame(202, $this->post('lock', $session, ['domain_id' => self::DOMAIN, 'locked' => true])->status());
    }

    public function testACodeRequestIsAcceptedButNoCodeIsEverReturned(): void
    {
        $session = $this->signIn();
        $response = $this->post('transfer-code', $session, ['domain_id' => self::DOMAIN, 'password' => self::PASSWORD]);

        self::assertSame(202, $response->status());
        $body = json_decode($response->body(), true);
        self::assertIsArray($body);
        $view = $body['transfer_out'] ?? null;
        self::assertIsArray($view);
        self::assertTrue($view['code_pending'] ?? null);
        self::assertArrayNotHasKey('code', $view);
        self::assertStringNotContainsString(self::PASSWORD, $response->body());
        self::assertStringNotContainsString(self::PASSWORD, (string) json_encode(array_map(static fn ($e): array => $e->details, $this->audit->events)));

        $again = $this->post('transfer-code', $session, ['domain_id' => self::DOMAIN, 'password' => self::PASSWORD]);
        self::assertSame(409, $again->status());
        self::assertStringContainsString('transfer_out_pending', $again->body());
    }

    public function testTheViewNeedsASessionAndTheAccountsOwnDomain(): void
    {
        $session = $this->signIn();
        $get = fn (string $id): HttpResponse => $this->controller->view(new Request('GET', '/api/v1/domains/transfer-out', ['cookie' => SessionCookie::NAME . '=' . $session->sessionId], '', ['domain_id' => $id]));
        self::assertSame(200, $get(self::DOMAIN)->status());
        self::assertStringContainsString('"lock":"unknown"', $get(self::DOMAIN)->body());
        self::assertSame(404, $get('f9999999999999999999999999999999')->status());
    }
}
