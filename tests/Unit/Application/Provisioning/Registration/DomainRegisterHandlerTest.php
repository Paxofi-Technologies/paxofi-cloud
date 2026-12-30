<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning\Registration;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Domains\Dns\Cleanup\DepartedZone;
use PaxofiCloud\Application\Domains\Dns\Cleanup\LeftoverZones;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\Registration\CircuitBreakingRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegisterHandler;
use PaxofiCloud\Application\Provisioning\Registration\RegisteredDomain;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationStore;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldCostList;
use PaxofiCloud\Domain\Registrar\TldName;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\InMemoryZoneCleanupStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\PricingFixtures;
use PaxofiCloud\Tests\Support\RecordingCircuit;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\ScriptedDnsZones;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-15 to PV-20, PV-23, PV-28, PV-71 to PV-75, PV-288 to PV-290; PV-T10, PV-T12, PV-T13, PV-T19, PV-T48 to PV-T50, PV-T141. */
final class DomainRegisterHandlerTest extends TestCase
{
    private InMemoryDomainCostStore $costs;
    private InMemoryFxRateStore $rates;
    private InMemoryAuditLog $audit;
    /** @var list<RegistrationRequest> */
    private array $registered = [];
    /** @var list<string> */
    private array $found = [];
    /** @var list<RegisteredDomain> */
    private array $recorded = [];
    private ?RegistrationLine $line;
    /** What the check before registration answers (PV-71): an answer, an exception to throw, or no answer for the name. */
    private AvailabilityAnswer|\Throwable|null $answer;
    private bool $checkConnected = true;
    /** @var list<list<string>> */
    private array $checked = [];
    /** Whether a domain of the line's name is already held with us (DM-16). */
    private bool $held = false;

