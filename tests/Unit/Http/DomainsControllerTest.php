<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Http;

use Paxofi\Core\Http\Request;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenew;
use PaxofiCloud\Application\Domains\Privacy\DomainPrivacy;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewal;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Pricing\DecimalRate;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\ExchangeRates;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryBillingStore;
use PaxofiCloud\Tests\Support\InMemoryDomainAutoRenewStore;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryExtensionSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\InMemoryOrderStore;
use PaxofiCloud\Tests\Support\InMemoryTaxRateStore;
use PaxofiCloud\Tests\Support\RecordingLock;
use PaxofiCloud\Tests\Support\ScriptedAccountCredit;
use PaxofiCloud\Tests\Support\ScriptedPriceFeed;
use PaxofiCloud\Application\Domains\Restore\DomainRestoreRequests;
use PaxofiCloud\Application\Provisioning\ProvisioningStaffAlerts;
use PaxofiCloud\Application\Identity\Session\IssuedSession;
use PaxofiCloud\Application\Identity\Session\Sessions;
use PaxofiCloud\Domain\Provisioning\JobState;
use PaxofiCloud\Http\Controllers\DomainsController;
use PaxofiCloud\Http\SessionCookie;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\FixedProvisioningAlertStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryDomainRestoreRequestStore;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\InMemorySessionStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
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

    /** PV-229, PV-230: the body names the domain only; another account's domain is 404; a repeat is 200. */
    public function testARestoreRequest(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-14T09:00:00Z'));
        $this->store->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-11-01T00:00:00Z');
        $trail = new AuditTrail(new InMemoryAuditLog(), $clock, new RecordingLogger());
        $alerts = new ProvisioningStaffAlerts(new FixedProvisioningAlertStore(), new InMemoryStaffDirectory(), new RecordingOutbox(), new InMemoryRedis(), new ScriptedRateLimiter(), $trail, $clock, new RecordingLogger());
        $controller = new DomainsController(
            new DomainPrivacy($this->store, $clock, $trail),
            $this->sessions,
            restore: new DomainRestoreRequests($this->store, new InMemoryDomainRestoreRequestStore($this->store), new ScriptedRateLimiter(), $alerts, $trail, $clock),
        );
        $send = static function (IssuedSession $session, string $body) use ($controller): \Paxofi\Core\Contracts\HttpResponse {
            return $controller->requestRestore(new Request('POST', '/api/v1/domains/restore', [
                'content-type' => 'application/json',
                'cookie' => SessionCookie::NAME . '=' . $session->sessionId,
                'x-csrf-token' => $session->csrfToken,
            ], $body));
        };
        $mine = $this->signIn();

        self::assertSame(400, $send($mine, (string) json_encode(['domain_id' => self::DOMAIN, 'fee' => 0]))->status(), 'nothing but the domain');
        self::assertSame(404, $send($this->signIn(self::OTHER), (string) json_encode(['domain_id' => self::DOMAIN]))->status(), 'PV-T116');
        self::assertSame([], $this->store->restoreRequests);

        $first = $send($mine, (string) json_encode(['domain_id' => self::DOMAIN]));
        self::assertSame(201, $first->status());
        $domain = self::json($first)['domain'] ?? null;
        self::assertIsArray($domain);
        $restore = $domain['restore'] ?? null;
        self::assertIsArray($restore);
        self::assertSame('2026-12-14T09:00:00+00:00', $restore['requested_at'] ?? null);
        self::assertSame(200, $send($mine, (string) json_encode(['domain_id' => self::DOMAIN]))->status(), 'PV-230: the first request');
    }

    /** PV-236, PV-243: on and off with payments.make and the terms; credit and state for a page of domains. */
    public function testAutoRenew(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-14T09:00:00Z'));
        $domain = 'f1000000000000000000000000000002';
        $this->store->domain($domain, self::ACCOUNT, 'shop.com', 'domainnameapi');
        $this->store->expiry[$domain] = new \DateTimeImmutable('2027-06-01T00:00:00Z');
        $trail = new AuditTrail(new InMemoryAuditLog(), $clock, new RecordingLogger());
        $billing = new InMemoryBillingStore();
        $billing->owners = [self::ACCOUNT => 'd1000000000000000000000000000001', self::OTHER => 'd1000000000000000000000000000001'];
        $details = BillingDetails::fromInput([
            'full_name' => 'Test Person', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001',
            'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        $billing->save(self::ACCOUNT, $details, $details->defaultCurrency(), $clock->now());
        $settings = new InMemoryExtensionSettingsStore();
        $settings->pricing = new DomainPricingSettings(new Markup(1000), new BasisPoints(1000), new RoundingStep(1), new RoundingStep(5000));
        $costs = new InMemoryDomainCostStore();
        ScriptedPriceFeed::saveSplit($costs, ['com' => 1000], new \DateTimeImmutable('2026-12-14T02:30:00Z'));
        $rates = new InMemoryFxRateStore();
        $rates->record(new ExchangeRates(['USD' => new DecimalRate('1'), 'NGN' => new DecimalRate('1500'), 'EUR' => new DecimalRate('0.9')], 'test', new \DateTimeImmutable()), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-14T01:00:00Z'));
        $orders = new InMemoryOrderStore();
        $renewal = new DomainRenewal($this->store, new ExtensionQuotes(['domainnameapi' => 'live'], $costs, $settings, $rates, $clock, new FixedOrderLevels()), $billing, new InMemoryTaxRateStore(), $orders, new RecordingLock(), new ScriptedRateLimiter(), $trail, $clock, '2026-12-15', ['domainnameapi']);
        $credit = new ScriptedAccountCredit($orders);
        $credit->balances[self::ACCOUNT . '|NGN'] = 2_500_000;
        $choices = new InMemoryDomainAutoRenewStore();
        $controller = new DomainsController(
            new DomainPrivacy($this->store, $clock, $trail),
            $this->sessions,
            $renewal,
            autoRenew: new DomainAutoRenew($this->store, $choices, $renewal, $billing, $credit, new ScriptedRateLimiter(), $trail, $clock, '2026-12-15'),
        );
        $send = static function (?IssuedSession $session, string $body) use ($controller): \Paxofi\Core\Contracts\HttpResponse {
            $headers = ['content-type' => 'application/json'];
            if ($session !== null) {
                $headers += ['cookie' => SessionCookie::NAME . '=' . $session->sessionId, 'x-csrf-token' => $session->csrfToken];
            }

            return $controller->changeAutoRenew(new Request('POST', '/api/v1/domains/auto-renew', $headers, $body));
        };
        $mine = $this->signIn();

        self::assertSame(401, $send(null, (string) json_encode(['domain_id' => $domain, 'enabled' => true, 'accept_terms' => true]))->status());
        self::assertSame(400, $send($mine, (string) json_encode(['domain_id' => $domain, 'enabled' => true, 'accept_terms' => true, 'price' => 1]))->status(), 'nothing but the domain, on or off and the terms');
        self::assertSame(400, $send($mine, (string) json_encode(['domain_id' => $domain, 'enabled' => 'yes']))->status());
        self::assertSame(404, $send($this->signIn(self::OTHER), (string) json_encode(['domain_id' => $domain, 'enabled' => true, 'accept_terms' => true]))->status(), 'another account\'s domain');
        $noTerms = $send($mine, (string) json_encode(['domain_id' => $domain, 'enabled' => true]));
        self::assertSame(422, $noTerms->status());
        self::assertStringContainsString('terms_not_accepted', $noTerms->body());
        $unavailable = $send($mine, (string) json_encode(['domain_id' => self::DOMAIN, 'enabled' => true, 'accept_terms' => true]));
        self::assertSame(409, $unavailable->status(), 'spaceship has no renew call in this test');
        self::assertStringContainsString('auto_renew_unavailable', $unavailable->body());
        self::assertSame([], $choices->choices);

        $on = $send($mine, (string) json_encode(['domain_id' => $domain, 'enabled' => true, 'accept_terms' => true]));
        self::assertSame(200, $on->status());
        self::assertSame(['domain_id' => $domain, 'enabled' => true, 'changed' => true], self::json($on));
        self::assertSame(['domain_id' => $domain, 'enabled' => true, 'changed' => false], self::json($send($mine, (string) json_encode(['domain_id' => $domain, 'enabled' => true, 'accept_terms' => true]))));
        self::assertTrue(self::json($send($mine, (string) json_encode(['domain_id' => $domain, 'enabled' => false])))['changed'], 'turning it off needs no terms');

        $view = $controller->autoRenewStatus(new Request('GET', '/api/v1/domains/auto-renew', ['cookie' => SessionCookie::NAME . '=' . $mine->sessionId], '', ['page' => '1']));
        self::assertSame(200, $view->status());
        $autoRenew = self::json($view)['auto_renew'] ?? null;
        self::assertIsArray($autoRenew);
        self::assertSame(['amount' => 2_500_000, 'currency' => 'NGN', 'on_hold' => false], $autoRenew['credit']);
        $rows = $autoRenew['domains'];
        self::assertIsArray($rows);
        self::assertCount(2, $rows);
        $byId = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            self::assertIsString($row['domain_id'] ?? null);
            $byId[$row['domain_id']] = $row;
        }
        self::assertFalse($byId[$domain]['enabled']);
        self::assertTrue($byId[$domain]['offered']);
        self::assertFalse($byId[self::DOMAIN]['offered']);
        self::assertSame(400, $controller->autoRenewStatus(new Request('GET', '/api/v1/domains/auto-renew', ['cookie' => SessionCookie::NAME . '=' . $mine->sessionId], '', ['page' => '0']))->status());
    }
}
