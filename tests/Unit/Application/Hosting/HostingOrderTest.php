<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Hosting;

use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Cart\DomainCart;
use PaxofiCloud\Application\Checkout\Checkout;
use PaxofiCloud\Application\Checkout\CheckoutRefused;
use PaxofiCloud\Application\Contracts\HostingDomainProofReader;
use PaxofiCloud\Application\Domains\RegistrarCheck;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Hosting\HostingCart;
use PaxofiCloud\Application\Hosting\HostingCheckout;
use PaxofiCloud\Application\Hosting\HostingDomainProof;
use PaxofiCloud\Application\Hosting\HostingDomainProofWorker;
use PaxofiCloud\Application\Hosting\HostingDomains;
use PaxofiCloud\Application\Hosting\HostingOffers;
use PaxofiCloud\Application\Hosting\HostingSales;
use PaxofiCloud\Application\Hosting\HostingOrderRefused;
use PaxofiCloud\Application\Hosting\HostingPlanDraft;
use PaxofiCloud\Domain\Catalogue\PlanState;
use PaxofiCloud\Domain\Hosting\DomainSource;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Pricing\DecimalRate;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\ExchangeRates;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Integration\Hosting\Simulated\SimulatedDomainProofs;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryHostingSalesStore;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryBillingStore;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryExtensionSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\InMemoryHostingDomains;
use PaxofiCloud\Tests\Support\InMemoryHostingPlans;
use PaxofiCloud\Tests\Support\InMemoryHostingServers;
use PaxofiCloud\Tests\Support\InMemoryOrderStore;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\InMemoryTaxRateStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedPriceFeed;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Ordering a hosting plan with a domain (THREAT-MODEL-HOSTING.md HO-7 to HO-9, HO-27 to HO-30; H-05, H-07, H-16, H-17). */
final class HostingOrderTest extends TestCase
{
    private const string ALICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ALICE_ID = '11111111111111111111111111111111';
    private const string KEY = 'order-key-0000000001';

    private InMemoryRedis $redis;
    private InMemoryHostingPlans $plans;
    private InMemoryHostingServers $servers;
    private InMemoryHostingDomains $domains;
    private InMemoryBillingStore $billing;
    private InMemoryOrderStore $orders;
    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    private MutableClock $clock;
    private InMemoryHostingSalesStore $sales;