    protected function setUp(): void
    {
        $this->costs = new InMemoryDomainCostStore();
        $this->rates = new InMemoryFxRateStore();
        $this->audit = new InMemoryAuditLog();
        $this->line = self::line();
        $this->answer = new AvailabilityAnswer('available');
        // go54 sells .com.ng at ₦3,000 (live); the customer paid ₦3,400 before tax.
        $this->cost('go54', 'com.ng', 300_000);
        $this->rates->record(PricingFixtures::rates('1500'), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-10T00:00:00Z'));
    }

    private function cost(string $registrar, string $tld, int $ngnMinor): void
    {
        $ngn = CostAmount::ofMinor(CostCurrency::NGN, $ngnMinor);
        $this->costs->saveSnapshot($registrar, new TldCostList([new TldCost(new TldName($tld), $ngn, $ngn, null, null, 1, 5, 'active')], [], 'live'), null, new \DateTimeImmutable('2026-12-10T00:00:00Z'));
    }

    private static function line(string $domain = 'example.com.ng', string $registrar = 'go54', int $years = 1, string $phone = '+2348012345678', ?string $email = 'owner@example.com'): RegistrationLine
    {
        return new RegistrationLine('o1', 1, 'acct1', $domain, $years, 340_000, Currency::NGN, $registrar, 'Ada Lovelace Obi', null, '1 Marina Road', null, 'Lagos', 'Lagos', null, 'NG', $phone, $email);
    }

    /**
     * @param list<JobOutcome> $registerReplies
     * @param list<JobOutcome> $findReplies
     * @param list<string>|null $nameServers
     */
    private function handler(array $registerReplies = [], array $findReplies = [], ?array $nameServers = [], ?ScriptedDnsZones $zones = null, ?ProviderCircuit $circuit = null, ?LeftoverZones $leftovers = null): DomainRegisterHandler
    {
        $test = $this;
        $store = new class ($test) implements RegistrationStore {
            public function __construct(private DomainRegisterHandlerTest $test)
            {
            }

            public function line(string $orderId, int $lineNo): ?RegistrationLine
            {
                return $this->test->currentLine();
            }

            public function record(RegisteredDomain $domain): void
            {
                $this->test->recordDomain($domain);
            }

            public function nameHeld(string $name): bool
            {
                return $this->test->held();
            }

            public function failedOverFrom(string $orderId, int $lineNo): array
            {
                return [];
            }

            public function recordFailover(string $orderId, int $lineNo, string $from, string $to, int $costMinor, \DateTimeImmutable $at): bool
            {
                throw new \LogicException('No failover in these tests.');
            }
        };
        $registrar = new class ($test, $registerReplies, $findReplies) implements DomainRegistrar {
            /**
             * @param list<JobOutcome> $register
             * @param list<JobOutcome> $find
             */
            public function __construct(private DomainRegisterHandlerTest $test, private array $register, private array $find)
            {
            }

            public function provider(): string
            {
                return 'go54';
            }

            public function simulated(): bool
            {
                return false;
            }

            public function register(RegistrationRequest $request): JobOutcome
            {
                $this->test->registerCalled($request);

                return array_shift($this->register) ?? throw new \LogicException('Unexpected register call.');
            }

            public function find(string $domain): JobOutcome
            {
                $this->test->findCalled($domain);

                return array_shift($this->find) ?? throw new \LogicException('Unexpected find call.');
            }
        };
        $availability = new class ($test) implements AvailabilityChecker {
            public function __construct(private DomainRegisterHandlerTest $test)
            {
            }

            public function checkAvailability(array $domains): array
            {
                return $this->test->checkCalled($domains);
            }
        };
        $clock = new FixedClock(new \DateTimeImmutable('2026-12-11T09:00:00Z'));

        return new DomainRegisterHandler($store, [$registrar], $this->costs, ['go54' => 'live'], $this->rates, $nameServers, new AuditTrail($this->audit, $clock, new RecordingLogger()), $clock, $this->checkConnected ? $availability : null, new FixedOrderLevels(), $zones === null ? [] : [$zones], $circuit, static fn (int $min, int $max): int => $max, leftovers: $leftovers);
    }

    public function currentLine(): ?RegistrationLine
    {
        return $this->line;
    }

    public function held(): bool
    {
        return $this->held;
    }

    public function recordDomain(RegisteredDomain $domain): void
    {
        $this->recorded[] = $domain;
    }

    public function registerCalled(RegistrationRequest $request): void
    {
        $this->registered[] = $request;
    }

    /**
     * @param list<string> $domains
     * @return array<string, AvailabilityAnswer>
     */
    public function checkCalled(array $domains): array
    {
        $this->checked[] = $domains;
        if ($this->answer instanceof \Throwable) {
            throw $this->answer;
        }

        return $this->answer === null ? [] : [$domains[0] => $this->answer];
    }

    public function findCalled(string $domain): void
    {
        $this->found[] = $domain;
    }

    private static function job(bool $uncertain = false): ClaimedJob
    {
        return new ClaimedJob('job1', 'o1', 1, JobKind::DomainRegister, $uncertain ? 2 : 1, $uncertain, str_repeat('a', 32));
    }

    public function testARegistrationIsSentWithTheRegistrantAndRecorded(): void
    {
        $outcome = $this->handler([JobOutcome::succeeded('12345')])->run(self::job());

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertCount(1, $this->registered);
        $request = $this->registered[0];
        self::assertSame('example.com.ng', $request->domain);
        self::assertSame(1, $request->years);
        self::assertSame([], $request->nameServers, 'empty setting: the registrar default (PV-18)');
        self::assertSame('Ada Lovelace', $request->registrant->firstName);
        self::assertSame('Obi', $request->registrant->lastName);
        self::assertSame(['234', '8012345678'], [$request->registrant->phoneCountryCode, $request->registrant->phoneNumber]);
        self::assertSame('owner@example.com', $request->registrant->email);
        self::assertSame('', $request->registrant->postcode);

        self::assertCount(1, $this->recorded);
        $domain = $this->recorded[0];
        self::assertSame(['acct1', 'o1', 1, 'example.com.ng', 'go54', '12345', false], [$domain->accountId, $domain->orderId, $domain->lineNo, $domain->name, $domain->registrar, $domain->providerRef, $domain->simulated]);
        self::assertSame('2027-12-11', $domain->expiresAt->format('Y-m-d'));
        self::assertSame([], $this->audit->types());
        self::assertSame([['example.com.ng']], $this->checked, 'PV-72: the one name is asked about once, before buying');
    }

    public function testAnUncertainJobOnlyLooksTheDomainUpAndNeverRegistersAgain(): void
    {
        // PV-20, PV-T10.
        $found = $this->handler([], [JobOutcome::succeeded()])->run(self::job(uncertain: true));
        self::assertSame(JobOutcome::SUCCEEDED, $found->result);
        self::assertCount(1, $this->recorded, 'found in our account: recorded');

        $missing = $this->handler([], [JobOutcome::retryUncertain('registration_unconfirmed')])->run(self::job(uncertain: true));
        self::assertSame(JobOutcome::RETRY, $missing->result);
        self::assertTrue($missing->uncertain);
        self::assertSame([], $this->registered, 'register was never called on an uncertain job');
        self::assertSame(['example.com.ng', 'example.com.ng'], $this->found);
        self::assertCount(1, $this->recorded);
        self::assertSame([], $this->checked, 'PV-71: an uncertain job only looks up, it is not checked');
    }

    public function testARefusalOrRetryRecordsNothing(): void
    {
        self::assertSame(JobOutcome::FAILED, $this->handler([JobOutcome::failed('registrar_refused')])->run(self::job())->result);
        self::assertSame(JobOutcome::RETRY, $this->handler([JobOutcome::retryUncertain('transport')])->run(self::job())->result);
        self::assertSame([], $this->recorded);
    }

    public function testALineAtARegistrarWithoutAnAdapterNeedsStaffWithoutAnyCall(): void
    {
        $this->line = self::line(registrar: 'namecheap');
        $outcome = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'registrar_unsupported'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->registered);
    }

