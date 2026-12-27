<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Payments\CreditTopUps;
use PaxofiCloud\Application\Payments\PaymentRefused;
use PaxofiCloud\Application\Payments\TopUpLimitAlert;
use PaxofiCloud\Domain\Payments\Gateway;
use PaxofiCloud\Http\Controllers\CreditTopUpController;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryBillingStore;
use PaxofiCloud\Tests\Support\InMemoryCreditTopUpStore;
use PaxofiCloud\Tests\Support\InMemoryPaymentAttemptStore;
use PaxofiCloud\Tests\Support\InMemoryPaymentFeeSettingsStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PAYMENTS.md TF-2; PT-91: who pays, for which account and in which currency is never in the request. */
final class CreditTopUpControllerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string ME = 'd1000000000000000000000000000001';
    private const string VIEWER = 'd1000000000000000000000000000002';

    private Sessions $sessions;
    private InMemoryCreditTopUpStore $store;
    private CreditTopUpController $controller;

    protected function setUp(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-26T10:00:00Z'));
        $billing = new InMemoryBillingStore();
        $billing->owners = [self::ACCOUNT => self::ME];
        $details = BillingDetails::fromInput([
            'full_name' => 'Ada Okafor', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        $billing->save(self::ACCOUNT, $details, $details->defaultCurrency(), $clock->now());
        $attempts = new InMemoryPaymentAttemptStore();
        $attempts->connected['staging'] = [Gateway::Paystack];
        $this->store = new InMemoryCreditTopUpStore($attempts);
        $on = new class implements SwitchReader {
            public function isOn(OperatingSwitch $switch, string $scope = ''): bool
            {
                return $switch === OperatingSwitch::TopUp;
            }
        };
        $this->sessions = new Sessions(new InMemorySessionStore(), $clock);
        $this->controller = new CreditTopUpController(
            new CreditTopUps($this->store, $attempts, $billing, new InMemoryPaymentFeeSettingsStore(), $on, AuditFixtures::trail(new InMemoryAuditLog()), $clock, 'staging', new TopUpLimitAlert(new InMemoryStaffDirectory(), new RecordingOutbox(), new ScriptedRateLimiter(), new RecordingLogger())),
            $this->sessions,
        );
    }

    private function signIn(string $identity = self::ME): IssuedSession
    {
        return $this->sessions->issue($identity, self::ACCOUNT, AuditFixtures::client());
    }

    /** @param array<string, mixed> $body */
    private function post(?IssuedSession $session, array $body, ?string $csrf = null, string $key = 'kkkkkkkkkkkkkkkkkkkk'): HttpResponse
    {
        $headers = ['content-type' => 'application/json', 'idempotency-key' => $key];
        if ($session !== null) {
            $headers['cookie'] = SessionCookie::NAME . '=' . $session->sessionId;
            $headers['x-csrf-token'] = $csrf ?? $session->csrfToken;
        }

        return $this->controller->start(new Request('POST', '/api/v1/credit/top-ups', $headers, (string) json_encode($body)));
    }

    /** @param array<string, string> $query */
    private function options(IssuedSession $session, array $query = []): HttpResponse
    {
        return $this->controller->options(new Request('GET', '/api/v1/credit/top-ups/options', ['cookie' => SessionCookie::NAME . '=' . $session->sessionId], '', $query));
    }

    public function testASessionAndCsrfAreNeeded(): void
    {
        $body = ['amount' => 1_000_000, 'gateway' => 'paystack'];
        self::assertSame(401, $this->post(null, $body)->status());
        self::assertSame(403, $this->post($this->signIn(), $body, 'wrong')->status());
        self::assertSame(403, $this->post($this->signIn(self::VIEWER), $body)->status(), 'a member who may not pay');
        self::assertSame([], $this->store->created);
    }

    public function testTheAccountPersonAndCurrencyComeFromTheSession(): void
    {
        $session = $this->signIn();
        $body = ['amount' => 1_000_000, 'gateway' => 'paystack'];
        $extra = [];
        foreach (['account_id' => str_repeat('b', 32), 'currency' => 'USD', 'fee' => 0] as $field => $value) {
            $extra[] = $this->post($session, [...$body, $field => $value])->status();
        }
        self::assertSame([400, 400, 400], $extra);
        $wrong = [];
        foreach (['1000000', 1_000_000.5, null, true] as $amount) {
            $wrong[] = $this->post($session, ['amount' => $amount, 'gateway' => 'paystack'])->status();
        }
        self::assertSame([400, 400, 400, 400], $wrong);

        self::assertSame(201, $this->post($session, $body)->status());
        self::assertSame(200, $this->post($session, $body)->status(), 'the same key again');
        self::assertCount(1, $this->store->created);
        $topUp = $this->store->created[0];
        self::assertSame([self::ACCOUNT, self::ME, 'NGN'], [$topUp->accountId, $topUp->requestedBy, $topUp->credit->currency->value]);
    }

    public function testRefusalsMapToStatuses(): void
    {
        $session = $this->signIn();
        self::assertSame(422, $this->post($session, ['amount' => 1, 'gateway' => 'paystack'])->status());
        self::assertSame(422, $this->post($session, ['amount' => 1_000_000, 'gateway' => 'flutterwave'])->status());
        self::assertSame(400, $this->post($session, ['amount' => 1_000_000, 'gateway' => 'paystack'], key: 'short')->status());
        $this->store->refuse = new PaymentRefused(PaymentRefused::CREDIT_LIMIT);
        self::assertSame(409, $this->post($session, ['amount' => 1_000_000, 'gateway' => 'paystack'])->status());
        $this->store->refuse = new PaymentRefused(PaymentRefused::TOO_MANY, 3600);
        $busy = $this->post($session, ['amount' => 1_000_000, 'gateway' => 'paystack']);
        self::assertSame([429, ['3600']], [$busy->status(), (array) ($busy->headers()['retry-after'] ?? [])]);
    }

    public function testTheHistoryIsTheAccountsOwn(): void
    {
        $session = $this->signIn();
        $this->post($session, ['amount' => 1_000_000, 'gateway' => 'paystack']);
        $read = fn (IssuedSession $s): string => $this->controller->history(new Request('GET', '/api/v1/credit/top-ups', ['cookie' => SessionCookie::NAME . '=' . $s->sessionId]))->body();
        self::assertStringContainsString('"credit":1000000', $read($session));
        self::assertSame('{"top_ups":[]}', $read($this->sessions->issue(self::VIEWER, str_repeat('b', 32), AuditFixtures::client())));
        self::assertSame(401, $this->controller->history(new Request('GET', '/api/v1/credit/top-ups'))->status());
    }

    public function testTheOptions(): void
    {
        $session = $this->signIn();
        $plain = $this->options($session);
        self::assertSame(200, $plain->status());
        self::assertSame(
            ['enabled' => true, 'currency' => 'NGN', 'credit' => 0, 'on_hold' => false, 'minimum' => 100_000, 'maximum' => 50_000_000, 'gateways' => ['paystack'], 'fees' => []],
            json_decode($plain->body(), true),
        );
        self::assertStringContainsString('"total":1000000', $this->options($session, ['amount' => '1000000'])->body());
        self::assertSame(400, $this->options($session, ['amount' => '10.5'])->status());
        self::assertSame(400, $this->options($session, ['amount' => '-5'])->status());
    }
}