    protected function setUp(): void
    {
        $this->redis = new InMemoryRedis();
        $this->limiter = new ScriptedRateLimiter();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-26T12:00:00Z'));
        $this->plans = new InMemoryHostingPlans();
        $this->servers = new InMemoryHostingServers();
        $this->domains = new InMemoryHostingDomains();
        $this->billing = new InMemoryBillingStore();
        $this->billing->owners = [self::ALICE => self::ALICE_ID];
        $details = BillingDetails::fromInput([
            'full_name' => 'Test Person', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001', 'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        $this->billing->save(self::ALICE, $details, $details->defaultCurrency(), $this->clock->now());
        $this->orders = new InMemoryOrderStore();
        $this->audit = new InMemoryAuditLog();
        $server = str_repeat('5', 32);
        $this->servers->add(new HostingServer($server, 'Web 1', 'web1.hosting.test', ServerState::Open, 200, 80), 'staff', $this->clock->now());
        $this->servers->recordReading($server, new ServerReading(0, 10, ['paxofi_starter']), $this->clock->now());
        $id = $this->plans->create('starter', self::draft(2_000_000), $this->clock->now()->modify('-1 day'));
        $this->plans->move($id, $this->plans->plans[$id]->version, PlanState::Active, $this->clock->now());
        $this->domains->owned = [self::ALICE => ['mine-test.com']];
        $this->sales = new InMemoryHostingSalesStore('on');
    }

    private static function draft(int $firstNaira): HostingPlanDraft
    {
        $draft = HostingPlanDraft::fromInput(['name' => 'Starter', 'description' => 'One website', 'package' => 'paxofi_starter', 'cycles' => [
            ['cycle' => 'annual', 'ngn_first_minor' => $firstNaira, 'ngn_renewal_minor' => 2_500_000, 'usd_first_minor' => 2000, 'usd_renewal_minor' => 2500, 'cost_minor' => 900, 'cost_currency' => 'USD'],
        ]]);
        self::assertNotNull($draft);

        return $draft;
    }

    private function quotes(): ExtensionQuotes
    {
        $costs = new InMemoryDomainCostStore();
        ScriptedPriceFeed::saveSplit($costs, ['com' => 1000, 'com.ng' => 900], new \DateTimeImmutable('2026-12-26T02:30:00Z'));
        $rates = new InMemoryFxRateStore();
        $rates->record(new ExchangeRates(['USD' => new DecimalRate('1'), 'NGN' => new DecimalRate('1500'), 'EUR' => new DecimalRate('0.9')], 'test', new \DateTimeImmutable('2026-12-26T01:00:00Z')), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-26T01:00:00Z'));
        $settings = new InMemoryExtensionSettingsStore();
        $settings->pricing = new DomainPricingSettings(new Markup(1000), new BasisPoints(1000), new RoundingStep(1), new RoundingStep(5000));

        return new ExtensionQuotes(['domainnameapi' => 'live', 'go54' => 'live'], $costs, $settings, $rates, $this->clock, new FixedOrderLevels());
    }

    private function offers(): HostingOffers
    {
        return new HostingOffers($this->plans, $this->servers, $this->clock, new HostingSales($this->sales));
    }

    private function hostingDomains(): HostingDomains
    {
        return new HostingDomains($this->domains, $this->quotes(), $this->limiter, $this->clock, ['paxofi.com', 'hosting.test']);
    }

    private function cart(): HostingCart
    {
        return new HostingCart($this->redis, $this->offers(), $this->hostingDomains(), $this->limiter);
    }

    private function domainCart(): DomainCart
    {
        return new DomainCart($this->redis, $this->quotes(), $this->limiter);
    }

    private function checkout(): Checkout
    {
        $quotes = $this->quotes();

        return new Checkout($this->domainCart(), $quotes, new RegistrarCheck($quotes, $this->redis, $this->limiter), $this->billing, new InMemoryTaxRateStore(), $this->orders, $this->redis, $this->limiter, AuditFixtures::trail($this->audit), $this->clock, '2026-12-26', new HostingCheckout($this->cart(), $this->offers(), $this->hostingDomains()));
    }

    private function place(string $review, bool $consent = false): string
    {
        return $this->checkout()->place(self::ALICE_ID, self::ALICE, $review, true, false, self::KEY, AuditFixtures::client(), contactConsent: $consent)['order_id'];
    }

    /** @param callable(): mixed $call */
    private static function reason(callable $call): string
    {
        try {
            $call();
        } catch (HostingOrderRefused | CheckoutRefused $e) {
            return $e->reason;
        }

        return 'accepted';
    }

    public function testAPlanForAnOwnedDomainIsOrderedAloneWithoutARegistrarOrContactConsent(): void
    {
        $this->cart()->add(self::ALICE, 'starter', 'annual', 'Mine-Test.com', DomainSource::Account, []);
        $id = $this->checkout()->startReview(self::ALICE, 'NG');
        $review = $this->checkout()->review(self::ALICE, $id);

        self::assertSame(['ready', false, []], [$review['status'], $review['blocked'], $review['lines']]);
        // ₦20,000.00 and 7.5% VAT; it renews at ₦25,000.00 (CMP-010).
        self::assertSame([['domain' => 'mine-test.com', 'plan' => 'Starter', 'cycle' => 'annual', 'source' => 'account', 'problem' => null, 'price' => 2_000_000, 'tax' => 150_000, 'renewal_price' => 2_500_000]], $review['hosting']);
        self::assertSame(2_150_000, $review['total']);
        self::assertStringNotContainsString('paxofi_starter', json_encode($review, JSON_THROW_ON_ERROR), 'CD-5');

        $line = $this->orders->orders[$this->place($id)]->lines[0];
        self::assertSame(['hosting_create', 0, null, null, 900, 'USD'], [$line->kind(), $line->years(), $line->registrar, $line->fxSetId, $line->costMinor, $line->costCurrency]);
        self::assertSame('Web hosting: Starter for mine-test.com (1 year)', $line->description());
        self::assertSame(['paxofi_starter', DomainSource::Account], [$line->hosting?->package, $line->hosting?->source]);
        self::assertSame([], $this->cart()->rows(self::ALICE), 'the cart is empty');
        self::assertFalse($this->audit->events[0]->details['contact_consent'] ?? null, 'no contact details leave us for hosting alone');
    }

    public function testAPlanGoesWithADomainInTheSameCart(): void
    {
        self::assertSame('domain_not_in_cart', self::reason(fn () => $this->cart()->add(self::ALICE, 'starter', 'annual', 'new-test.com', DomainSource::Cart, [])));
        $this->domainCart()->addDomain(self::ALICE, 'new-test.com');
        $this->cart()->add(self::ALICE, 'starter', 'annual', 'new-test.com', DomainSource::Cart, ['new-test.com']);
        self::assertSame('domain_not_in_cart', $this->cart()->view(self::ALICE, [])[0]['problem'], 'the domain was taken out of the cart');

        $id = $this->checkout()->startReview(self::ALICE, 'NG');
        $job = (string) $this->redis->popRight(RegistrarCheck::QUEUE);
        $this->redis->setEx(RegistrarCheck::resultKey($job), 60, json_encode([['domain' => 'new-test.com', 'status' => 'available', 'premium' => false, 'register' => null]], JSON_THROW_ON_ERROR));
        self::assertSame('contact_consent_required', self::reason(fn () => $this->place($id)), 'PV-383 still holds with a domain in the order');
        $order = $this->orders->orders[$this->place($id, true)];
        self::assertSame(['domain_register', 'hosting_create'], array_map(static fn ($l): string => $l->kind(), $order->lines));
        self::assertSame([], $this->domainCart()->domains(self::ALICE));
    }

    #[DataProvider('refusals')]
    public function testARefusedPlanOrDomain(string $expected, string $plan, string $cycle, mixed $domain, DomainSource $source): void
    {
        $this->domains->hosted = ['mine-test.com'];
        self::assertSame($expected, self::reason(fn () => $this->cart()->add(self::ALICE, $plan, $cycle, $domain, $source, [])));
        self::assertSame([], $this->cart()->rows(self::ALICE));
    }

    /** @return iterable<string, array{string, string, string, mixed, DomainSource}> */
    public static function refusals(): iterable
    {
        yield 'unknown plan' => ['plan_not_for_sale', 'other', 'annual', 'mine-test.com', DomainSource::Account];
        yield 'period not sold' => ['plan_not_for_sale', 'starter', 'monthly', 'mine-test.com', DomainSource::Account];
        yield 'already hosted' => ['already_hosted', 'starter', 'annual', 'mine-test.com', DomainSource::Account];
        yield 'not theirs' => ['domain_not_yours', 'starter', 'annual', 'other-test.com', DomainSource::Account];
        yield 'not proven' => ['domain_unproven', 'starter', 'annual', 'other-test.com', DomainSource::Outside];
        yield 'public extension' => ['domain_not_allowed', 'starter', 'annual', 'com.ng', DomainSource::Outside];
        yield 'our own name' => ['domain_not_allowed', 'starter', 'annual', 'paxofi.com', DomainSource::Outside];
        yield 'under our own name' => ['domain_not_allowed', 'starter', 'annual', 'web1.hosting.test', DomainSource::Outside];
        yield 'an address' => ['invalid_domain', 'starter', 'annual', '192.0.2.10', DomainSource::Outside];
        yield 'a line break' => ['invalid_domain', 'starter', 'annual', "a.com\nb.com", DomainSource::Outside];
        yield 'no text' => ['invalid_domain', 'starter', 'annual', ['a.com'], DomainSource::Outside];
    }

    public function testNothingIsSoldWhereHostingIsClosedOrNoServerCanTakeIt(): void
    {
        $this->cart()->add(self::ALICE, 'starter', 'annual', 'mine-test.com', DomainSource::Account, []);
        $this->sales->level = 'off';
        self::assertSame([], $this->offers()->forSaleTo(self::ALICE));
        self::assertCount(1, $this->offers()->all(), 'HO-93: customers with hosting can still change plan');
        self::assertSame('hosting_unavailable', self::reason(fn () => $this->cart()->add(self::ALICE, 'starter', 'annual', 'mine-test.com', DomainSource::Account, [])));
        $id = $this->checkout()->startReview(self::ALICE, 'NG');
        self::assertSame('review_blocked', self::reason(fn () => $this->place($id)), 'a cart from before is not ordered either');

        $this->sales->level = 'on';
        $this->servers->move(str_repeat('5', 32), ServerState::Open, ServerState::Draining, 'staff', $this->clock->now());
        self::assertSame([], $this->offers()->all(), 'no server takes new accounts');
    }

    /** HO-93, HO-94: on test, only the named accounts buy; the setting is read again when the order is placed. */
    public function testOnTestOnlyTheNamedAccountsBuy(): void
    {
        $bob = str_repeat('b', 32);
        $this->domains->owned[$bob] = ['bob-test.com'];
        $this->sales->level = 'test';
        $this->sales->listed = [self::ALICE => $this->clock->now()];

        self::assertSame([], $this->offers()->forSaleTo($bob));
        self::assertSame('hosting_unavailable', self::reason(fn () => $this->cart()->add($bob, 'starter', 'annual', 'bob-test.com', DomainSource::Account, [])));

        $this->cart()->add(self::ALICE, 'starter', 'annual', 'mine-test.com', DomainSource::Account, []);
        $id = $this->checkout()->startReview(self::ALICE, 'NG');
        $this->sales->listed = [];
        self::assertSame('price_changed', self::reason(fn () => $this->place($id)), 'taken off the list between the review and the order');
        self::assertSame([], $this->orders->orders);

        $this->sales->listed = [self::ALICE => $this->clock->now()];
        $this->place($this->checkout()->startReview(self::ALICE, 'NG'));
        self::assertCount(1, $this->orders->orders);
    }

    public function testASettingThatIsMissingUnknownOrUnreadableIsOff(): void
    {
        foreach ([null, 'backup', 'paused', 'sometimes'] as $level) {
            $this->sales->level = $level;
            self::assertFalse($this->offers()->openTo(self::ALICE), (string) $level);
        }
        $this->sales->level = 'on';
        self::assertTrue($this->offers()->openTo(self::ALICE));
        $this->sales->fail = true;
        self::assertFalse($this->offers()->openTo(self::ALICE));
    }

    public function testAChangedPriceARetiredPlanAndALostDomainStopTheOrder(): void
    {
        $this->cart()->add(self::ALICE, 'starter', 'annual', 'mine-test.com', DomainSource::Account, []);
        $id = $this->checkout()->startReview(self::ALICE, 'NG');
        $plan = array_key_first($this->plans->plans);
        self::assertIsString($plan);

        $this->domains->owned = [];
        $reasons = ['domain transferred away' => self::reason(fn () => $this->place($id))];
        $this->domains->owned = [self::ALICE => ['mine-test.com']];
        $this->plans->change($plan, $this->plans->plans[$plan]->version, self::draft(1_900_000), $this->clock->now()->modify('-1 hour'));
        $reasons['another price'] = self::reason(fn () => $this->place($id));
        $this->plans->change($plan, $this->plans->plans[$plan]->version, self::draft(2_000_000), $this->clock->now()->modify('-1 hour'));
        $this->plans->move($plan, $this->plans->plans[$plan]->version, PlanState::Retired, $this->clock->now());
        $reasons['plan retired'] = self::reason(fn () => $this->place($id));
        self::assertSame(['domain transferred away' => 'price_changed', 'another price' => 'price_changed', 'plan retired' => 'price_changed'], $reasons);
        self::assertSame([], $this->orders->orders);
    }

    public function testADomainHeldElsewhereNeedsAFreshProof(): void
    {
        $proof = $this->hostingDomains()->prove(self::ALICE, 'other-test.com', false);
        self::assertSame(['TXT', '_paxoficloud.other-test.com', 'waiting'], [$proof['record']['type'], $proof['record']['name'], $proof['state']]);
        self::assertMatchesRegularExpression('/^paxoficloud-verify=[0-9a-f]{32}$/', $proof['record']['value']);
        self::assertSame($proof['record'], $this->hostingDomains()->prove(self::ALICE, 'other-test.com', true)['record'], 'the value stays the same');

        $reader = new class () implements HostingDomainProofReader {
            public ?bool $answer = false;
            /** @var list<array{string, string}> */
            public array $asked = [];

            public function shows(string $recordName, string $value): ?bool
            {
                $this->asked[] = [$recordName, $value];

                return $this->answer;
            }
        };
        $worker = new HostingDomainProofWorker($this->domains, $reader, $this->clock);
        $check = function (?bool $answer) use ($reader, $worker): string {
            $reader->answer = $answer;
            $this->hostingDomains()->prove(self::ALICE, 'other-test.com', true);
            self::assertSame(1, $worker->runOnce());

            return $this->hostingDomains()->proof(self::ALICE, 'other-test.com')['state'] ?? '';
        };
        self::assertSame('record_missing', $check(false));
        self::assertSame([[$proof['record']['name'], $proof['record']['value']]], $reader->asked);
        self::assertSame('domain_unproven', self::reason(fn () => $this->cart()->add(self::ALICE, 'starter', 'annual', 'other-test.com', DomainSource::Outside, [])));
        self::assertSame('verified', $check(true));
        self::assertSame(0, $worker->runOnce(), 'read only when asked');
        $this->cart()->add(self::ALICE, 'starter', 'annual', 'other-test.com', DomainSource::Outside, []);
        self::assertNull($this->hostingDomains()->proof('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'other-test.com'), 'a proof belongs to one account');
        self::assertSame('verified', $check(null), 'a resolver that does not answer changes nothing');

        $id = $this->checkout()->startReview(self::ALICE, 'NG');
        $this->clock->advance('+' . HostingDomainProof::VALID_SECONDS . ' seconds');
        self::assertSame('no_answer', $this->hostingDomains()->proof(self::ALICE, 'other-test.com')['state'] ?? '');
        self::assertSame('domain_unproven', $this->cart()->view(self::ALICE, [])[0]['problem']);
        self::assertNotSame('accepted', self::reason(fn () => $this->place($id)), 'a stale proof is refused at placement');
    }

    public function testChecksAreLimitedPerAccount(): void
    {
        for ($i = 0; $i < HostingDomains::CHECKS_PER_HOUR; ++$i) {
            $this->hostingDomains()->prove(self::ALICE, 'other-test.com', true);
        }
        self::assertSame('too_many_requests', self::reason(fn () => $this->hostingDomains()->prove(self::ALICE, 'other-test.com', true)));
        self::assertCount(1, $this->domains->proofs);
    }

    public function testTheCartKeepsOnePlanPerDomainAndAFewAtMost(): void
    {
        $names = array_map(static fn (int $i): string => "mine{$i}-test.com", range(1, HostingCart::MAX_LINES + 1));
        $this->domains->owned = [self::ALICE => $names];
        $this->cart()->add(self::ALICE, 'starter', 'annual', $names[0], DomainSource::Account, []);
        foreach (array_slice($names, 0, HostingCart::MAX_LINES) as $name) {
            $this->cart()->add(self::ALICE, 'starter', 'annual', $name, DomainSource::Account, []);
        }
        self::assertCount(HostingCart::MAX_LINES, $this->cart()->rows(self::ALICE));
        self::assertSame('cart_full', self::reason(fn () => $this->cart()->add(self::ALICE, 'starter', 'annual', end($names), DomainSource::Account, [])));
        self::assertFalse($this->cart()->remove(self::ALICE, 'nope'));
        self::assertTrue($this->cart()->remove(self::ALICE, $this->cart()->rows(self::ALICE)[0]['id']));

        $this->redis->setEx(HostingCart::key(self::ALICE), 60, '[{"id":"x"},7,{"id":"0123456789abcdef","plan":"starter","cycle":"annual","domain":"a.com","source":"bogus"}]');
        self::assertSame([], $this->cart()->rows(self::ALICE), 'malformed lines are dropped');
    }

    public function testTheSimulatedProofIsNeverUsedInProduction(): void
    {
        $real = new class () implements HostingDomainProofReader {
            public function shows(string $recordName, string $value): ?bool
            {
                return null;
            }
        };
        $staging = new SimulatedDomainProofs('staging', $real);
        self::assertTrue($staging->shows(HostingDomainProof::recordName('simulate-verified-shop.com'), 'x'));
        self::assertNull($staging->shows(HostingDomainProof::recordName('shop.com'), 'x'));
        $this->expectException(\LogicException::class);
        new SimulatedDomainProofs('production', $real);
    }
}