    public function testChecksBeforeAnyCall(): void
    {
        $cases = [
            'period_unsupported' => [self::line(years: 2), []],
            'nameservers_invalid' => [self::line(), null],
            'registrant_invalid' => [self::line(phone: '+23'), []],
            'line_missing' => [null, []],
        ];
        foreach ($cases as $code => [$line, $nameServers]) {
            $this->line = $line;
            $outcome = $this->handler([], [], $nameServers)->run(self::job());
            self::assertSame([JobOutcome::NEEDS_STAFF, $code], [$outcome->result, $outcome->code], $code);
        }
        $this->line = self::line(email: null);
        self::assertSame('registrant_invalid', $this->handler()->run(self::job())->code);
        self::assertSame([], $this->registered);
        self::assertSame([], $this->checked, 'the registrar is not asked when a local check already fails');
    }

    public function testTheLossGuardHoldsWhenTheCostIsAboveThePricePaid(): void
    {
        // PV-19, PV-T12: go54 now charges ₦3,500 for a line sold at ₦3,400.
        $this->cost('go54', 'com.ng', 350_000);
        $outcome = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'loss_hold'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->registered);
        self::assertSame([AuditEventType::PROVISIONING_LOSS_HOLD], $this->audit->types());
        $details = $this->audit->events[0]->details;
        self::assertSame(['order_id' => 'o1', 'line_no' => 1, 'registrar' => 'go54', 'extension' => 'com.ng', 'currency' => 'ngn', 'price_minor' => 340_000, 'cost_minor' => 350_000], $details);
        self::assertStringNotContainsString('Lovelace', (string) json_encode($details), 'no registrant data in the audit (PV-T13)');
    }

    public function testTheLossGuardConvertsAUsdCostIntoTheOrderCurrency(): void
    {
        // USD 2.20 at ₦1,500 = ₦3,300: below the ₦3,400 paid, so it registers.
        $usd = CostAmount::ofMinor(CostCurrency::USD, 220);
        $this->costs->saveSnapshot('go54', new TldCostList([new TldCost(new TldName('com.ng'), $usd, $usd, null, null, 1, 5, 'active')], [], 'live'), null, new \DateTimeImmutable('2026-12-11T00:00:00Z'));

        self::assertSame(JobOutcome::SUCCEEDED, $this->handler([JobOutcome::succeeded()])->run(self::job())->result);
    }

    public function testNoCostOrNoRatesIsAHoldToo(): void
    {
        $this->line = self::line(domain: 'example.ng');
        $outcome = $this->handler()->run(self::job());
        self::assertSame('cost_unknown', $outcome->code);

        $this->line = self::line();
        $this->rates->sets = [];
        self::assertSame('cost_unknown', $this->handler()->run(self::job())->code);
        self::assertSame([], $this->registered);
        self::assertCount(2, $this->audit->events);
        self::assertArrayNotHasKey('cost_minor', $this->audit->events[0]->details);
    }

    public function testAnApprovedPriceSkipsOnlyTheLossGuard(): void
    {
        // PV-28: staff approved this job's price; the cost is still above the price paid.
        $this->cost('go54', 'com.ng', 350_000);
        $approved = new ClaimedJob('job1', 'o1', 1, JobKind::DomainRegister, 1, false, str_repeat('a', 32), lossApproved: true);

        self::assertSame(JobOutcome::SUCCEEDED, $this->handler([JobOutcome::succeeded()])->run($approved)->result);
        self::assertCount(1, $this->registered);
        self::assertSame([], $this->audit->types(), 'no new hold is recorded');

        // Every other check still runs.
        $this->line = self::line(years: 2);
        self::assertSame('period_unsupported', $this->handler()->run($approved)->code);
    }

    public function testAPremiumNameIsNotBoughtAndHoldsForStaff(): void
    {
        // PV-73, PV-T48: the registry made the name premium after checkout.
        $this->answer = new AvailabilityAnswer('available', true, CostAmount::ofMinor(CostCurrency::USD, 19_500));
        $outcome = $this->handler()->run(self::job());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'premium_name'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->registered);
        self::assertSame([AuditEventType::PROVISIONING_PREMIUM_HOLD], $this->audit->types());
        $details = $this->audit->events[0]->details;
        self::assertSame(['order_id' => 'o1', 'line_no' => 1, 'registrar' => 'go54', 'extension' => 'com.ng', 'premium_currency' => 'usd', 'premium_minor' => 19_500], $details);
        self::assertStringNotContainsString('Lovelace', (string) json_encode($details));

        // Premium whatever the status, and without a price.
        $this->answer = new AvailabilityAnswer('taken', true);
        self::assertSame('premium_name', $this->handler()->run(self::job())->code);
        self::assertArrayNotHasKey('premium_minor', $this->audit->events[1]->details);
    }

    public function testAnApprovedPriceDoesNotSkipThePremiumCheck(): void
    {
        // PV-71: a staff price approval skips only the loss guard.
        $this->cost('go54', 'com.ng', 350_000);
        $this->answer = new AvailabilityAnswer('available', true);
        $approved = new ClaimedJob('job1', 'o1', 1, JobKind::DomainRegister, 1, false, str_repeat('a', 32), lossApproved: true);

        self::assertSame('premium_name', $this->handler()->run($approved)->code);
        self::assertSame([], $this->registered);
    }

    public function testATakenOrUnavailableNameFailsWithoutAnyRegistrarWrite(): void
    {
        // PV-74, PV-T49: failed (refunded by PV-33), and never looked up in our account.
        $this->answer = new AvailabilityAnswer('taken');
        $taken = $this->handler()->run(self::job());
        self::assertSame([JobOutcome::FAILED, 'domain_taken', false], [$taken->result, $taken->code, $taken->uncertain]);

        $this->answer = new AvailabilityAnswer('unavailable');
        $unavailable = $this->handler()->run(self::job());
        self::assertSame([JobOutcome::FAILED, 'domain_unavailable'], [$unavailable->result, $unavailable->code]);

        self::assertSame([], $this->registered);
        self::assertSame([], $this->found);
        self::assertSame([], $this->recorded);
    }

    public function testNoClearAnswerNeverRegisters(): void
    {
        // PV-75, PV-T50.
        $cases = [
            [AvailabilityAnswer::failed('transport'), JobOutcome::RETRY, 'availability_unknown'],
            [new RegistrarUnavailable('transport'), JobOutcome::RETRY, 'availability_unknown'],
            [new RegistrarUnavailable('rate_limited'), JobOutcome::RETRY, 'availability_unknown'],
            [new RegistrarUnavailable('malformed'), JobOutcome::RETRY, 'availability_unknown'],
            [new RegistrarUnavailable('credential_missing'), JobOutcome::NEEDS_STAFF, 'credential_missing'],
            [new RegistrarUnavailable('unauthorised'), JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'],
            [new RegistrarUnavailable('credential_invalid'), JobOutcome::NEEDS_STAFF, 'registrar_unauthorised'],
            [new \InvalidArgumentException('bad list'), JobOutcome::RETRY, 'availability_unknown'],
            [null, JobOutcome::NEEDS_STAFF, 'availability_unchecked'],
        ];
        foreach ($cases as $i => [$answer, $result, $code]) {
            $this->answer = $answer;
            $outcome = $this->handler()->run(self::job());
            self::assertSame([$result, $code, false], [$outcome->result, $outcome->code, $outcome->uncertain], (string) $i);
        }

        $this->checkConnected = false;
        $this->answer = new AvailabilityAnswer('available');
        self::assertSame('availability_unchecked', $this->handler()->run(self::job())->code);
        self::assertSame([], $this->registered);
        self::assertSame([], $this->audit->types());
    }

    private const array OURS = ['ns1.paxofi.cloud', 'ns2.paxofi.cloud', 'ns3.paxofi.cloud'];

    public function testWithOurNameServersTheZoneIsCreatedBeforeTheDomainIsBought(): void
    {
        // ADR-003 rule 7, DM-16: the domain resolves from its first minute.
        $zones = new ScriptedDnsZones(false, []);
        $outcome = $this->handler([JobOutcome::succeeded('12345')], [], self::OURS, $zones)->run(self::job());

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame(['example.com.ng'], $zones->zonesCreated);
        self::assertSame(self::OURS, $this->registered[0]->nameServers);
        self::assertSame([], $zones->zonesDeleted);
        self::assertCount(1, $this->recorded);
    }

    public function testOtherNameServersNeedNoZone(): void
    {
        $zones = new ScriptedDnsZones(false, []);
        $outcome = $this->handler([JobOutcome::succeeded('12345')], [], ['ns1.example.net', 'ns2.example.net'], $zones)->run(self::job());

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame([], $zones->zonesCreated);
    }

    public function testWithoutOurDnsServersNothingIsBought(): void
    {
        $outcome = $this->handler([], [], self::OURS)->run(self::job());

        self::assertSame([JobOutcome::NEEDS_STAFF, 'dns_unavailable'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->registered);

        // The simulator serves simulated registrars only; a real registrar never gets it.
        $outcome = $this->handler([], [], self::OURS, new ScriptedDnsZones(true, []))->run(self::job());
        self::assertSame('dns_unavailable', $outcome->code);
        self::assertSame([], $this->registered);
    }

    public function testAZoneThatIsNotCreatedStopsTheRegistration(): void
    {
        $pending = $this->handler([], [], self::OURS, new ScriptedDnsZones(false, [], JobOutcome::retry('provider_unavailable')))->run(self::job());
        self::assertSame([JobOutcome::RETRY, 'dns_zone_pending'], [$pending->result, $pending->code]);
        self::assertFalse($pending->uncertain, 'nothing reached the registrar');

        $failed = $this->handler([], [], self::OURS, new ScriptedDnsZones(false, [], JobOutcome::needsStaff('zone_invalid')))->run(self::job());
        self::assertSame([JobOutcome::NEEDS_STAFF, 'dns_zone_failed'], [$failed->result, $failed->code]);

        self::assertSame([], $this->registered);
        self::assertSame([AuditEventType::DOMAIN_DNS_ZONE_NOT_CREATED, AuditEventType::DOMAIN_DNS_ZONE_NOT_CREATED], $this->audit->types());
    }

    public function testARefusedNameHasItsNewZoneRemoved(): void
    {
        $zones = new ScriptedDnsZones(false, []);
        $outcome = $this->handler([JobOutcome::failed('registrar_refused')], [], self::OURS, $zones)->run(self::job());

        self::assertSame(JobOutcome::FAILED, $outcome->result);
        self::assertSame(['example.com.ng'], $zones->zonesDeleted);
        self::assertSame([], $this->audit->types());

        $stuck = new ScriptedDnsZones(false, [], null, JobOutcome::retry('provider_unavailable'));
        $this->handler([JobOutcome::failed('registrar_refused')], [], self::OURS, $stuck)->run(self::job());
        self::assertSame([AuditEventType::DOMAIN_DNS_ZONE_LEFT], $this->audit->types(), 'a zone that could not be removed is recorded for staff');
    }

    /** PV-400: a name another customer once had here is bought with an empty zone, or not at all. */
    public function testTheEarlierHoldersZoneIsRemovedBeforeTheNameIsBought(): void
    {
        $clock = new MutableClock(new \DateTimeImmutable('2027-02-01T09:00:00Z'));
        $store = new InMemoryZoneCleanupStore();
        $leftovers = new LeftoverZones($store, AuditFixtures::trail(new InMemoryAuditLog()), $clock);
        $earlier = static fn (bool $left): DepartedZone => new DepartedZone(str_repeat('9', 32), str_repeat('8', 32), 'example.com.ng', false, $clock->now()->modify('-2 days'), $left, false);

        $store->depart($earlier(false));
        $zones = new ScriptedDnsZones(false, []);
        $held = $this->handler([], [], self::OURS, $zones, leftovers: $leftovers)->run(self::job());
        self::assertSame([JobOutcome::NEEDS_STAFF, 'dns_zone_in_use'], [$held->result, $held->code]);
        self::assertSame([[], [], []], [$zones->zonesDeleted, $zones->zonesCreated, $this->registered]);

        $store->departures = [];
        $store->depart($earlier(true));
        $stuck = $this->handler([], [], self::OURS, new ScriptedDnsZones(false, [], deleteZone: JobOutcome::retry('transport')), leftovers: $leftovers)->run(self::job());
        self::assertSame([JobOutcome::RETRY, 'dns_zone_pending'], [$stuck->result, $stuck->code]);
        self::assertSame([], $this->registered);

        self::assertSame(JobOutcome::SUCCEEDED, $this->handler([JobOutcome::succeeded('12345')], [], self::OURS, $zones, leftovers: $leftovers)->run(self::job())->result);
        self::assertSame([['example.com.ng'], ['example.com.ng']], [$zones->zonesDeleted, $zones->zonesCreated]);
    }

    public function testAZoneOfADomainHeldWithUsIsNeverRemoved(): void
    {
        $this->held = true;
        $zones = new ScriptedDnsZones(false, []);
        $this->handler([JobOutcome::failed('registrar_refused')], [], self::OURS, $zones)->run(self::job());

        self::assertSame([], $zones->zonesDeleted);
    }

    /** PV-395, PV-396: the record says which domains use our name servers, and whether they still have to be set. */
    public function testTheRecordSaysWhetherOurNameServersWereSet(): void
    {
        $zones = new ScriptedDnsZones(false, []);
        $this->handler([JobOutcome::succeeded('12345')], [], self::OURS, $zones)->run(self::job());
        $this->handler([], [JobOutcome::succeeded()], self::OURS, $zones)->run(self::job(uncertain: true));
        $this->handler([JobOutcome::succeeded('12345')], [], ['ns1.example.net', 'ns2.example.net'], $zones)->run(self::job());
        $this->handler([JobOutcome::succeeded('12345')])->run(self::job());

        self::assertSame([self::OURS, self::OURS, null, null], array_map(static fn (RegisteredDomain $d): ?array => $d->ourNameServers, $this->recorded));
        self::assertSame([true, false], array_map(static fn (RegisteredDomain $d): bool => $d->nameServersSet, array_slice($this->recorded, 0, 2)), 'a domain found by a lookup gets them right after');
    }

    public function testARetryOrAnUncertainJobKeepsTheZone(): void
    {
        $zones = new ScriptedDnsZones(false, []);
        self::assertSame(JobOutcome::RETRY, $this->handler([JobOutcome::retryUncertain('transport')], [], self::OURS, $zones)->run(self::job())->result);
        self::assertSame(JobOutcome::SUCCEEDED, $this->handler([], [JobOutcome::succeeded()], self::OURS, $zones)->run(self::job(uncertain: true))->result);

        self::assertSame(['example.com.ng'], $zones->zonesCreated, 'an uncertain job only looks up');
        self::assertSame([], $zones->zonesDeleted);
    }

    public function testTheCheckWaitsBehindTheBreakerOfTheRegistrarThatAnswersIt(): void
    {
        // PV-288, PV-289, PV-T141: go54 holds the line, but DomainNameAPI answers the check, so its breaker decides.
        $circuit = new RecordingCircuit(['domainnameapi' => 300]);
        $outcome = $this->handler(circuit: $circuit)->run(self::job());

        self::assertSame([JobOutcome::DEFERRED, 'circuit_open', false], [$outcome->result, $outcome->code, $outcome->uncertain]);
        self::assertSame(300 + CircuitBreakingRegistrar::MAX_SPREAD_SECONDS, $outcome->deferSeconds);
        self::assertSame([], $this->checked, 'nothing is asked while the breaker is open');
        self::assertSame([], $this->registered);
        self::assertSame([], $circuit->records, 'a deferral is not a result');

        // Another registrar's open breaker does not hold the check back.
        $other = new RecordingCircuit(['go54' => 300]);
        $this->handler([JobOutcome::succeeded('ref-1')], circuit: $other)->run(self::job());
        self::assertSame([['example.com.ng']], $this->checked);
        self::assertSame(['domainnameapi-check', JobOutcome::SUCCEEDED, null], $other->records[0]);
    }

    public function testOutagesCountAgainstTheBreakerButCredentialProblemsDoNot(): void
    {
        // PV-290: the job's own outcome is unchanged; only what the breaker hears is new.
        $cases = [
            [new RegistrarUnavailable('transport'), 'transport'],
            [new RegistrarUnavailable('provider_error'), 'registrar_error'],
            [new RegistrarUnavailable('rate_limited'), 'rate_limited'],
            [new RegistrarUnavailable('malformed'), 'reply_unreadable'],
            [new RegistrarUnavailable('credential_missing'), null],
            [new RegistrarUnavailable('credential_invalid'), null],
            [new RegistrarUnavailable('unauthorised'), null],
            [new \InvalidArgumentException('bad list'), null],
        ];
        foreach ($cases as $i => [$failure, $code]) {
            $this->answer = $failure;
            $circuit = new RecordingCircuit();
            $this->handler(circuit: $circuit)->run(self::job());
            $expected = $code === null ? [] : [['domainnameapi-check', JobOutcome::RETRY, $code], ['domainnameapi', JobOutcome::RETRY, $code]];
            self::assertSame($expected, $circuit->records, (string) $i);
        }

        // Any answer counts as answered: unknown, taken, or none for the name.
        foreach ([AvailabilityAnswer::failed('transport'), new AvailabilityAnswer('taken'), null] as $i => $answer) {
            $this->answer = $answer;
            $circuit = new RecordingCircuit();
            $this->handler(circuit: $circuit)->run(self::job());
            self::assertSame([['domainnameapi-check', JobOutcome::SUCCEEDED, null], ['domainnameapi', JobOutcome::SUCCEEDED, null]], $circuit->records, 'answer ' . $i);
        }
        self::assertSame([], $this->registered);
    }
}
