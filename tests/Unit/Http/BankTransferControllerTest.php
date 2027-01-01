<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Application\Payments\Transfers\BankTransferAccounts;
use PaxofiCloud\Http\Controllers\BankTransferController;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedSwitchReader;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryBankTransferStore;
use PaxofiCloud\Tests\Support\InMemoryBillingStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md BT-1; PT-106: the account and the member come from the session, and the body takes nothing. */
final class BankTransferControllerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string ME = 'd1000000000000000000000000000001';
    private const string VIEWER = 'd1000000000000000000000000000002';

    private Sessions $sessions;
    private InMemoryBankTransferStore $store;
    private BankTransferController $controller;

    protected function setUp(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2027-01-01T10:00:00Z'));
        $billing = new InMemoryBillingStore();
        $billing->owners = [self::ACCOUNT => self::ME];
        $details = BillingDetails::fromInput([
            'full_name' => 'Ada Okafor', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        $billing->save(self::ACCOUNT, $details, $details->defaultCurrency(), $clock->now());
        $this->store = new InMemoryBankTransferStore();
        $this->sessions = new Sessions(new InMemorySessionStore(), $clock);
        $this->controller = new BankTransferController(
            new BankTransferAccounts($this->store, $billing, new FixedSwitchReader(OperatingSwitch::BankTransferAccounts), new ScriptedRateLimiter(), AuditFixtures::trail(new InMemoryAuditLog()), $clock),
            $this->sessions,
        );
    }

    private function signIn(string $identity = self::ME): IssuedSession
    {
        return $this->sessions->issue($identity, self::ACCOUNT, AuditFixtures::client());
    }

    private function post(?IssuedSession $session, string $body = '{}', ?string $csrf = null): HttpResponse
    {
        $headers = ['content-type' => 'application/json'];
        if ($session !== null) {
            $headers['cookie'] = SessionCookie::NAME . '=' . $session->sessionId;
            $headers['x-csrf-token'] = $csrf ?? $session->csrfToken;
        }

        return $this->controller->request(new Request('POST', '/api/v1/credit/transfer-account', $headers, $body));
    }

    private function show(IssuedSession $session): HttpResponse
    {
        return $this->controller->show(new Request('GET', '/api/v1/credit/transfer-account', ['cookie' => SessionCookie::NAME . '=' . $session->sessionId], ''));
    }

    /** @return array<array-key, mixed> */
    private static function body(HttpResponse $response): array
    {
        $body = json_decode($response->body(), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($body);

        return $body;
    }

    public function testTheOwnerAsksWithAnEmptyBodyAndSeesTheRequest(): void
    {
        $me = $this->signIn();

        $response = $this->post($me);

        self::assertSame(202, $response->status());
        self::assertSame(['state' => 'requested'], self::body($response));
        self::assertSame('requested', self::body($this->show($me))['state']);
        self::assertSame(['no-store'], $response->headers()['cache-control'] ?? null);
        self::assertSame(409, $this->post($me)->status());
    }

    public function testAnyFieldInTheBodyIsRefusedSoNoAccountOrPersonCanBeNamed(): void
    {
        $me = $this->signIn();
        foreach (['{"account_id":"a1000000000000000000000000000009"}', '[]', '', 'null'] as $body) {
            self::assertSame(400, $this->post($me, $body)->status(), $body);
        }
        self::assertSame([], $this->store->accounts);
    }

    public function testAMemberWhoMayNotPayAndARequestWithoutTheCsrfTokenAreRefused(): void
    {
        $viewer = $this->signIn(self::VIEWER);
        $response = $this->post($viewer);
        self::assertSame(403, $response->status());
        self::assertSame(PaymentRefused::NOT_OWNER, self::body($response)['code'] ?? null);
        self::assertSame(403, $this->show($viewer)->status());

        self::assertSame(403, $this->post($this->signIn(), csrf: 'wrong')->status());
        self::assertSame(401, $this->post(null)->status());
    }
}
