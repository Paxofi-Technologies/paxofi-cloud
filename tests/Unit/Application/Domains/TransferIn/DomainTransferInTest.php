<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\TransferIn;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Domains\TransferIn\DomainTransferIn;
use PaxofiCloud\Application\Domains\TransferIn\DomainTransferInRefused;
use PaxofiCloud\Application\Domains\TransferIn\TransferInView;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Domain\Identity\CustomerRole;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\DecimalRate;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\ExchangeRates;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldCostList;
use PaxofiCloud\Domain\Registrar\TldName;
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
use PaxofiCloud\Tests\Support\InMemoryTaxRateStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md §4.32: PV-258 to PV-264, PV-268, PV-270, PV-271; PV-T128, PV-T132. */
final class DomainTransferInTest extends TestCase
{
    private const string ALICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ALICE_ID = '11111111111111111111111111111111';
    private const string BOB = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string TECH_ID = '33333333333333333333333333333333';
    private const string KEY = 'transfer-key-0000001';
    private const string CODE = 'Xy9#mK2$pQ';

    private InMemoryDomainTransfersIn $transfers;
    private InMemoryExtensionSettingsStore $settings;
    private InMemoryBillingStore $billing;
    private InMemoryOrderStore $orders;
    private InMemoryAuditLog $audit;
    private RecordingLock $lock;
    private ScriptedRateLimiter $limiter;
    private MutableClock $clock;
    private InMemoryDomainCostStore $costs;
    private FakeTransferCodes $codes;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-20T12:00:00Z'));
        $this->transfers = new InMemoryDomainTransfersIn();
        $this->settings = new InMemoryExtensionSettingsStore();
        $this->settings->pricing = new DomainPricingSettings(new Markup(1000), new BasisPoints(1000), new RoundingStep(1), new RoundingStep(5000));
        $this->billing = new InMemoryBillingStore();
        $this->billing->owners = [self::ALICE => self::ALICE_ID];
        $this->billing->members = [self::ALICE => [self::TECH_ID => CustomerRole::Technical]];
        $this->saveBilling('100001');
        $this->orders = new InMemoryOrderStore();
        $this->orders->billing = $this->billing;
        $this->audit = new InMemoryAuditLog();
        $this->lock = new RecordingLock();
        $this->limiter = new ScriptedRateLimiter();
        $this->costs = new InMemoryDomainCostStore();
        $this->codes = new FakeTransferCodes();
        // com: register $9.00, renew $10.00, transfer $8.00 at DomainNameAPI; io has no transfer cost.
        $this->costs->saveSnapshot('domainnameapi', new TldCostList([
            new TldCost(new TldName('com'), CostAmount::ofMinor(CostCurrency::USD, 900), CostAmount::ofMinor(CostCurrency::USD, 1000), CostAmount::ofMinor(CostCurrency::USD, 800), null, 1, 10, 'active'),
            new TldCost(new TldName('io'), CostAmount::ofMinor(CostCurrency::USD, 3000), CostAmount::ofMinor(CostCurrency::USD, 3000), null, null, 1, 10, 'active'),
        ], [], 'live'), null, new \DateTimeImmutable('2026-12-20T02:30:00Z'));
        $this->costs->saveSnapshot('go54', new TldCostList([
            new TldCost(new TldName('com.ng'), CostAmount::ofMinor(CostCurrency::NGN, 150_000), CostAmount::ofMinor(CostCurrency::NGN, 150_000), CostAmount::ofMinor(CostCurrency::NGN, 150_000), null, 1, 10, 'active'),
        ], [], 'live'), null, new \DateTimeImmutable('2026-12-20T02:30:00Z'));
    }

    private function saveBilling(string $postcode): void
    {
        $details = BillingDetails::fromInput([
            'full_name' => 'Test Person', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => $postcode,
            'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        $this->billing->save(self::ALICE, $details, $details->defaultCurrency(), $this->clock->now());
    }

    /** @param list<string>|null $transferable */
    private function service(?array $transferable = null, bool $sealer = true): DomainTransferIn
    {
        $rates = new InMemoryFxRateStore();
        $rates->record(new ExchangeRates(['USD' => new DecimalRate('1'), 'NGN' => new DecimalRate('1500'), 'EUR' => new DecimalRate('0.9')], 'test', new \DateTimeImmutable()), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-20T01:00:00Z'));
        $quotes = new ExtensionQuotes(['domainnameapi' => 'live', 'go54' => 'live'], $this->costs, $this->settings, $rates, $this->clock, new FixedOrderLevels());

        return new DomainTransferIn($this->transfers, $quotes, $this->billing, new InMemoryTaxRateStore(), $this->orders, $this->lock, $this->limiter, AuditFixtures::trail($this->audit), $this->clock, '2026-10-01', $transferable ?? ['domainnameapi', 'go54'], $sealer ? $this->codes : null);
    }

    /** @return array{order_id: string, order_number: string, invoice_number: string, replayed: bool} */
    private function place(string $domain = 'alice-shop.com', string $code = self::CODE, WhoisPrivacy $privacy = WhoisPrivacy::Private, bool $consent = false, bool $terms = true, string $key = self::KEY, string $identity = self::ALICE_ID, ?DomainTransferIn $service = null, bool $contactConsent = true): array
    {
        return ($service ?? $this->service())->place($identity, self::ALICE, $domain, $code, $privacy, $consent, $terms, $key, ClientContext::ip('192.0.2.10'), $contactConsent);
    }

    private function refusedWith(string $reason, \Closure $call): void
    {
        try {
            $call();
            self::fail('expected ' . $reason);
        } catch (DomainTransferInRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    public function testTheQuoteIsTheTransferPriceWithVatAndNoRegistrarOrCost(): void
    {
        $quote = $this->service()->quote(self::ALICE, ' Alice-Shop.COM ');

        // Transfer cost 800 cents + 10 % = 880 cents = ₦13,200 (in kobo), VAT 7.5 %.
        self::assertSame('alice-shop.com', $quote['domain']);
        self::assertTrue($quote['transferable']);
        self::assertNull($quote['reason']);
        self::assertSame(1, $quote['years']);
        self::assertSame(1_320_000, $quote['price']);
        self::assertSame(['name' => 'VAT', 'rate_bp' => 750, 'amount' => 99_000], $quote['tax']);
        self::assertSame(1_419_000, $quote['total']);
        self::assertSame(1_650_000, $quote['renewal_price'], 'renew $10.00 + 10 %');
        self::assertSame(['offered' => true, 'by_registry' => false], $quote['privacy']);
        self::assertStringNotContainsString('domainnameapi', json_encode($quote, JSON_THROW_ON_ERROR), 'CD-5');
    }

    public function testPlacingCreatesOneTransferLineWithTheCodeSealedNeverInTheClear(): void
    {
        $placed = $this->place();

        self::assertFalse($placed['replayed']);
        $order = $this->orders->orders[$placed['order_id']];
        self::assertTrue($order->flaggedForReview, 'PV-287: held for a staff check once paid');
        self::assertCount(1, $order->lines);
        $line = $order->lines[0];
        self::assertSame('domain_transfer_in', $line->kind());
        self::assertSame('Domain transfer: alice-shop.com (includes 1 year)', $line->description());
        self::assertSame(['alice-shop.com', 1_320_000, 99_000, 1_650_000, 'domainnameapi', 800, 'USD'], [$line->domain, $line->priceMinor, $line->taxMinor, $line->renewalPriceMinor, $line->registrar, $line->costMinor, $line->costCurrency]);
        self::assertSame(WhoisPrivacy::Private, $line->privacy);
        self::assertNotNull($line->sealedAuthCode);
        self::assertStringNotContainsString(self::CODE, $line->sealedAuthCode, 'PV-261');
        self::assertSame(self::CODE, $this->codes->open($line->sealedAuthCode, 'alice-shop.com'));
        self::assertStringNotContainsString(self::CODE, $order->requestHash);
        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::ORDER_PLACED, $event->type);
        self::assertSame('domain_transfer_in', $event->details['kind']);
        self::assertTrue($event->details['flagged']);
        $details = json_encode($event->details, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('alice-shop.com', $details, 'PV-271');
        self::assertStringNotContainsString(self::CODE, $details);
        $name = 'transfer-in:' . substr(hash('sha256', 'alice-shop.com'), 0, 48);
        self::assertSame(['acquire ' . $name, 'release ' . $name], $this->lock->log);
    }

    public function testTheSameKeyReplaysAndAnotherDomainWithItIsRefused(): void
    {
        $first = $this->place();
        $again = $this->place(code: 'Different99');

        self::assertTrue($again['replayed']);
        self::assertSame($first['order_id'], $again['order_id']);
        self::assertCount(1, $this->orders->orders);
        $this->refusedWith(DomainTransferInRefused::KEY_REUSED, fn () => $this->place(domain: 'other-shop.com'));
    }

    public function testPublicContactDetailsNeedConsentAndPrivacyIsCarried(): void
    {
        $this->refusedWith(DomainTransferInRefused::CONSENT_REQUIRED, fn () => $this->place(privacy: WhoisPrivacy::Public));

        $placed = $this->place(privacy: WhoisPrivacy::Public, consent: true);
        $line = $this->orders->orders[$placed['order_id']]->lines[0];
        self::assertSame(WhoisPrivacy::Public, $line->privacy);
        self::assertEquals($this->clock->now(), $line->publicConsentAt);
    }

    public function testNigerianNamesArePrivateByTheRegistry(): void
    {
        $quote = $this->service()->quote(self::ALICE, 'alice.com.ng');
        self::assertTrue($quote['transferable']);
        self::assertSame(['offered' => true, 'by_registry' => true], $quote['privacy']);

        $this->refusedWith(DomainTransferInRefused::CHOICE_INVALID, fn () => $this->place(domain: 'alice.com.ng', privacy: WhoisPrivacy::Public, consent: true));
        $placed = $this->place(domain: 'alice.com.ng', key: 'transfer-key-0000002');
        self::assertSame('go54', $this->orders->orders[$placed['order_id']]->lines[0]->registrar, 'GO-13');
    }

    public function testNamesWeCannotTakeAreRefusedAlike(): void
    {
        $this->transfers->holders['bobs-shop.com'] = self::BOB;
        $this->transfers->holders['alice-old.com'] = self::ALICE;
        $this->transfers->open[] = 'pending-shop.com';

        $quote = $this->service()->quote(self::ALICE, 'bobs-shop.com');
        self::assertSame([false, DomainTransferInRefused::UNAVAILABLE], [$quote['transferable'], $quote['reason']], 'PV-T132: no other customer holding is confirmed');
        self::assertSame(DomainTransferInRefused::UNAVAILABLE, $this->service()->quote(self::ALICE, 'alice.io')['reason'], 'no transfer cost');
        self::assertSame(DomainTransferInRefused::ALREADY_WITH_US, $this->service()->quote(self::ALICE, 'alice-old.com')['reason']);
        self::assertSame(DomainTransferInRefused::PENDING, $this->service()->quote(self::ALICE, 'pending-shop.com')['reason']);

        $this->refusedWith(DomainTransferInRefused::UNAVAILABLE, fn () => $this->place(domain: 'bobs-shop.com'));
        $this->refusedWith(DomainTransferInRefused::PENDING, fn () => $this->place(domain: 'pending-shop.com'));
        self::assertSame([], $this->orders->orders);
    }

    public function testProductionSellsNoTransfersUntilARegistrarCallShips(): void
    {
        self::assertSame([], DomainTransferIn::transferableIn('production'), 'PV-268, R-47');
        self::assertContains('domainnameapi', DomainTransferIn::transferableIn('staging'));

        $service = $this->service(DomainTransferIn::transferableIn('production'));
        self::assertSame(DomainTransferInRefused::UNAVAILABLE, $service->quote(self::ALICE, 'alice-shop.com')['reason']);
        $this->refusedWith(DomainTransferInRefused::UNAVAILABLE, fn () => $this->place(service: $service));
    }

    public function testWithoutTheIntakeKeyNothingIsSold(): void
    {
        $service = $this->service(sealer: false);

        self::assertFalse($service->quote(self::ALICE, 'alice-shop.com')['transferable']);
        $this->refusedWith(DomainTransferInRefused::UNAVAILABLE, fn () => $this->place(service: $service));
    }

    public function testInputIsChecked(): void
    {
        foreach (['', 'nodot', 'bad_name.com', '-x.com', str_repeat('a', 64) . '.com'] as $name) {
            $this->refusedWith(DomainTransferInRefused::INVALID, fn () => $this->place(domain: $name));
        }
        foreach (['short', 'has space1', str_repeat('x', 65), "tab\tcode1"] as $code) {
            $this->refusedWith(DomainTransferInRefused::INVALID, fn () => $this->place(code: $code));
        }
        $this->refusedWith(DomainTransferInRefused::TERMS_REQUIRED, fn () => $this->place(terms: false));
        $this->refusedWith(DomainTransferInRefused::CONTACT_CONSENT_REQUIRED, fn () => $this->place(contactConsent: false));
        $this->refusedWith(DomainTransferInRefused::KEY_INVALID, fn () => $this->place(key: 'short'));
        $this->refusedWith(DomainTransferInRefused::NOT_ALLOWED, fn () => $this->place(identity: self::TECH_ID));
        self::assertSame([], $this->orders->orders);
    }

    public function testARegistrantPostcodeIsRequired(): void
    {
        // Billing details saved before a postcode was required (commerce CD-30).
        $details = BillingDetails::stored('Test Person', null, '1 Test Street', null, 'Ikeja', 'Lagos', null, 'NG', '+2348000000000', null);
        $this->billing->save(self::ALICE, $details, $details->defaultCurrency(), $this->clock->now());

        $this->refusedWith(DomainTransferInRefused::POSTCODE_REQUIRED, fn () => $this->place());
    }

    public function testTheOrderLimitAndTheLockAreShared(): void
    {
        $this->limiter->hits['checkout:order:' . hash('sha256', self::ALICE)] = 10;
        try {
            $this->place();
            self::fail('expected too many');
        } catch (DomainTransferInRefused $e) {
            self::assertSame([DomainTransferInRefused::TOO_MANY, 3600], [$e->reason, $e->retryAfter], 'checkout\'s 10 orders an hour');
        }

        $this->limiter->hits = [];
        $this->lock->busy = true;
        $this->refusedWith(DomainTransferInRefused::BUSY, fn () => $this->place());
    }

    public function testTheListIsTheLastNinetyDays(): void
    {
        $this->transfers->views = [
            new TransferInView('new.com', 'o1', 'ORD-1', TransferInView::AT_REGISTRAR, new \DateTimeImmutable('2026-12-19T00:00:00Z'), new \DateTimeImmutable('2026-12-19T01:00:00Z'), null),
            new TransferInView('old.com', 'o2', 'ORD-2', TransferInView::COMPLETED, new \DateTimeImmutable('2026-08-01T00:00:00Z'), null, null),
        ];

        $list = $this->service()->list(self::ALICE);

        self::assertCount(1, $list);
        self::assertSame(['new.com', 'at_registrar'], [$list[0]['domain'], $list[0]['state']]);
        self::assertArrayNotHasKey('registrar', $list[0]);
    }

    public function testTheCustomerStateIsWorkedOutFromTheOrderAndTheJob(): void
    {
        self::assertSame('awaiting_payment', TransferInView::stateOf('pending_payment', null, false, false));
        self::assertSame('cancelled', TransferInView::stateOf('expired', null, false, false));
        self::assertSame('starting', TransferInView::stateOf('fulfilling', 'queued', false, false));
        self::assertSame('at_registrar', TransferInView::stateOf('fulfilling', 'retry_wait', true, false));
        self::assertSame('with_staff', TransferInView::stateOf('fulfilling', 'needs_staff', true, false));
        self::assertSame('checking', TransferInView::stateOf('fraud_review', null, false, false));
        self::assertSame('refused', TransferInView::stateOf('failed', 'failed', true, false));
        self::assertSame('completed', TransferInView::stateOf('fulfilled', 'succeeded', true, true));
    }
}
