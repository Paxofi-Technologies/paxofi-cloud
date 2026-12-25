<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning\Registration;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Operations\Switches\OrderLevel;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegisterHandler;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\RegisteredDomain;
use PaxofiCloud\Application\Provisioning\Registration\RegistrarFailover;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationStore;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldCostList;
use PaxofiCloud\Domain\Registrar\TldName;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\PricingFixtures;
use PaxofiCloud\Tests\Support\RecordingCircuit;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md section 4.37, PV-312 to PV-321; PV-T150 to PV-T153. */
final class RegistrarFailoverTest extends TestCase
{
    private const string NOW = '2026-12-21T09:00:00Z';

    private InMemoryDomainCostStore $costs;
    private InMemoryFxRateStore $rates;
    private InMemoryAuditLog $audit;
    private FixedClock $clock;
    /** @var list<array{string, int, string, string, int}> order, line, from, to, cost */
    public array $moves = [];
    public bool $refuseMoves = false;
    /** @var list<array{string, string}> */
    private array $told = [];
    /** @var list<string> */
    public array $calls = [];
    /** @var list<RegisteredDomain> */
    public array $recorded = [];
    public RegistrationLine $current;

    protected function setUp(): void
    {
        $this->costs = new InMemoryDomainCostStore();
        $this->rates = new InMemoryFxRateStore();
        $this->audit = new InMemoryAuditLog();
        $this->clock = new FixedClock(new \DateTimeImmutable(self::NOW));
        // $1 = ₦1,500. The customer paid ₦3,400 before tax for example.com.
        $this->rates->record(PricingFixtures::rates('1500'), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-20T00:00:00Z'));
        foreach (['domainnameapi' => 200, 'namecheap' => 210, 'dynadot' => 220, 'go54' => 150, 'spaceship' => 205] as $registrar => $cents) {
            $this->cost($registrar, 'com', $cents);
        }
        $this->current = self::line();
    }

    private function cost(string $registrar, string $tld, int $usdCents, string $fetchedAt = '2026-12-20T12:00:00Z'): void
    {
        $usd = CostAmount::ofMinor(CostCurrency::USD, $usdCents);
        $this->costs->saveSnapshot($registrar, new TldCostList([new TldCost(new TldName($tld), $usd, $usd, null, null, 1, 10, 'active')], [], 'live'), null, new \DateTimeImmutable($fetchedAt));
    }

    private static function line(string $domain = 'example.com', string $registrar = 'domainnameapi', WhoisPrivacy $privacy = WhoisPrivacy::Private): RegistrationLine
    {
        return new RegistrationLine('o1', 1, 'acct1', $domain, 1, 340_000, Currency::NGN, $registrar, 'Ada Obi', null, '1 Marina Road', null, 'Lagos', 'Lagos', null, 'NG', '+2348012345678', 'owner@example.com', $privacy);
    }

    private function store(): RegistrationStore
    {
        $test = $this;

        return new class ($test) implements RegistrationStore {
            public function __construct(private RegistrarFailoverTest $test)
            {
            }

            public function line(string $orderId, int $lineNo): RegistrationLine
            {
                return $this->test->current;
            }

            public function record(RegisteredDomain $domain): void
            {
                $this->test->recorded[] = $domain;
            }

            public function nameHeld(string $name): bool
            {
                return false;
            }

            public function failedOverFrom(string $orderId, int $lineNo): array
            {
                return array_map(static fn (array $move): string => $move[2], $this->test->moves);
            }

            public function recordFailover(string $orderId, int $lineNo, string $from, string $to, int $costMinor, \DateTimeImmutable $at): bool
            {
                if ($this->test->refuseMoves) {
                    return false;
                }
                $this->test->moves[] = [$orderId, $lineNo, $from, $to, $costMinor];

                return true;
            }
        };
    }

    /** @var array<string, OrderLevel> */
    private array $levels = [];

    /** @param array<string, int> $open */
    private function failover(array $open = ['domainnameapi' => 300]): RegistrarFailover
    {
        $environments = array_fill_keys(['domainnameapi', 'namecheap', 'dynadot', 'go54', 'spaceship'], 'live');

        return new RegistrarFailover(
            $this->store(),
            new RecordingCircuit($open),
            $this->costs,
            $environments,
            $this->rates,
            new AuditTrail($this->audit, $this->clock, new RecordingLogger()),
            $this->clock,
            new FixedOrderLevels($this->levels),
            function (string $from, string $to): void {
                $this->told[] = [$from, $to];
            },
        );
    }

    /** @return array<string, DomainRegistrar> */
    private function registrars(bool $simulated = false, string ...$providers): array
    {
        $providers = $providers === [] ? ['domainnameapi', 'namecheap', 'dynadot', 'go54', 'spaceship'] : $providers;
        $out = [];
        foreach ($providers as $provider) {
            $out[$provider] = $this->registrar($provider, $simulated);
        }

        return $out;
    }

    private function registrar(string $provider, bool $simulated): DomainRegistrar
    {
        $test = $this;

        return new class ($test, $provider, $simulated) implements DomainRegistrar {
            public function __construct(private RegistrarFailoverTest $test, private string $provider, private bool $simulated)
            {
            }

            public function provider(): string
            {
                return $this->provider;
            }

            public function simulated(): bool
            {
                return $this->simulated;
            }

            public function register(RegistrationRequest $request): JobOutcome
            {
                $this->test->calls[] = 'register:' . $this->provider;

                return JobOutcome::succeeded('ref-' . $this->provider);
            }

            public function find(string $domain): JobOutcome
            {
                $this->test->calls[] = 'find:' . $this->provider;

                return JobOutcome::retryUncertain('registration_unconfirmed');
            }
        };
    }

    public function testNothingMovesWhileTheRegistrarIsUp(): void
    {
        self::assertNull($this->failover([])->moveIfDown(self::line(), $this->registrars()));
        self::assertSame([], $this->moves);
        self::assertSame([], $this->audit->types());
    }

    public function testADownRegistrarHandsTheLineToTheNextInTheCeoOrderAndTheMoveIsRecordedFirst(): void
    {
        $moved = $this->failover()->moveIfDown(self::line(), $this->registrars());

        self::assertNotNull($moved);
        self::assertSame('namecheap', $moved->registrar, 'PV-315: Namecheap follows DomainNameAPI');
        self::assertSame(['example.com', 340_000, WhoisPrivacy::Private], [$moved->domain, $moved->priceMinor, $moved->privacy]);
        self::assertSame([['o1', 1, 'domainnameapi', 'namecheap', 315_000]], $this->moves, 'PV-318: recorded with the cost in the order currency');
        self::assertSame([AuditEventType::PROVISIONING_REGISTRAR_FAILOVER], $this->audit->types());
        self::assertSame(
            ['order_id' => 'o1', 'line_no' => 1, 'from' => 'domainnameapi', 'to' => 'namecheap', 'extension' => 'com', 'currency' => 'ngn', 'cost_minor' => 315_000, 'price_minor' => 340_000],
            $this->audit->events[0]->details,
        );
        self::assertSame([['domainnameapi', 'namecheap']], $this->told, 'PV-319: staff are told');
    }

    public function testARegistrarThatWouldCostMoreThanThePricePaidIsSkipped(): void
    {
        // PV-316, PV-T151: Namecheap at $2.40 is ₦3,600, above the ₦3,400 paid.
        $this->cost('namecheap', 'com', 240);

        self::assertSame('dynadot', $this->failover()->moveIfDown(self::line(), $this->registrars())?->registrar);
    }

    public function testNoRegistrarWithoutALossMeansTheLineWaitsWhereItIs(): void
    {
        foreach (['namecheap', 'dynadot', 'go54', 'spaceship'] as $registrar) {
            $this->cost($registrar, 'com', 500);
        }

        self::assertNull($this->failover()->moveIfDown(self::line(), $this->registrars()));
        self::assertSame([], $this->moves);
        self::assertSame([], $this->told);
    }

    public function testAPrivateLineOnlyMovesToARegistrarWithFreePrivacy(): void
    {
        // PV-315 (d), PV-T152: go54 is cheapest but has no free privacy.
        $registrars = $this->registrars(false, 'domainnameapi', 'go54');
        self::assertNull($this->failover()->moveIfDown(self::line(), $registrars));

        self::assertSame('go54', $this->failover()->moveIfDown(self::line(privacy: WhoisPrivacy::Public), $registrars)?->registrar, 'a public line may go to go54');
    }

    public function testOpenBreakersStaleCostsMissingCostsAndOtherKindsAreSkipped(): void
    {
        // Namecheap is down too; Dynadot's price list is four days old; Spaceship is simulated; DomainNameAPI is real.
        $this->cost('dynadot', 'com', 220, '2026-12-17T12:00:00Z');
        $registrars = [...$this->registrars(false, 'domainnameapi', 'namecheap', 'dynadot', 'go54'), 'spaceship' => $this->registrar('spaceship', true)];

        self::assertSame('go54', $this->failover(['domainnameapi' => 300, 'namecheap' => 60])->moveIfDown(self::line(privacy: WhoisPrivacy::Public), $registrars)?->registrar);
        $this->moves = [];

        self::assertNull($this->failover()->moveIfDown(self::line('example.org'), $this->registrars()), 'nobody has a cost for .org');
    }

    public function testALineNeverMovesBackToARegistrarItHasLeft(): void
    {
        // PV-318: it left DomainNameAPI for Namecheap, which is now down too.
        $this->moves = [['o1', 1, 'domainnameapi', 'namecheap', 315_000]];

        $moved = $this->failover(['namecheap' => 300])->moveIfDown(self::line(registrar: 'namecheap'), $this->registrars());
        self::assertSame('dynadot', $moved?->registrar);
    }

    public function testNigerianExtensionsNeverMove(): void
    {
        // PV-317, GO-13.
        $this->cost('domainnameapi', 'com.ng', 100);

        self::assertNull($this->failover(['go54' => 300])->moveIfDown(self::line('example.com.ng', 'go54'), $this->registrars()));
        self::assertSame([], $this->moves);
    }

    public function testWithoutExchangeRatesOrWhenTheMoveCannotBeRecordedNothingMoves(): void
    {
        $this->refuseMoves = true;
        self::assertNull($this->failover()->moveIfDown(self::line(), $this->registrars()));
        self::assertSame([], $this->audit->types());

        $this->refuseMoves = false;
        $this->rates = new InMemoryFxRateStore();
        self::assertNull($this->failover()->moveIfDown(self::line(), $this->registrars()));
    }

    public function testAnUnknownRegistrarOnTheLineDoesNotMove(): void
    {
        self::assertNull($this->failover(['connectreseller' => 300])->moveIfDown(self::line(registrar: 'connectreseller'), $this->registrars()));
    }

    private function handler(RegistrarFailover $failover): DomainRegisterHandler
    {
        $availability = new class () implements AvailabilityChecker {
            public function checkAvailability(array $domains): array
            {
                return [$domains[0] => new AvailabilityAnswer('available')];
            }
        };
        $environments = array_fill_keys(['domainnameapi', 'namecheap', 'dynadot', 'go54', 'spaceship'], 'live');

        return new DomainRegisterHandler(
            $this->store(),
            array_values($this->registrars()),
            $this->costs,
            $environments,
            $this->rates,
            [],
            new AuditTrail($this->audit, $this->clock, new RecordingLogger()),
            $this->clock,
            $availability,
            new FixedOrderLevels($this->levels),
            failover: $failover,
        );
    }

    private static function job(bool $uncertain = false, bool $lossApproved = false): ClaimedJob
    {
        return new ClaimedJob('job1', 'o1', 1, JobKind::DomainRegister, 1, $uncertain, str_repeat('a', 32), lossApproved: $lossApproved);
    }

    public function testTheHandlerRegistersAtTheNewRegistrarAndRecordsTheDomainThere(): void
    {
        $outcome = $this->handler($this->failover())->run(self::job());

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame(['register:namecheap'], $this->calls, 'never called the registrar that is down');
        self::assertSame('namecheap', $this->recorded[0]->registrar ?? null);
        self::assertSame('ref-namecheap', $this->recorded[0]->providerRef ?? null);
    }

    public function testAnUncertainJobNeverMoves(): void
    {
        // PV-314, PV-T150: the last attempt may have registered the name at DomainNameAPI.
        $outcome = $this->handler($this->failover())->run(self::job(uncertain: true));

        self::assertSame(JobOutcome::RETRY, $outcome->result);
        self::assertSame(['find:domainnameapi'], $this->calls);
        self::assertSame([], $this->moves);
    }

    public function testAPriceApprovalForTheOldRegistrarDoesNotSkipTheGuardAfterAMove(): void
    {
        // PV-316: the line moves to Namecheap at ₦3,150; its cost then rises before the guard reads it again.
        $failover = $this->failover();
        $this->costs = new InMemoryDomainCostStore();
        $this->cost('namecheap', 'com', 210);
        $handler = $this->handler($failover);
        $this->cost('namecheap', 'com', 300);

        $outcome = $handler->run(self::job(lossApproved: true));
        self::assertSame(JobOutcome::NEEDS_STAFF, $outcome->result);
        self::assertSame('loss_hold', $outcome->code);
        self::assertSame([], $this->calls);
    }

    /** OS-14, OS-T12: failover uses On and Backup only registrars, never Off or Paused ones. */
    public function testOnlyRegistrarsThatAreOnOrBackupReceiveAMovedLine(): void
    {
        $this->levels = ['namecheap' => OrderLevel::Off, 'dynadot' => OrderLevel::Paused, 'spaceship' => OrderLevel::Backup];
        self::assertSame('spaceship', $this->failover()->moveIfDown(self::line(), $this->registrars())?->registrar);

        $this->moves = [];
        $this->levels['spaceship'] = OrderLevel::Off;
        self::assertNull($this->failover()->moveIfDown(self::line(), $this->registrars()));
        self::assertSame([], $this->moves);
    }

    /** OS-17: a paused registrar's paid order waits where it is, even when that registrar is also down. */
    public function testAPausedRegistrarHoldsItsPaidOrders(): void
    {
        $this->levels = ['domainnameapi' => OrderLevel::Paused];
        $this->current = self::line();
        $outcome = $this->handler($this->failover())->run(self::job());

        self::assertSame([JobOutcome::DEFERRED, 'registrar_paused'], [$outcome->result, $outcome->code]);
        self::assertSame([], $this->calls);
        self::assertSame([], $this->moves);

        // An attempt that may have reached the registrar is still looked up: that never buys.
        $this->handler($this->failover())->run(self::job(uncertain: true));
        self::assertSame(['find:domainnameapi'], $this->calls);
    }

    /** OS-14: Off stops new orders only; an order already paid for completes. */
    public function testAnOffRegistrarStillCompletesPaidOrders(): void
    {
        $this->levels = ['domainnameapi' => OrderLevel::Off];
        $this->current = self::line();
        $outcome = $this->handler($this->failover([]))->run(self::job());

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame(['register:domainnameapi'], $this->calls);
    }
}
