<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Renewal;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Domains\Privacy\OpenRenewal;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewal;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewalRefused;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Extensions\ExtensionSettings;
use PaxofiCloud\Domain\Identity\CustomerRole;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Pricing\DecimalRate;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\ExchangeRates;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Domain\Registrar\TldName;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryBillingStore;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryExtensionSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\InMemoryOrderStore;
use PaxofiCloud\Tests\Support\InMemoryTaxRateStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLock;
use PaxofiCloud\Tests\Support\ScriptedPriceFeed;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md §4.18: PV-140 to PV-143, PV-149; PV-T86, PV-T87, PV-T89 to PV-T91; §4.20 PV-159, PV-T95. */
final class DomainRenewalTest extends TestCase
{
    private const string ALICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ALICE_ID = '11111111111111111111111111111111';
    private const string BOB = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string VIEWER_ID = '33333333333333333333333333333333';
    private const string DOMAIN = 'd0000000000000000000000000000001';
    private const string BOBS_DOMAIN = 'd0000000000000000000000000000002';
    private const string KEY = 'renew-key-0000000001';

    private InMemoryDomainPrivacyStore $domains;
    private InMemoryExtensionSettingsStore $settings;
    private InMemoryBillingStore $billing;
    private InMemoryOrderStore $orders;
    private InMemoryAuditLog $audit;
    private RecordingLock $lock;
    private ScriptedRateLimiter $limiter;
    private MutableClock $clock;
    private InMemoryDomainCostStore $costs;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-14T12:00:00Z'));
        $this->domains = new InMemoryDomainPrivacyStore();
        $this->domains->domain(self::DOMAIN, self::ALICE, 'alice-shop.com', 'domainnameapi');
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2027-03-01T00:00:00Z');
        $this->domains->domain(self::BOBS_DOMAIN, self::BOB, 'bob-shop.com', 'domainnameapi');
        $this->settings = new InMemoryExtensionSettingsStore();
        $this->settings->pricing = new DomainPricingSettings(new Markup(1000), new BasisPoints(1000), new RoundingStep(1), new RoundingStep(5000));
        $this->billing = new InMemoryBillingStore();
        $this->billing->owners = [self::ALICE => self::ALICE_ID];
        $this->billing->members = [self::ALICE => [self::VIEWER_ID => CustomerRole::ReadOnly]];
        $details = BillingDetails::fromInput([
            'full_name' => 'Test Person', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001',
            'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        $this->billing->save(self::ALICE, $details, $details->defaultCurrency(), $this->clock->now());
        $this->orders = new InMemoryOrderStore();
        $this->orders->billing = $this->billing;
        $this->audit = new InMemoryAuditLog();
        $this->lock = new RecordingLock();
        $this->limiter = new ScriptedRateLimiter();
        $this->costs = new InMemoryDomainCostStore();
        // com: register 1,000 and renew 1,100 USD cents at DomainNameAPI, synced this morning.
        ScriptedPriceFeed::saveSplit($this->costs, ['com' => 1000], new \DateTimeImmutable('2026-12-14T02:30:00Z'));
    }

    /** @param list<string>|null $renewable */
    private function renewal(?array $renewable = null): DomainRenewal
    {
        $rates = new InMemoryFxRateStore();
        $rates->record(new ExchangeRates(['USD' => new DecimalRate('1'), 'NGN' => new DecimalRate('1500'), 'EUR' => new DecimalRate('0.9')], 'test', new \DateTimeImmutable()), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-14T01:00:00Z'));
        $quotes = new ExtensionQuotes(['domainnameapi' => 'live', 'go54' => 'live', 'namecheap' => 'live', 'dynadot' => 'live'], $this->costs, $this->settings, $rates, $this->clock, new FixedOrderLevels());

        return new DomainRenewal($this->domains, $quotes, $this->billing, new InMemoryTaxRateStore(), $this->orders, $this->lock, $this->limiter, AuditFixtures::trail($this->audit), $this->clock, '2026-10-01', $renewable ?? ['domainnameapi', 'go54']);
    }

    /** @return array{order_id: string, order_number: string, invoice_number: string, replayed: bool} */
    private function place(string $domain = self::DOMAIN, string $key = self::KEY, string $identity = self::ALICE_ID, bool $terms = true): array
    {
        return $this->renewal()->place($identity, self::ALICE, $domain, $terms, $key, ClientContext::ip('192.0.2.10'));
    }

    private function refusedWith(string $reason, \Closure $call): void
    {
        try {
            $call();
            self::fail('expected ' . $reason);
        } catch (DomainRenewalRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function testTheQuoteIsTheHoldingRegistrarsRenewPriceWithVat(): void
    {
        $quote = $this->renewal()->quote(self::ALICE, self::DOMAIN);

        // Renew cost 1,100 cents + 10 % = 1,210 cents = ₦18,150 (in kobo), VAT 7.5 %.
        self::assertTrue($quote['renewable']);
        self::assertNull($quote['reason']);
        self::assertSame('active', $quote['state']);
        self::assertSame('NGN', $quote['currency']);
        self::assertSame(1_815_000, $quote['price']);
        self::assertSame(0, $quote['grace_fee']);
        self::assertSame(['name' => 'VAT', 'rate_bp' => 750, 'amount' => 136_125], $quote['tax']);
        self::assertSame(1_951_125, $quote['total']);
        self::assertSame('2028-03-01T00:00:00+00:00', $quote['new_expires_at'], 'a year on from the current expiry, not from today');
        self::assertArrayNotHasKey('registrar', $quote, 'CD-5: no registrar or cost in a customer payload');
        self::assertStringNotContainsString('domainnameapi', json_encode($quote, JSON_THROW_ON_ERROR));
    }

    public function testPlacingCreatesOneRenewalLineAtTheHoldingRegistrar(): void
    {
        $placed = $this->place();

        self::assertFalse($placed['replayed']);
        $order = $this->orders->orders[$placed['order_id']];
        self::assertCount(1, $order->lines);
        $line = $order->lines[0];
        self::assertSame('domain_renew', $line->kind());
        self::assertSame(self::DOMAIN, $line->renewsDomainId);
        self::assertSame('alice-shop.com', $line->domain);
        self::assertSame('domainnameapi', $line->registrar);
        self::assertSame(1_815_000, $line->priceMinor);
        self::assertSame(1_815_000, $line->renewalPriceMinor);
        self::assertSame(1100, $line->costMinor, 'the renew cost, not the register cost');
        self::assertSame('Domain renewal: alice-shop.com (1 year)', $line->description());
        self::assertFalse($order->flaggedForReview);
        self::assertSame(['acquire renew:' . self::DOMAIN, 'release renew:' . self::DOMAIN], $this->lock->log);
        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::ORDER_PLACED, $event->type);
        self::assertSame('domain_renew', $event->details['kind']);
        self::assertSame(self::DOMAIN, $event->details['domain_id']);
    }

    public function testTheHoldingRegistrarIsUsedEvenWhenAnotherIsCheaper(): void
    {
        // A cheaper Namecheap price for .com does not move the renewal.
        $this->costs->saveSnapshot('namecheap', ScriptedPriceFeed::list(['com' => 500]), null, new \DateTimeImmutable('2026-12-14T02:30:00Z'));
        $this->renewal()->place(self::ALICE_ID, self::ALICE, self::DOMAIN, true, self::KEY, ClientContext::ip('192.0.2.10'));

        $line = array_values($this->orders->orders)[0]->lines[0];
        self::assertSame('domainnameapi', $line->registrar);
        self::assertSame(1100, $line->costMinor);
    }

    public function testAnotherAccountsDomainIsNotFound(): void
    {
        $this->refusedWith(DomainRenewalRefused::NOT_FOUND, fn () => $this->renewal()->quote(self::ALICE, self::BOBS_DOMAIN));
        $this->refusedWith(DomainRenewalRefused::NOT_FOUND, fn () => $this->place(self::BOBS_DOMAIN));
        $this->refusedWith(DomainRenewalRefused::NOT_FOUND, fn () => $this->place('not-an-id'));
        self::assertSame([], $this->orders->orders);
    }

    public function testAViewerCannotPlaceARenewal(): void
    {
        $this->refusedWith(DomainRenewalRefused::NOT_ALLOWED, fn () => $this->place(identity: self::VIEWER_ID));
        self::assertTrue($this->renewal()->quote(self::ALICE, self::DOMAIN)['renewable'], 'but can read the quote');
    }

    public function testTermsAndKeyAreRequired(): void
    {
        $this->refusedWith(DomainRenewalRefused::TERMS_REQUIRED, fn () => $this->place(terms: false));
        $this->refusedWith(DomainRenewalRefused::KEY_INVALID, fn () => $this->place(key: 'short'));
        self::assertSame([], $this->orders->orders);
    }

    public function testTheSameKeyReplaysAndAnotherDomainWithItIsRefused(): void
    {
        $first = $this->place();
        $again = $this->place();

        self::assertTrue($again['replayed']);
        self::assertSame($first['order_id'], $again['order_id']);
        self::assertCount(1, $this->orders->orders);
        $this->domains->domain('d0000000000000000000000000000003', self::ALICE, 'alice-two.com', 'domainnameapi');
        $this->refusedWith(DomainRenewalRefused::KEY_REUSED, fn () => $this->place('d0000000000000000000000000000003'));
    }

    public function testAnOpenRenewalBlocksASecondOne(): void
    {
        $this->domains->openRenewals[self::DOMAIN] = new OpenRenewal('o1', 'PXO-2026-000001', 'PXI-2026-000001');

        $quote = $this->renewal()->quote(self::ALICE, self::DOMAIN);
        self::assertFalse($quote['renewable']);
        self::assertSame(DomainRenewalRefused::PENDING, $quote['reason']);
        self::assertSame(['order_id' => 'o1', 'order_number' => 'PXO-2026-000001', 'invoice_number' => 'PXI-2026-000001'], $quote['renewal_order']);
        $this->refusedWith(DomainRenewalRefused::PENDING, fn () => $this->place());
        self::assertSame([], $this->orders->orders);
    }

    public function testABusyLockRefusesWithoutPlacing(): void
    {
        $this->lock->held[] = 'renew:' . self::DOMAIN;

        $this->refusedWith(DomainRenewalRefused::BUSY, fn () => $this->place());
        self::assertSame([], $this->orders->orders);
    }

    public function testDuringGraceTheGraceFeeIsAdded(): void
    {
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-12-01T00:00:00Z');
        $this->settings->save(new ExtensionSettings(new TldName('com'), graceDays: 30, graceFeeMinor: 500), 'test', $this->clock->now());

        $quote = $this->renewal()->quote(self::ALICE, self::DOMAIN);
        self::assertSame('grace', $quote['state']);
        self::assertSame('2026-12-31T00:00:00+00:00', $quote['grace_ends_at']);
        self::assertSame(750_000, $quote['grace_fee'], '$5.00 at 1,500');
        self::assertSame(1_815_000 + 750_000, $quote['subtotal']);
        self::assertSame('2027-12-01T00:00:00+00:00', $quote['new_expires_at'], 'grace renewal keeps the old anniversary');

        $placed = $this->place();
        self::assertSame(2_565_000, $this->orders->orders[$placed['order_id']]->lines[0]->priceMinor);
    }

    public function testAfterGraceRenewalIsClosed(): void
    {
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-11-01T00:00:00Z');
        $this->domains->graceDays[self::DOMAIN] = 30;

        $quote = $this->renewal()->quote(self::ALICE, self::DOMAIN);
        self::assertSame('redemption', $quote['state'], 'PV-227: past grace, still restorable by staff');
        self::assertSame('2026-12-31T00:00:00+00:00', $quote['redemption_ends_at']);
        self::assertSame(DomainRenewalRefused::WINDOW_CLOSED, $quote['reason']);
        $this->refusedWith(DomainRenewalRefused::WINDOW_CLOSED, fn () => $this->place());

        $this->domains->redemptionDays[self::DOMAIN] = 5;
        $quote = $this->renewal()->quote(self::ALICE, self::DOMAIN);
        self::assertSame('expired', $quote['state'], 'PV-227: past redemption');
        self::assertSame(DomainRenewalRefused::WINDOW_CLOSED, $quote['reason']);
    }

    /** PV-305: an earlier registrar day moves the window; our date still sets the new expiry. */
    public function testAnEarlierRegistrarExpiryOpensGraceSooner(): void
    {
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-12-20T08:00:00Z');
        $this->domains->registryExpiry[self::DOMAIN] = new \DateTimeImmutable('2026-12-10T00:00:00Z');

        $quote = $this->renewal()->quote(self::ALICE, self::DOMAIN);
        self::assertSame('grace', $quote['state'], 'the registrar says it has already expired');
        self::assertSame('2026-12-10T08:00:00+00:00', $quote['expires_at'], 'the registrar day, at our time of day');
        self::assertSame('2027-12-20T08:00:00+00:00', $quote['new_expires_at']);

        $this->domains->registryExpiry[self::DOMAIN] = new \DateTimeImmutable('2026-12-30T00:00:00Z');
        $quote = $this->renewal()->quote(self::ALICE, self::DOMAIN);
        self::assertSame('2026-12-20T08:00:00+00:00', $quote['expires_at'], 'a later registrar day changes nothing');
    }

    /** THREAT-MODEL-EXISTING-DOMAINS.md ED-14, E-08: a domain we already held is renewed only on a date its registrar has just confirmed. */
    public function testAnExistingDomainIsRenewedOnlyOnAConfirmedDate(): void
    {
        $this->domains->existing[self::DOMAIN] = true;
        $quote = fn (): mixed => $this->renewal()->quote(self::ALICE, self::DOMAIN)['reason'] ?? null;
        $reasons = [$quote()];
        $this->domains->registryExpiry[self::DOMAIN] = new \DateTimeImmutable('2028-03-01T00:00:00Z');
        $reasons[] = $quote();
        $this->domains->registryExpiry[self::DOMAIN] = new \DateTimeImmutable('2027-03-01T00:00:00Z');
        $reasons[] = $quote();
        self::assertSame(['contact_support', 'contact_support', null], $reasons);
    }

    /** PV-306: a domain gone at the registrar is neither renewed nor offered auto-renew until staff look. */
    public function testADomainGoneAtTheRegistrarIsRefusedWithContactSupport(): void
    {
        $this->domains->gone[self::DOMAIN] = true;

        self::assertSame(DomainRenewalRefused::CONTACT_SUPPORT, $this->renewal()->quote(self::ALICE, self::DOMAIN)['reason']);
        $this->refusedWith(DomainRenewalRefused::CONTACT_SUPPORT, fn () => $this->place());
        self::assertFalse($this->renewal()->autoRenewOffered($this->domains->find(self::ALICE, self::DOMAIN) ?? self::fail('domain')));
        self::assertSame([], $this->orders->orders);
    }

    public function testTheTenYearLimit(): void
    {
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2036-06-01T00:00:00Z');

        self::assertSame(DomainRenewalRefused::TERM_LIMIT, $this->renewal()->quote(self::ALICE, self::DOMAIN)['reason']);
        $this->refusedWith(DomainRenewalRefused::TERM_LIMIT, fn () => $this->place());
    }

    public function testARegistrarWithoutARenewCallIsNotSoldOnline(): void
    {
        $quote = $this->renewal([])->quote(self::ALICE, self::DOMAIN);

        self::assertFalse($quote['renewable']);
        self::assertSame(DomainRenewalRefused::UNAVAILABLE, $quote['reason']);
        self::assertArrayNotHasKey('price', $quote);
        $this->refusedWith(DomainRenewalRefused::UNAVAILABLE, fn () => $this->renewal([])->place(self::ALICE_ID, self::ALICE, self::DOMAIN, true, self::KEY, ClientContext::ip('192.0.2.10')));
    }

    public function testAStaleOrMissingCostIsNotSoldOnline(): void
    {
        $this->clock->advance('+73 hours');
        self::assertSame(DomainRenewalRefused::UNAVAILABLE, $this->renewal()->quote(self::ALICE, self::DOMAIN)['reason']);

        $this->domains->domain('d0000000000000000000000000000004', self::ALICE, 'alice.org', 'domainnameapi');
        self::assertSame(DomainRenewalRefused::UNAVAILABLE, $this->renewal()->quote(self::ALICE, 'd0000000000000000000000000000004')['reason']);
    }

    public function testProductionRenewsNowhereUntilAnAdapterShips(): void
    {
        self::assertSame(['domainnameapi', 'namecheap', 'spaceship', 'dynadot', 'go54'], DomainRenewal::renewableIn('production'), 'PV-156, PV-163, PV-185, PV-193, PV-201');
        self::assertContains('domainnameapi', DomainRenewal::renewableIn('staging'));
    }

    public function testTheOrderLimitIsSharedWithCheckout(): void
    {
        $this->limiter->hits['checkout:order:' . hash('sha256', self::ALICE)] = 10;

        try {
            $this->place();
            self::fail('expected the limit');
        } catch (DomainRenewalRefused $e) {
            self::assertSame(DomainRenewalRefused::TOO_MANY, $e->reason);
            self::assertSame(3600, $e->retryAfter);
        }
        self::assertSame([], $this->orders->orders);
    }

    public function testANamecheapDomainIsRenewableOnlyUntilADayBeforeExpiry(): void
    {
        $this->costs->saveSnapshot('namecheap', ScriptedPriceFeed::list(['com' => 1000]), null, new \DateTimeImmutable('2026-12-14T02:30:00Z'));
        $this->domains->domain(self::BOBS_DOMAIN, self::ALICE, 'alice-two.com', 'namecheap');
        $renewal = fn (): DomainRenewal => $this->renewal(['domainnameapi', 'namecheap']);

        $this->domains->expiry[self::BOBS_DOMAIN] = new \DateTimeImmutable('2026-12-15T12:00:01Z');
        self::assertTrue($renewal()->quote(self::ALICE, self::BOBS_DOMAIN)['renewable'], 'a day and a second before expiry');

        $this->domains->expiry[self::BOBS_DOMAIN] = new \DateTimeImmutable('2026-12-15T12:00:00Z');
        $quote = $renewal()->quote(self::ALICE, self::BOBS_DOMAIN);
        self::assertSame([false, DomainRenewalRefused::UNAVAILABLE, 'expiring'], [$quote['renewable'], $quote['reason'], $quote['state']], 'PV-159');

        $this->domains->expiry[self::BOBS_DOMAIN] = new \DateTimeImmutable('2026-12-10T00:00:00Z');
        self::assertSame(DomainRenewalRefused::UNAVAILABLE, $renewal()->quote(self::ALICE, self::BOBS_DOMAIN)['reason'], 'no Namecheap renewal in grace');
        $this->refusedWith(DomainRenewalRefused::UNAVAILABLE, fn () => $renewal()->place(self::ALICE_ID, self::ALICE, self::BOBS_DOMAIN, true, self::KEY, ClientContext::ip('192.0.2.10')));

        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-12-10T00:00:00Z');
        self::assertNull($renewal()->quote(self::ALICE, self::DOMAIN)['reason'], 'DomainNameAPI still renews in grace');
    }

    public function testADynadotDomainIsRenewableOnlyUntilADayBeforeExpiry(): void
    {
        $this->costs->saveSnapshot('dynadot', ScriptedPriceFeed::list(['com' => 1000]), null, new \DateTimeImmutable('2026-12-14T02:30:00Z'));
        $this->domains->domain(self::BOBS_DOMAIN, self::ALICE, 'alice-two.com', 'dynadot');
        $renewal = fn (): DomainRenewal => $this->renewal(['domainnameapi', 'dynadot']);

        $this->domains->expiry[self::BOBS_DOMAIN] = new \DateTimeImmutable('2026-12-15T12:00:01Z');
        self::assertTrue($renewal()->quote(self::ALICE, self::BOBS_DOMAIN)['renewable'], 'a day and a second before expiry');

        $this->domains->expiry[self::BOBS_DOMAIN] = new \DateTimeImmutable('2026-12-15T12:00:00Z');
        $quote = $renewal()->quote(self::ALICE, self::BOBS_DOMAIN);
        self::assertSame([false, DomainRenewalRefused::UNAVAILABLE, 'expiring'], [$quote['renewable'], $quote['reason'], $quote['state']], 'PV-192');

        $this->domains->expiry[self::BOBS_DOMAIN] = new \DateTimeImmutable('2026-12-10T00:00:00Z');
        self::assertSame(DomainRenewalRefused::UNAVAILABLE, $renewal()->quote(self::ALICE, self::BOBS_DOMAIN)['reason'], 'no Dynadot renewal in grace');
    }

    public function testAGo54DomainIsRenewableOnlyUntilADayBeforeExpiry(): void
    {
        $this->costs->saveSnapshot('go54', ScriptedPriceFeed::list(['com' => 1000]), null, new \DateTimeImmutable('2026-12-14T02:30:00Z'));
        $this->domains->domain(self::BOBS_DOMAIN, self::ALICE, 'alice-two.com', 'go54');
        $renewal = fn (): DomainRenewal => $this->renewal(['domainnameapi', 'go54']);

        $this->domains->expiry[self::BOBS_DOMAIN] = new \DateTimeImmutable('2026-12-15T12:00:01Z');
        self::assertTrue($renewal()->quote(self::ALICE, self::BOBS_DOMAIN)['renewable'], 'a day and a second before expiry');

        $this->domains->expiry[self::BOBS_DOMAIN] = new \DateTimeImmutable('2026-12-15T12:00:00Z');
        $quote = $renewal()->quote(self::ALICE, self::BOBS_DOMAIN);
        self::assertSame([false, DomainRenewalRefused::UNAVAILABLE, 'expiring'], [$quote['renewable'], $quote['reason'], $quote['state']], 'PV-200');
    }
}
