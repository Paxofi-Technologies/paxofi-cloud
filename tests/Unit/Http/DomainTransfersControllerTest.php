<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use Paxofi\Core\Contracts\HttpResponse;
use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Domains\TransferIn\DomainTransferIn;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldCostList;
use PaxofiCloud\Domain\Registrar\TldName;
use PaxofiCloud\Http\Controllers\DomainTransfersController;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FakeTransferCodes;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryBillingStore;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryDomainTransfersIn;
use PaxofiCloud\Tests\Support\InMemoryExtensionSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\InMemoryOrderStore;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\InMemoryTaxRateStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\PricingFixtures;
use PaxofiCloud\Tests\Support\RecordingLock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** The transfer-in endpoints (THREAT-MODEL-PROVISIONING.md PV-258, PV-261): session, CSRF, a fixed body, and the code never echoed. */
final class DomainTransfersControllerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string ME = 'd1000000000000000000000000000001';
    private const string CODE = 'Secret#Code42';

    private Sessions $sessions;
    private InMemoryOrderStore $orders;
    private InMemoryAuditLog $audit;
    private DomainTransfersController $controller;

    protected function setUp(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-20T12:00:00Z'));
        $settings = new InMemoryExtensionSettingsStore();
        $settings->pricing = new DomainPricingSettings(new Markup(1000), new BasisPoints(1000), new RoundingStep(1), new RoundingStep(5000));
        $billing = new InMemoryBillingStore();
        $billing->owners = [self::ACCOUNT => self::ME];
        $details = BillingDetails::fromInput([
            'full_name' => 'Ada Okafor', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001',
            'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        $billing->save(self::ACCOUNT, $details, $details->defaultCurrency(), $clock->now());
        $this->orders = new InMemoryOrderStore();
        $this->orders->billing = $billing;
        $costs = new InMemoryDomainCostStore();
        $costs->saveSnapshot('domainnameapi', new TldCostList([
            new TldCost(new TldName('com'), CostAmount::ofMinor(CostCurrency::USD, 900), CostAmount::ofMinor(CostCurrency::USD, 1000), CostAmount::ofMinor(CostCurrency::USD, 800), null, 1, 10, 'active'),
        ], [], 'live'), null, new \DateTimeImmutable('2026-12-20T02:30:00Z'));
        $rates = new InMemoryFxRateStore();
        $rates->record(PricingFixtures::rates('1500'), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-20T01:00:00Z'));
        $this->audit = new InMemoryAuditLog();
        $this->sessions = new Sessions(new InMemorySessionStore(), $clock);
        $this->controller = new DomainTransfersController(new DomainTransferIn(
            new InMemoryDomainTransfersIn(),
            new ExtensionQuotes(['domainnameapi' => 'live'], $costs, $settings, $rates, $clock, new FixedOrderLevels()),
            $billing,
            new InMemoryTaxRateStore(),
            $this->orders,
            new RecordingLock(),
            new ScriptedRateLimiter(),
            AuditFixtures::trail($this->audit),
            $clock,
            '2026-10-01',
            ['domainnameapi'],
            new FakeTransferCodes(),
        ), $this->sessions);
    }

    private function signIn(): IssuedSession
    {
        return $this->sessions->issue(self::ME, self::ACCOUNT, AuditFixtures::client());
    }

    /** @param array<string, mixed> $body */
    private function post(?IssuedSession $session, array $body, ?string $csrf = null, string $key = 'transfer-key-0000001'): HttpResponse
    {
        $headers = ['content-type' => 'application/json', 'idempotency-key' => $key];
        if ($session !== null) {
            $headers['cookie'] = SessionCookie::NAME . '=' . $session->sessionId;
            $headers['x-csrf-token'] = $csrf ?? $session->csrfToken;
        }

        return $this->controller->place(new Request('POST', '/api/v1/domains/transfer-in', $headers, (string) json_encode($body)));
    }

    /** @return array<string, mixed> */
    private static function body(): array
    {
        return ['domain' => 'example.com', 'auth_code' => self::CODE, 'privacy' => 'private', 'accept_terms' => true, 'contact_consent' => true];
    }

    public function testASessionAndCsrfAreNeededAndTheCodeIsNeverEchoed(): void
    {
        self::assertSame(401, $this->post(null, self::body())->status());
        $session = $this->signIn();
        self::assertSame(403, $this->post($session, self::body(), 'wrong-token')->status());
        self::assertSame([], $this->orders->orders);

        $ok = $this->post($session, self::body());
        self::assertSame(201, $ok->status());
        self::assertStringContainsString('pending_payment', $ok->body());
        self::assertStringNotContainsString(self::CODE, $ok->body());
        self::assertCount(1, $this->orders->orders);
        self::assertStringNotContainsString(self::CODE, (string) json_encode(array_map(static fn ($e): array => $e->details, $this->audit->events)));

        $replay = $this->post($session, self::body());
        self::assertSame(200, $replay->status());
    }

    public function testTheBodyIsFixedAndRefusalsMapToStatuses(): void
    {
        $session = $this->signIn();
        self::assertSame(400, $this->post($session, ['registrar' => 'namecheap'] + self::body())->status());
        self::assertSame(400, $this->post($session, ['privacy' => 'hidden'] + self::body())->status());
        self::assertSame(400, $this->post($session, ['auth_code' => 12345678] + self::body())->status());
        $bad = $this->post($session, ['auth_code' => 'short'] + self::body());
        self::assertSame(422, $bad->status());
        self::assertStringContainsString('validation_failed', $bad->body());
        self::assertStringNotContainsString('short', $bad->body());
        // PV-383: left out counts as not agreed; anything but a boolean is malformed.
        $silent = $this->post($session, array_diff_key(self::body(), ['contact_consent' => true]), key: 'transfer-key-0000003');
        self::assertSame(422, $silent->status());
        self::assertStringContainsString('contact_consent_required', $silent->body());
        self::assertSame(400, $this->post($session, ['contact_consent' => 'yes'] + self::body())->status());
        $unknown = $this->post($session, ['domain' => 'example.io'] + self::body(), key: 'transfer-key-0000002');
        self::assertSame(422, $unknown->status());
        self::assertStringContainsString('transfer_unavailable', $unknown->body());
        self::assertSame(400, $this->post($session, self::body(), key: 'bad')->status());
    }

    public function testTheQuoteAndTheListNeedASession(): void
    {
        $session = $this->signIn();
        $cookie = ['cookie' => SessionCookie::NAME . '=' . $session->sessionId];

        self::assertSame(401, $this->controller->quote(new Request('GET', '/api/v1/domains/transfer-in', [], '', ['domain' => 'example.com']))->status());
        $quote = $this->controller->quote(new Request('GET', '/api/v1/domains/transfer-in', $cookie, '', ['domain' => 'example.com']));
        self::assertSame(200, $quote->status());
        self::assertStringContainsString('"transferable":true', $quote->body());
        self::assertStringNotContainsString('domainnameapi', $quote->body());
        $list = $this->controller->list(new Request('GET', '/api/v1/domains/transfers', $cookie));
        self::assertSame([200, '{"transfers":[]}'], [$list->status(), $list->body()]);
    }
}
