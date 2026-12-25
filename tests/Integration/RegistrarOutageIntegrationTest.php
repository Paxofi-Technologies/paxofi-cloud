<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\Registration\CircuitBreakingRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegisterHandler;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\RegisteredDomain;
use PaxofiCloud\Application\Provisioning\Registration\RegistrarCircuit;
use PaxofiCloud\Application\Provisioning\Registration\RegistrarFailover;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationStore;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Bootstrap\AppFactory;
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
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\PricingFixtures;
use PaxofiCloud\Tests\Support\RecordingLogger;

/**
 * Registrar outages from end to end with the real breaker on Redis, the real
 * failover and the real registration handler together (THREAT-MODEL-PROVISIONING.md
 * section 4.45, PV-T164, PV-T165). Only the registrars' answers are scripted.
 */
final class RegistrarOutageIntegrationTest extends IntegrationTestCase
{
    private const string NOW = '2026-12-24T12:00:00Z';
    private const array REGISTRARS = ['domainnameapi', 'namecheap', 'dynadot', 'go54', 'spaceship'];

    private RedisClient $redis;
    private InMemoryAuditLog $audit;
    private RegistrarCircuit $circuit;
    private InMemoryDomainCostStore $costs;
    /** @var list<string> registrars whose register call times out */
    public array $buyingDown = [];
    /** @var list<string> registrars whose name check times out */
    public array $checkDown = [];
    /** @var array<string, AvailabilityAnswer> registrar => its answer, else available */
    public array $answers = [];
    /** @var list<string> every call made, "check:registrar", "register:registrar" or "find:registrar" */
    public array $calls = [];
    /** @var array<string, list<array{string, string}>> order => moves, from and to */
    public array $moves = [];
    public string $registrar = 'domainnameapi';
    public string $domain = 'example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->redis = Resolve::get(AppFactory::create(self::basePath())->container(), RedisClient::class);
        $this->clear();
        $this->audit = new InMemoryAuditLog();
        $this->circuit = new RegistrarCircuit($this->redis, $this->trail(), new RecordingLogger());
        $this->costs = new InMemoryDomainCostStore();
        $usd = CostAmount::ofMinor(CostCurrency::USD, 200);
        foreach (self::REGISTRARS as $registrar) {
            $this->costs->saveSnapshot($registrar, new TldCostList([
                new TldCost(new TldName('com'), $usd, $usd, null, null, 1, 10, 'active'),
                new TldCost(new TldName('ng'), $usd, $usd, null, null, 1, 10, 'active'),
            ], [], 'live'), null, new \DateTimeImmutable('2026-12-24T00:00:00Z'));
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->redis)) {
            $this->clear();
        }
        parent::tearDown();
    }

    private function clear(): void
    {
        foreach (self::REGISTRARS as $registrar) {
            foreach (['', '-register', '-check'] as $operation) {
                foreach (['open', 'failures', 'probe', 'level'] as $name) {
                    $this->redis->delete('pc:circuit:registrar:' . $registrar . $operation . ':' . $name);
                }
            }
        }
    }

    /** The pause of every open breaker is over. */
    private function pauseEnds(): void
    {
        foreach (self::REGISTRARS as $registrar) {
            foreach (['', '-register', '-check'] as $operation) {
                $this->redis->delete('pc:circuit:registrar:' . $registrar . $operation . ':open');
            }
        }
    }

    private function trail(): AuditTrail
    {
        return new AuditTrail($this->audit, new FixedClock(new \DateTimeImmutable(self::NOW)), new RecordingLogger());
    }

    private function store(): RegistrationStore
    {
        return new class ($this) implements RegistrationStore {
            public function __construct(private RegistrarOutageIntegrationTest $test)
            {
            }

            public function line(string $orderId, int $lineNo): RegistrationLine
            {
                $moves = $this->test->moves[$orderId] ?? [];
                $registrar = $moves === [] ? $this->test->registrar : $moves[count($moves) - 1][1];

                return new RegistrationLine($orderId, $lineNo, 'acct1', $this->test->domain, 1, 340_000, Currency::NGN, $registrar, 'Ada Obi', null, '1 Marina Road', null, 'Lagos', 'Lagos', '100001', 'NG', '+2348012345678', 'owner@example.com', WhoisPrivacy::Private);
            }

            public function record(RegisteredDomain $domain): void
            {
            }

            public function nameHeld(string $name): bool
            {
                return false;
            }

            public function failedOverFrom(string $orderId, int $lineNo): array
            {
                return array_map(static fn (array $move): string => $move[0], $this->test->moves[$orderId] ?? []);
            }

            public function recordFailover(string $orderId, int $lineNo, string $from, string $to, int $costMinor, \DateTimeImmutable $at): bool
            {
                $this->test->moves[$orderId][] = [$from, $to];

                return true;
            }
        };
    }

    private function registrarFor(string $provider): DomainRegistrar
    {
        return new class ($this, $provider) implements DomainRegistrar {
            public function __construct(private RegistrarOutageIntegrationTest $test, private string $provider)
            {
            }

            public function provider(): string
            {
                return $this->provider;
            }

            public function simulated(): bool
            {
                return false;
            }

            public function register(RegistrationRequest $request): JobOutcome
            {
                $this->test->calls[] = 'register:' . $this->provider;

                return in_array($this->provider, $this->test->buyingDown, true) ? JobOutcome::retryUncertain('transport') : JobOutcome::succeeded('ref-' . $this->provider);
            }

            public function find(string $domain): JobOutcome
            {
                $this->test->calls[] = 'find:' . $this->provider;

                return JobOutcome::retryUncertain('registration_unconfirmed');
            }
        };
    }

    private function check(string $provider): AvailabilityChecker
    {
        return new class ($this, $provider) implements AvailabilityChecker {
            public function __construct(private RegistrarOutageIntegrationTest $test, private string $provider)
            {
            }

            public function checkAvailability(array $domains): array
            {
                $this->test->calls[] = 'check:' . $this->provider;
                if (in_array($this->provider, $this->test->checkDown, true)) {
                    throw new RegistrarUnavailable('transport');
                }

                return [$domains[0] => $this->test->answers[$this->provider] ?? new AvailabilityAnswer('available')];
            }
        };
    }

    /** One attempt at an order; each order is its own job. */
    private function attempt(string $order, bool $uncertain = false): JobOutcome
    {
        $rates = new InMemoryFxRateStore();
        $rates->record(PricingFixtures::rates('1500'), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-24T00:00:00Z'));
        $clock = new FixedClock(new \DateTimeImmutable(self::NOW));
        $live = array_fill_keys(self::REGISTRARS, 'live');
        $registrars = array_map(fn (string $provider): DomainRegistrar => new CircuitBreakingRegistrar($this->registrarFor($provider), $this->circuit), self::REGISTRARS);
        $handler = new DomainRegisterHandler(
            $this->store(),
            $registrars,
            $this->costs,
            $live,
            $rates,
            [],
            $this->trail(),
            $clock,
            $this->check('domainnameapi'),
            new FixedOrderLevels(),
            [],
            $this->circuit,
            static fn (int $min, int $max): int => $min,
            new RegistrarFailover($this->store(), $this->circuit, $this->costs, $live, $rates, $this->trail(), $clock, new FixedOrderLevels()),
            ['namecheap' => $this->check('namecheap'), 'dynadot' => $this->check('dynadot'), 'spaceship' => $this->check('spaceship')],
        );
        $this->calls = [];

        return $handler->run(new ClaimedJob('job-' . $order, $order, 1, JobKind::DomainRegister, 1, $uncertain, str_repeat('a', 32)));
    }

    private function failOrders(int $count): void
    {
        for ($i = 1; $i <= $count; ++$i) {
            self::assertSame(JobOutcome::RETRY, $this->attempt('early' . $i)->result);
            self::assertSame([], $this->moves, 'nothing moves before the breaker opens');
        }
    }

    public function testWithDomainNameApiWhollyDownAnOrderCompletesAtNamecheap(): void
    {
        $this->checkDown = $this->buyingDown = ['domainnameapi'];
        $this->failOrders(RegistrarCircuit::FAILURES_TO_OPEN);

        self::assertSame(JobOutcome::SUCCEEDED, $this->attempt('o1')->result);
        self::assertSame(['check:namecheap', 'register:namecheap'], $this->calls, 'the registrar that is down is not asked at all');
        self::assertSame([['domainnameapi', 'namecheap']], $this->moves['o1']);
    }

    public function testFailedRegistrationsOpenTheBreakerThoughChecksAndLookupsAnswer(): void
    {
        $this->buyingDown = ['domainnameapi'];
        for ($i = 1; $i <= RegistrarCircuit::FAILURES_TO_OPEN; ++$i) {
            self::assertSame('transport', $this->attempt('early' . $i)->code);
            if ($i < RegistrarCircuit::FAILURES_TO_OPEN) {
                // The uncertain job looks the name up, and the registrar answers.
                self::assertSame('registration_unconfirmed', $this->attempt('early' . $i, uncertain: true)->code);
            }
        }

        self::assertSame(JobOutcome::SUCCEEDED, $this->attempt('o1')->result);
        self::assertSame(['check:namecheap', 'register:namecheap'], $this->calls);
        $opened = array_values(array_filter($this->audit->events, static fn ($event): bool => $event->type === AuditEventType::PROVISIONING_CIRCUIT_OPENED));
        self::assertCount(1, $opened);
        self::assertSame(['registrar' => 'domainnameapi', 'open_seconds' => 300, 'level' => 1, 'operation' => 'register'], $opened[0]->details);

        // PV-314: an order that may have been registered stays, and only looks the name up.
        self::assertSame('registration_unconfirmed', $this->attempt('early1', uncertain: true)->code);
        self::assertSame(['find:domainnameapi'], $this->calls);
        self::assertArrayNotHasKey('early1', $this->moves);
    }

    public function testARecoveredRegistrarIsTriedOnceAndThenUsedAgain(): void
    {
        $this->checkDown = $this->buyingDown = ['domainnameapi'];
        $this->failOrders(RegistrarCircuit::FAILURES_TO_OPEN);
        $this->pauseEnds();
        $this->checkDown = $this->buyingDown = [];

        foreach (['o1', 'o2'] as $order) {
            self::assertSame(JobOutcome::SUCCEEDED, $this->attempt($order)->result);
            self::assertSame(['check:domainnameapi', 'register:domainnameapi'], $this->calls);
        }
        self::assertSame([], $this->moves);
        self::assertSame(CircuitState::Closed, $this->circuit->state('domainnameapi-check'));
    }

    public function testWhileOneOrderTriesTheRegistrarTheOthersWaitAndDoNotMove(): void
    {
        $this->buyingDown = ['domainnameapi'];
        $this->failOrders(RegistrarCircuit::FAILURES_TO_OPEN);
        $this->pauseEnds();
        self::assertSame(0, $this->circuit->wait('domainnameapi-register'), 'another worker holds the probe');

        $outcome = $this->attempt('o1');

        self::assertSame([JobOutcome::DEFERRED, 'circuit_open'], [$outcome->result, $outcome->code]);
        self::assertGreaterThanOrEqual(RegistrarCircuit::HALF_OPEN_DEFER_SECONDS, $outcome->deferSeconds);
        self::assertLessThanOrEqual(RegistrarCircuit::HALF_OPEN_DEFER_SECONDS + CircuitBreakingRegistrar::MAX_SPREAD_SECONDS, $outcome->deferSeconds);
        self::assertSame([], $this->moves);
    }

    public function testWhenTheNextRegistrarFailsTooTheOrderMovesOnPastGo54(): void
    {
        $this->checkDown = $this->buyingDown = ['domainnameapi', 'namecheap', 'dynadot'];
        $this->failOrders(RegistrarCircuit::FAILURES_TO_OPEN);
        for ($i = 0; $i < 2 * RegistrarCircuit::FAILURES_TO_OPEN; ++$i) {
            self::assertSame('availability_unknown', $this->attempt('o1')->code, 'attempt ' . $i);
        }

        self::assertSame(JobOutcome::SUCCEEDED, $this->attempt('o1')->result);
        self::assertSame(['check:spaceship', 'register:spaceship'], $this->calls, 'PV-377: go54 cannot check names');
        self::assertSame([['domainnameapi', 'namecheap'], ['namecheap', 'dynadot'], ['dynadot', 'spaceship']], $this->moves['o1']);
    }

    public function testANameTakenOrPremiumAtTheNewRegistrarIsNeverBought(): void
    {
        $this->checkDown = ['domainnameapi'];
        $this->failOrders(RegistrarCircuit::FAILURES_TO_OPEN);

        $this->answers['namecheap'] = new AvailabilityAnswer('taken');
        self::assertSame([JobOutcome::FAILED, 'domain_taken'], [($o = $this->attempt('o1'))->result, $o->code]);
        $this->answers['namecheap'] = new AvailabilityAnswer('available', true);
        self::assertSame([JobOutcome::NEEDS_STAFF, 'premium_name'], [($o = $this->attempt('o2'))->result, $o->code]);
        $this->answers['namecheap'] = AvailabilityAnswer::unknown();
        self::assertSame([JobOutcome::RETRY, 'availability_unknown'], [($o = $this->attempt('o3'))->result, $o->code]);
        self::assertSame(['check:namecheap'], $this->calls);
    }

    public function testAnOrderPlacedAtNamecheapAsksNamecheapWhenTheDefaultCheckFails(): void
    {
        $this->registrar = 'namecheap';
        self::assertSame(JobOutcome::SUCCEEDED, $this->attempt('o1')->result);
        self::assertSame(['check:domainnameapi', 'register:namecheap'], $this->calls, 'PV-378: the default check comes first');

        $this->checkDown = ['domainnameapi'];
        self::assertSame(JobOutcome::SUCCEEDED, $this->attempt('o2')->result);
        self::assertSame(['check:domainnameapi', 'check:namecheap', 'register:namecheap'], $this->calls);
        self::assertSame([], $this->moves);
    }

    public function testANigerianNameWaitsWhenItsCheckIsDown(): void
    {
        $this->registrar = 'go54';
        $this->domain = 'example.ng';
        $this->checkDown = ['domainnameapi'];
        $this->failOrders(RegistrarCircuit::FAILURES_TO_OPEN);

        self::assertSame('circuit_open', $this->attempt('o1')->code);
        self::assertSame([[], []], [$this->calls, $this->moves]);
    }
}
