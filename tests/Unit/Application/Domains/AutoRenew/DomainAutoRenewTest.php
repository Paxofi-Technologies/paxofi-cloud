<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\AutoRenew;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\ClientContext;
use PaxofiCloud\Application\Billing\BillingDetails;
use PaxofiCloud\Application\Contracts\AccountCredit;
use PaxofiCloud\Application\Contracts\CreditStanding;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewCandidate;
use PaxofiCloud\Application\Domains\AutoRenew\AutoRenewOutcome;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenew;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenewRefused;
use PaxofiCloud\Application\Domains\AutoRenew\DomainAutoRenewWorker;
use PaxofiCloud\Application\Domains\Privacy\OpenRenewal;
use PaxofiCloud\Application\Domains\Privacy\OwnedDomain;
use PaxofiCloud\Application\Domains\Renewal\DomainRenewal;
use PaxofiCloud\Application\Email\EmailTemplates;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Payments\CreditPayment;
use PaxofiCloud\Domain\Identity\CustomerRole;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\DecimalRate;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\ExchangeRates;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryBillingStore;
use PaxofiCloud\Tests\Support\InMemoryDomainAutoRenewStore;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryDomainPrivacyStore;
use PaxofiCloud\Tests\Support\InMemoryExtensionSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\InMemoryOrderStore;
use PaxofiCloud\Tests\Support\InMemoryTaxRateStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PaxofiCloud\Tests\Support\ScriptedAccountCredit;
use PaxofiCloud\Tests\Support\ScriptedPriceFeed;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/**
 * THREAT-MODEL-PROVISIONING.md §4.29: PV-235 to PV-244; PV-T118 to PV-T122.
 * THREAT-MODEL-PAYMENTS.md §16: AR-5 (all or nothing).
 */
final class DomainAutoRenewTest extends TestCase
{
    private const string ALICE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string ALICE_ID = '11111111111111111111111111111111';
    private const string BILLING_ID = '22222222222222222222222222222222';
    private const string VIEWER_ID = '33333333333333333333333333333333';
    private const string BOB = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';
    private const string DOMAIN = 'd0000000000000000000000000000001';
    private const string BOBS_DOMAIN = 'd0000000000000000000000000000002';
    /** com renewal for Alice: ₦18,150 plus 7.5 % VAT, in kobo (DomainRenewalTest). */
    private const int TOTAL = 1_951_125;

    private InMemoryDomainPrivacyStore $domains;
    private InMemoryExtensionSettingsStore $settings;
    private InMemoryBillingStore $billing;
    private InMemoryOrderStore $orders;
    private InMemoryAuditLog $audit;
    private ScriptedRateLimiter $limiter;
    private MutableClock $clock;
    private InMemoryDomainCostStore $costs;
    private InMemoryDomainAutoRenewStore $store;
    private ScriptedAccountCredit $credit;
    private RecordingOutbox $outbox;
    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-14T12:00:00Z'));
        $this->domains = new InMemoryDomainPrivacyStore();
        $this->domains->domain(self::DOMAIN, self::ALICE, 'alice-shop.com', 'domainnameapi');
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2027-01-05T00:00:00Z');
        $this->domains->domain(self::BOBS_DOMAIN, self::BOB, 'bob-shop.com', 'domainnameapi');
        $this->settings = new InMemoryExtensionSettingsStore();
        $this->settings->pricing = new DomainPricingSettings(new Markup(1000), new BasisPoints(1000), new RoundingStep(1), new RoundingStep(5000));
        $this->billing = new InMemoryBillingStore();
        $this->billing->owners = [self::ALICE => self::ALICE_ID];
        $this->billing->members = [self::ALICE => [self::BILLING_ID => CustomerRole::Billing, self::VIEWER_ID => CustomerRole::ReadOnly]];
        $details = BillingDetails::fromInput([
            'full_name' => 'Test Person', 'address_line1' => '1 Test Street', 'city' => 'Ikeja', 'region' => 'Lagos', 'postcode' => '100001',
            'country' => 'NG', 'phone' => '+2348000000000',
        ]);
        $this->billing->save(self::ALICE, $details, $details->defaultCurrency(), $this->clock->now());
        $this->orders = new InMemoryOrderStore();
        $this->orders->billing = $this->billing;
        $this->audit = new InMemoryAuditLog();
        $this->limiter = new ScriptedRateLimiter();
        $this->costs = new InMemoryDomainCostStore();
        ScriptedPriceFeed::saveSplit($this->costs, ['com' => 1000], new \DateTimeImmutable('2026-12-14T02:30:00Z'));
        $this->store = new InMemoryDomainAutoRenewStore();
        $this->store->domainAccounts = [self::DOMAIN => self::ALICE, self::BOBS_DOMAIN => self::BOB];
        $this->credit = new ScriptedAccountCredit($this->orders);
        $this->outbox = new RecordingOutbox();
        $this->logger = new RecordingLogger();
    }

    /** @param list<string>|null $renewable */
    private function renewal(?array $renewable = null): DomainRenewal
    {
        $rates = new InMemoryFxRateStore();
        $rates->record(new ExchangeRates(['USD' => new DecimalRate('1'), 'NGN' => new DecimalRate('1500'), 'EUR' => new DecimalRate('0.9')], 'test', new \DateTimeImmutable()), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-14T01:00:00Z'));
        $quotes = new ExtensionQuotes(['domainnameapi' => 'live', 'go54' => 'live'], $this->costs, $this->settings, $rates, $this->clock, new FixedOrderLevels());

        return new DomainRenewal($this->domains, $quotes, $this->billing, new InMemoryTaxRateStore(), $this->orders, new RecordingLock(), $this->limiter, AuditFixtures::trail($this->audit), $this->clock, '2026-10-01', $renewable ?? ['domainnameapi', 'go54']);
    }

    /** @param list<string>|null $renewable */
    private function service(?array $renewable = null): DomainAutoRenew
    {
        return new DomainAutoRenew($this->domains, $this->store, $this->renewal($renewable), $this->billing, $this->credit, $this->limiter, AuditFixtures::trail($this->audit), $this->clock, '2026-12-15');
    }

    /** @param list<string>|null $renewable */
    private function worker(?array $renewable = null, ?AccountCredit $credit = null): DomainAutoRenewWorker
    {
        return new DomainAutoRenewWorker($this->store, $this->renewal($renewable), $credit ?? $this->credit, $this->billing, $this->outbox, AuditFixtures::trail($this->audit), $this->clock, $this->logger);
    }

    private function candidate(string $actor = self::ALICE_ID, bool $actorActive = true, ?string $ownerEmail = 'owner@example.com'): AutoRenewCandidate
    {
        return new AutoRenewCandidate(self::DOMAIN, self::ALICE, 'alice-shop.com', new \DateTimeImmutable('2027-01-05T00:00:00Z'), $actor, $actorActive, '2026-12-15', $ownerEmail, 'Alice Owner');
    }

    /** @return array{domain_id: string, enabled: bool, changed: bool} */
    private function change(bool $enabled, bool $terms = true, string $identity = self::ALICE_ID, string $domain = self::DOMAIN, ?DomainAutoRenew $service = null): array
    {
        return ($service ?? $this->service())->change($identity, self::ALICE, $domain, $enabled, $terms, ClientContext::ip('192.0.2.10'));
    }

    private function refusedWith(string $reason, \Closure $call): void
    {
        try {
            $call();
            self::fail('expected ' . $reason);
        } catch (DomainAutoRenewRefused $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    /** @return list<string> outcomes of finished runs, oldest first */
    private function outcomes(): array
    {
        return array_values(array_map(static fn (array $r): string => $r['outcome'], $this->store->runs));
    }

    // PV-235, PV-236: the choice.

    public function testEveryDomainStartsWithAutoRenewOff(): void
    {
        self::assertNull($this->store->current(self::DOMAIN));
        $view = $this->service()->view(self::ALICE, [$this->owned(self::ALICE, self::DOMAIN)]);
        self::assertFalse($view['domains'][0]['enabled']);
    }

    public function testTurningItOnRecordsWhoAndTheTermsVersionAndIsAudited(): void
    {
        $result = $this->change(true);

        self::assertSame(['domain_id' => self::DOMAIN, 'enabled' => true, 'changed' => true], $result);
        self::assertCount(1, $this->store->choices);
        $choice = $this->store->current(self::DOMAIN);
        self::assertNotNull($choice);
        self::assertTrue($choice->enabled);
        self::assertSame(self::ALICE_ID, $choice->actorId);
        self::assertSame('2026-12-15', $choice->termsVersion);
        self::assertSame([AuditEventType::DOMAIN_AUTO_RENEW_CHANGED], $this->audit->types());
        self::assertSame(['domain' => self::DOMAIN, 'enabled' => true], $this->audit->events[0]->details, 'PV-244: ids and on/off only');
    }

    public function testTurningItOffAppendsARowAndKeepsTheHistory(): void
    {
        $this->change(true);
        $this->change(false, false);

        self::assertCount(2, $this->store->choices, 'PV-235: insert-only, the older row is the consent history');
        self::assertFalse($this->store->current(self::DOMAIN)?->enabled);
    }

    public function testAskingForTheCurrentStateWritesNothing(): void
    {
        self::assertFalse($this->change(false, false)['changed']);
        $this->change(true);
        self::assertFalse($this->change(true)['changed']);

        self::assertCount(1, $this->store->choices);
        self::assertSame([AuditEventType::DOMAIN_AUTO_RENEW_CHANGED], $this->audit->types());
        self::assertSame(1, array_sum($this->limiter->hits), 'a no-op uses none of the hourly limit');
    }

    public function testTurningItOnNeedsTheTerms(): void
    {
        $this->refusedWith(DomainAutoRenewRefused::TERMS_REQUIRED, fn () => $this->change(true, false));
        self::assertSame([], $this->store->choices);
    }

    public function testOnlyMembersWhoMayMakePaymentsCanChangeIt(): void
    {
        $this->refusedWith(DomainAutoRenewRefused::NOT_ALLOWED, fn () => $this->change(true, true, self::VIEWER_ID));
        self::assertTrue($this->change(true, true, self::BILLING_ID)['changed'], 'billing members may make payments');
    }

    public function testAnotherAccountsDomainLooksUnknown(): void
    {
        $this->refusedWith(DomainAutoRenewRefused::NOT_FOUND, fn () => $this->change(true, true, self::ALICE_ID, self::BOBS_DOMAIN));
        $this->refusedWith(DomainAutoRenewRefused::NOT_FOUND, fn () => $this->change(true, true, self::ALICE_ID, 'd0000000000000000000000000000009'));
        $this->refusedWith(DomainAutoRenewRefused::MALFORMED, fn () => $this->change(true, true, self::ALICE_ID, 'not-an-id'));
        self::assertSame([], $this->store->choices);
    }

    public function testNotOfferedWhereTheRegistrarHasNoRenewCallButCanAlwaysBeTurnedOff(): void
    {
        $noRenew = $this->service(['go54']);

        $this->refusedWith(DomainAutoRenewRefused::UNAVAILABLE, fn () => $this->change(true, true, self::ALICE_ID, self::DOMAIN, $noRenew));
        self::assertSame([], $this->store->choices);
        $this->change(true);
        self::assertTrue($this->change(false, false, self::ALICE_ID, self::DOMAIN, $noRenew)['changed']);
    }

    public function testNotOfferedOncePastGrace(): void
    {
        $this->domains->expiry[self::DOMAIN] = new \DateTimeImmutable('2026-10-01T00:00:00Z');

        $this->refusedWith(DomainAutoRenewRefused::UNAVAILABLE, fn () => $this->change(true));
    }

    public function testAnOpenRenewalOrderDoesNotStopItBeingTurnedOn(): void
    {
        $this->domains->openRenewals[self::DOMAIN] = new OpenRenewal('o1', 'PXO-2026-000001', 'PXI-2026-000001');

        self::assertTrue($this->change(true)['changed']);
    }

    public function testChangesAreLimitedPerAccount(): void
    {
        for ($i = 0; $i < DomainAutoRenew::PER_HOUR; $i++) {
            $this->change($i % 2 === 0);
        }
        try {
            $this->change($i % 2 === 0);
            self::fail('expected too_many_requests');
        } catch (DomainAutoRenewRefused $e) {
            self::assertSame(DomainAutoRenewRefused::TOO_MANY, $e->reason);
            self::assertSame(3600, $e->retryAfter);
        }
    }

    // PV-243: what My domains shows.

    public function testTheViewShowsCreditInTheBillingCurrencyAndTheLastRun(): void
    {
        $this->credit->balances[self::ALICE . '|NGN'] = 5_000_000;
        $this->change(true);
        $this->store->candidates = [$this->candidate()];
        $this->worker()->runOnce();

        $view = $this->service()->view(self::ALICE, [$this->owned(self::ALICE, self::DOMAIN), $this->owned(self::BOB, self::BOBS_DOMAIN)]);

        self::assertSame(['amount' => 5_000_000 - self::TOTAL, 'currency' => 'NGN', 'on_hold' => false], $view['credit']);
        self::assertSame('2026-12-15', $view['terms_version']);
        self::assertCount(1, $view['domains'], 'another account\'s domain is left out');
        $row = $view['domains'][0];
        self::assertTrue($row['enabled']);
        self::assertTrue($row['offered']);
        self::assertSame(AutoRenewOutcome::RENEWED, $row['last_outcome']);
        self::assertSame('2026-12-14T12:00:00+00:00', $row['last_run_at']);
    }

    public function testTheViewHasNoCreditBeforeBillingDetailsExist(): void
    {
        $this->billing->accounts = [];

        self::assertNull($this->service()->view(self::ALICE, [])['credit']);
    }

    // PV-237 to PV-242: the run.

    public function testARunPlacesTheRenewalAndPaysItFromCredit(): void
    {
        $this->credit->balances[self::ALICE . '|NGN'] = 2_000_000;
        $this->store->candidates = [$this->candidate(self::BILLING_ID)];

        self::assertSame(1, $this->worker()->runOnce());

        self::assertSame([AutoRenewOutcome::RENEWED], $this->outcomes());
        $orderId = array_key_first($this->orders->orders);
        $order = $this->orders->orders[$orderId];
        self::assertSame(self::BILLING_ID, $order->identityId, 'PV-238: placed for the identity that turned it on');
        self::assertSame('2026-12-15', $order->termsVersion, 'PV-238: with the terms version they accepted');
        self::assertStringStartsWith('auto-renew-', $order->idempotencyKey);
        self::assertSame(self::DOMAIN, $order->lines[0]->renewsDomainId);
        self::assertSame(self::TOTAL, $order->lines[0]->totalMinor(), 'the same price as a manual renewal now');
        self::assertSame([['account' => self::ALICE, 'order' => $orderId, 'amount' => self::TOTAL]], $this->credit->paid);
        self::assertSame(2_000_000 - self::TOTAL, $this->credit->available(self::ALICE, Currency::NGN));
        self::assertSame([AuditEventType::ORDER_PLACED, AuditEventType::PAYMENT_CREDIT_APPLIED], $this->audit->types());
        self::assertSame('auto_renew', $this->audit->events[0]->details['via']);
        self::assertSame(self::TOTAL, $this->audit->events[1]->details['amount_minor']);
        self::assertSame($orderId, $this->audit->events[1]->details['order']);
        self::assertCount(1, $this->outbox->queued, 'PV-242: the renewed email');
        $email = $this->outbox->queued[0];
        self::assertSame('owner@example.com', $email['to']);
        self::assertSame(EmailTemplates::DOMAIN_AUTO_RENEW, $email['template']);
        self::assertSame(AutoRenewOutcome::RENEWED, $email['parameters']['outcome']);
        self::assertSame($this->orders->numbers[$orderId]['order_number'], $email['parameters']['order']);
        self::assertSame((string) self::TOTAL, $email['parameters']['amount_minor']);
        self::assertSame('NGN', $email['parameters']['currency']);
    }

    public function testShortCreditPlacesNothingAndEmailsOncePerTerm(): void
    {
        $this->credit->balances[self::ALICE . '|NGN'] = self::TOTAL - 1;
        $this->store->candidates = [$this->candidate()];

        $this->worker()->runOnce();
        $this->clock->advance('+1 day');
        $this->worker()->runOnce();

        self::assertSame([AutoRenewOutcome::INSUFFICIENT_CREDIT, AutoRenewOutcome::INSUFFICIENT_CREDIT], $this->outcomes(), 'PV-241: tried again daily');
        self::assertSame([], $this->orders->orders, 'PV-239: a short balance uses no order or invoice number');
        self::assertSame([], $this->credit->paid, 'AR-5: never partly');
        self::assertCount(1, $this->outbox->queued, 'PV-241: one email per term');
        self::assertSame(AutoRenewOutcome::INSUFFICIENT_CREDIT, $this->outbox->queued[0]['parameters']['outcome']);
        self::assertArrayNotHasKey('order', $this->outbox->queued[0]['parameters']);
    }

    public function testEnoughCreditTheNextDayRenews(): void
    {
        $this->credit->balances[self::ALICE . '|NGN'] = 0;
        $this->store->candidates = [$this->candidate()];
        $this->worker()->runOnce();
        $this->credit->balances[self::ALICE . '|NGN'] = self::TOTAL;
        $this->clock->advance('+1 day');
        $this->worker()->runOnce();

        self::assertSame([AutoRenewOutcome::INSUFFICIENT_CREDIT, AutoRenewOutcome::RENEWED], $this->outcomes());
        self::assertSame(0, $this->credit->available(self::ALICE, Currency::NGN));
    }

    public function testCreditInAnotherCurrencyDoesNotCount(): void
    {
        $this->credit->balances[self::ALICE . '|USD'] = 1_000_000;
        $this->store->candidates = [$this->candidate()];

        $this->worker()->runOnce();

        self::assertSame([AutoRenewOutcome::INSUFFICIENT_CREDIT], $this->outcomes());
    }

    public function testCreditSpentBetweenTheCheckAndThePaymentLeavesTheOrderUnpaid(): void
    {
        $this->credit->balances[self::ALICE . '|NGN'] = self::TOTAL;
        $this->credit->spendBeforePay = 1;
        $this->store->candidates = [$this->candidate()];

        $this->worker()->runOnce();

        self::assertSame([AutoRenewOutcome::INSUFFICIENT_CREDIT], $this->outcomes());
        self::assertCount(1, $this->orders->orders, 'PV-240: the order stays pending payment for the customer to pay');
        self::assertSame([], $this->credit->paid);
        $run = array_values($this->store->runs)[0];
        self::assertSame(array_key_first($this->orders->orders), $run['order']);
        self::assertNotContains(AuditEventType::PAYMENT_CREDIT_APPLIED, $this->audit->types());
        self::assertCount(1, $this->outbox->queued);
    }

    public function testALapsedConsentPlacesNothingAndEmailsOncePerTerm(): void
    {
        $this->credit->balances[self::ALICE . '|NGN'] = 5_000_000;
        $this->store->candidates = [$this->candidate(self::VIEWER_ID)];

        $this->worker()->runOnce();
        $this->clock->advance('+1 day');
        $this->worker()->runOnce();

        self::assertSame([AutoRenewOutcome::CONSENT_LAPSED, AutoRenewOutcome::CONSENT_LAPSED], $this->outcomes());
        self::assertSame([], $this->orders->orders);
        self::assertCount(1, $this->outbox->queued);
        self::assertSame(AutoRenewOutcome::CONSENT_LAPSED, $this->outbox->queued[0]['parameters']['outcome']);
    }

    public function testAnInactiveIdentityHasNoConsentEvenAsOwner(): void
    {
        $this->credit->balances[self::ALICE . '|NGN'] = 5_000_000;
        $this->store->candidates = [$this->candidate(self::ALICE_ID, false)];

        $this->worker()->runOnce();

        self::assertSame([AutoRenewOutcome::CONSENT_LAPSED], $this->outcomes());
        self::assertSame([], $this->credit->paid);
    }

    public function testADomainIsTriedOnlyOnceADayPerTerm(): void
    {
        $this->credit->balances[self::ALICE . '|NGN'] = 0;
        $this->store->candidates = [$this->candidate()];
        $worker = $this->worker();

        self::assertSame(1, $worker->runOnce());
        self::assertSame(0, $worker->runOnce(), 'at most once an hour per process');
        $this->clock->advance('+2 hours');
        self::assertSame(0, $worker->runOnce(), 'PV-237: already tried today');
        self::assertSame(0, $this->worker()->runOnce(), 'a second worker finds the day claimed');
        self::assertCount(1, $this->store->runs);
    }

    public function testAClaimedRunIsSkipped(): void
    {
        $this->store->candidates = [$this->candidate()];
        $this->store->failClaim = true;

        self::assertSame(0, $this->worker()->runOnce());
        self::assertSame([], $this->orders->orders);
    }

    public function testADomainThatCannotBeRenewedIsRecordedQuietly(): void
    {
        $this->credit->balances[self::ALICE . '|NGN'] = 5_000_000;
        $this->store->candidates = [$this->candidate()];

        $this->worker(['go54'])->runOnce();

        self::assertSame([AutoRenewOutcome::NOT_RENEWABLE], $this->outcomes());
        self::assertSame([], $this->outbox->queued);
        self::assertSame([], $this->credit->paid);
    }

    public function testAnOpenManualRenewalMeansTheRunPlacesNothing(): void
    {
        $this->credit->balances[self::ALICE . '|NGN'] = 5_000_000;
        $this->domains->openRenewals[self::DOMAIN] = new OpenRenewal('o1', 'PXO-2026-000001', 'PXI-2026-000001');
        $this->store->candidates = [$this->candidate()];

        $this->worker()->runOnce();

        self::assertSame([AutoRenewOutcome::NOT_RENEWABLE], $this->outcomes(), 'PV-238: never a second renewal beside a manual one');
        self::assertSame([], $this->orders->orders);
    }

    public function testTheAutomaticOrderIsAskedAboutTheWholeTotalBeforeAnyNumberIsUsed(): void
    {
        $asked = [];
        $affordable = static function (\PaxofiCloud\Domain\Money\Money $total) use (&$asked): bool {
            $asked[] = [$total->minorUnits, $total->currency->value];

            return false;
        };
        $this->refusedWithRenewal(fn () => $this->renewal()->placeAutomatic(self::ALICE_ID, self::ALICE, self::DOMAIN, '2026-12-15', $affordable));

        self::assertSame([[self::TOTAL, 'NGN']], $asked);
        self::assertSame([], $this->orders->numbers);
    }

    public function testTheAutomaticOrderReplaysTheSameDay(): void
    {
        $first = $this->renewal()->placeAutomatic(self::ALICE_ID, self::ALICE, self::DOMAIN, '2026-12-15', static fn (): bool => true);
        $again = $this->renewal()->placeAutomatic(self::ALICE_ID, self::ALICE, self::DOMAIN, '2026-12-15', static fn (): bool => true);

        self::assertFalse($first['replayed']);
        self::assertTrue($again['replayed']);
        self::assertSame($first['order_id'], $again['order_id']);
        self::assertCount(1, $this->orders->orders);
    }

    private function owned(string $accountId, string $domainId): OwnedDomain
    {
        $domain = $this->domains->find($accountId, $domainId);
        self::assertNotNull($domain);

        return $domain;
    }

    private function refusedWithRenewal(\Closure $call): void
    {
        try {
            $call();
            self::fail('expected insufficient_credit');
        } catch (\PaxofiCloud\Application\Domains\Renewal\DomainRenewalRefused $e) {
            self::assertSame(\PaxofiCloud\Application\Domains\Renewal\DomainRenewalRefused::INSUFFICIENT_CREDIT, $e->reason);
        }
    }

    public function testNoOwnerAddressStillRecordsTheRun(): void
    {
        $this->credit->balances[self::ALICE . '|NGN'] = 0;
        $this->store->candidates = [$this->candidate(self::ALICE_ID, true, null)];

        $this->worker()->runOnce();

        self::assertSame([AutoRenewOutcome::INSUFFICIENT_CREDIT], $this->outcomes());
        self::assertSame([], $this->outbox->queued);
        self::assertSame('domains.auto_renew_no_recipient', $this->logger->records[0]['message']);
        self::assertSame(['domain_id' => self::DOMAIN, 'outcome' => AutoRenewOutcome::INSUFFICIENT_CREDIT], $this->logger->records[0]['context']);
    }

    public function testAFailureIsRecordedAndLoggedByClassOnly(): void
    {
        $this->store->candidates = [$this->candidate()];
        $broken = new class () implements AccountCredit {
            public function available(string $accountId, Currency $currency): int
            {
                return PHP_INT_MAX;
            }

            public function standing(string $accountId, Currency $currency): CreditStanding
            {
                return new CreditStanding(PHP_INT_MAX, false);
            }

            public function payOrder(string $accountId, string $orderId, \DateTimeImmutable $now): ?CreditPayment
            {
                throw new \RuntimeException('database gone: secret detail');
            }
        };

        self::assertSame(1, $this->worker(null, $broken)->runOnce());

        self::assertSame([AutoRenewOutcome::FAILED], $this->outcomes());
        self::assertSame('domains.auto_renew_failed', $this->logger->records[0]['message']);
        self::assertSame(['domain_id' => self::DOMAIN, 'error' => \RuntimeException::class], $this->logger->records[0]['context']);
        self::assertStringNotContainsString('secret', json_encode($this->logger->records, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->outbox->queued);
    }
}
