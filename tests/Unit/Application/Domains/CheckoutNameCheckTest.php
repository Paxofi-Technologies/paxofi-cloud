<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains;

use PaxofiCloud\Application\Contracts\AvailabilityChecker;
use PaxofiCloud\Application\Contracts\DnsProbe;
use PaxofiCloud\Application\Contracts\WhoisLookup;
use PaxofiCloud\Application\Domains\CheckoutNameCheck;
use PaxofiCloud\Application\Domains\RegistrarCheck;
use PaxofiCloud\Application\Domains\RegistrarCheckHealth;
use PaxofiCloud\Application\Domains\RegistrarCheckWorker;
use PaxofiCloud\Application\Domains\WhoisAvailability;
use PaxofiCloud\Application\Domains\WhoisServerDirectory;
use PaxofiCloud\Application\Extensions\ExtensionQuotes;
use PaxofiCloud\Application\Operations\Switches\OrderLevel;
use PaxofiCloud\Application\Provisioning\Registration\FailoverRules;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Domain\Money\BasisPoints;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\DomainPricingSettings;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Pricing\Markup;
use PaxofiCloud\Domain\Pricing\RoundingStep;
use PaxofiCloud\Domain\Registrar\AvailabilityAnswer;
use PaxofiCloud\Tests\Support\FixedOrderLevels;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryExtensionSettingsStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\InMemoryRedis;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\PricingFixtures;
use PaxofiCloud\Tests\Support\RecordingCircuit;
use PaxofiCloud\Tests\Support\ScriptedPriceFeed;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-COMMERCE.md CD-31, C-51 to C-54. Test numbers and names only. */
final class CheckoutNameCheckTest extends TestCase
{
    private const string AVAILABLE = 'available';
    private const string DOWN = 'transport';

    private InMemoryRedis $redis;
    private InMemoryDomainCostStore $costs;
    private RecordingCircuit $circuit;
    private MutableClock $clock;
    /** @var list<string> registrar: names */
    public array $asked = [];
    /** @var array<string, OrderLevel> */
    private array $levels = ['namecheap' => OrderLevel::Backup, 'dynadot' => OrderLevel::Backup, 'spaceship' => OrderLevel::Backup];

    protected function setUp(): void
    {
        $this->redis = new InMemoryRedis();
        $this->costs = new InMemoryDomainCostStore();
        $this->circuit = new RecordingCircuit();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-26T12:00:00Z'));
        // DomainNameAPI sells .com at $10 + 20%; go54 sells .ng.
        ScriptedPriceFeed::saveSplit($this->costs, ['com' => 1000, 'ng' => 900], new \DateTimeImmutable('2026-12-26T02:30:00Z'));
        foreach (['namecheap' => 1100, 'dynadot' => 1100, 'spaceship' => 1100] as $registrar => $cents) {
            $this->cost($registrar, $cents);
        }
    }

    private function cost(string $registrar, int $cents, string $at = '2026-12-26T02:30:00Z'): void
    {
        $this->costs->saveSnapshot($registrar, ScriptedPriceFeed::list(['com' => $cents, 'ng' => 100]), null, new \DateTimeImmutable($at));
    }

    /** @param string|array<string, AvailabilityAnswer> $reply a status for every name, a failure reason, or fixed answers */
    private function checker(string $registrar, string|array $reply): AvailabilityChecker
    {
        return new class ($this, $registrar, $reply) implements AvailabilityChecker {
            /** @param string|array<string, AvailabilityAnswer> $reply */
            public function __construct(private CheckoutNameCheckTest $test, private string $registrar, private string|array $reply)
            {
            }

            public function checkAvailability(array $domains): array
            {
                $this->test->asked[] = $this->registrar . ': ' . implode(' ', $domains);
                if (is_array($this->reply)) {
                    return $this->reply;
                }
                if (!in_array($this->reply, AvailabilityAnswer::STATUSES, true)) {
                    throw new RegistrarUnavailable($this->reply);
                }

                return array_fill_keys($domains, new AvailabilityAnswer($this->reply));
            }
        };
    }

    /**
     * @param string|array<string, AvailabilityAnswer>|null $default null: not connected
     * @param array<string, string|array<string, AvailabilityAnswer>> $backups
     */
    private function check(string|array|null $default, array $backups = [], ?DnsProbe $dns = null, ?WhoisAvailability $whois = null, int $budgetMs = CheckoutNameCheck::BUDGET_MS): CheckoutNameCheck
    {
        $settings = new InMemoryExtensionSettingsStore();
        $settings->pricing = new DomainPricingSettings(new Markup(2000), new BasisPoints(1000), new RoundingStep(1), new RoundingStep(5000));
        $rates = new InMemoryFxRateStore();
        $rates->record(PricingFixtures::rates('1500'), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-26T01:00:00Z'));
        $levels = new FixedOrderLevels($this->levels);
        $environments = array_fill_keys(['domainnameapi', 'namecheap', 'dynadot', 'go54', 'spaceship'], 'live');
        $checkers = [];
        foreach ($backups as $registrar => $reply) {
            $checkers[$registrar] = $this->checker($registrar, $reply);
        }

        return new CheckoutNameCheck(
            $default === null ? null : $this->checker('default', $default),
            $checkers,
            new ExtensionQuotes($environments, $this->costs, $settings, $rates, $this->clock, $levels),
            new FailoverRules($this->circuit, $this->costs, $environments, $rates, $this->clock, $levels),
            $this->circuit,
            $this->redis,
            $this->clock,
            $dns,
            null,
            $whois,
            null,
            new RegistrarCheckHealth($this->redis),
            $budgetMs,
        );
    }

    /** @return array{status: string, premium: bool} */
    private static function answer(string $status, bool $premium = false): array
    {
        return ['status' => $status, 'premium' => $premium];
    }

    private function whois(string $reply): WhoisAvailability
    {
        $lookup = new class ($reply) implements WhoisLookup {
            public function __construct(private string $reply)
            {
            }

            public function query(string $server, string $query): string
            {
                return $server === WhoisServerDirectory::IANA ? "whois: whois.nic.test.example\n" : $this->reply;
            }
        };
        $limiter = new ScriptedRateLimiter();

        return new WhoisAvailability($lookup, new WhoisServerDirectory($lookup, $this->redis, $limiter), $limiter);
    }

    public function testTheDefaultCheckAnswersAndNoBackupIsAsked(): void
    {
        $answers = $this->check(['a.com' => new AvailabilityAnswer('available'), 'b.com' => new AvailabilityAnswer('available', true)], ['namecheap' => self::AVAILABLE])->check(['a.com', 'b.com'], Currency::NGN);

        self::assertSame(['a.com' => self::answer('available'), 'b.com' => self::answer('available', true)], $answers);
        self::assertSame(['default: a.com b.com'], $this->asked);
        self::assertSame([['domainnameapi-checkout', 'succeeded', null]], $this->circuit->records);
    }

    public function testAPublicLookupNeverSaysAvailableButMaySayTaken(): void
    {
        $free = $this->check(self::DOWN, whois: $this->whois("No match for a.com\n"))->check(['a.com'], Currency::NGN);
        self::assertSame(['a.com' => self::answer('try_later')], $free, 'C-51: WHOIS cannot see premium names');

        $taken = $this->check(self::DOWN, whois: $this->whois("Domain Name: a.com\n"))->check(['a.com'], Currency::NGN);
        self::assertSame(['a.com' => self::answer('taken')], $taken);
    }

    public function testNameServersProveANameTakenWithoutAskingAnyone(): void
    {
        $dns = new class () implements DnsProbe {
            public function hasNameservers(string $domain): bool
            {
                return true;
            }
        };

        self::assertSame(['a.com' => self::answer('taken')], $this->check(self::AVAILABLE, dns: $dns)->check(['a.com'], Currency::NGN));
        self::assertSame([], $this->asked);
    }

    public function testBackupsAnswerOneNameAtATimeInTheCeoOrderDuringAnOutage(): void
    {
        $answers = $this->check(self::DOWN, ['spaceship' => self::AVAILABLE, 'dynadot' => self::AVAILABLE, 'namecheap' => self::DOWN])->check(['a.com', 'b.com'], Currency::USD);

        self::assertSame(['a.com' => self::answer('available'), 'b.com' => self::answer('available')], $answers);
        self::assertSame(['default: a.com b.com', 'namecheap: a.com', 'dynadot: a.com', 'dynadot: b.com'], $this->asked, 'a backup that failed is not asked again');
        self::assertSame(['domainnameapi-checkout', 'namecheap-checkout', 'dynadot-checkout', 'dynadot-checkout'], array_column($this->circuit->records, 0), 'C-54: only checkout breakers are touched');
        self::assertSame('transport', (new RegistrarCheckHealth($this->redis))->latest()['outcome'] ?? null);
    }

    public function testABackupsPremiumAndTakenAnswersStand(): void
    {
        $answers = $this->check(self::DOWN, ['namecheap' => ['a.com' => new AvailabilityAnswer('available', true)], 'dynadot' => self::AVAILABLE])->check(['a.com'], Currency::NGN);
        self::assertSame(['a.com' => self::answer('available', true)], $answers);

        $answers = $this->check(self::DOWN, ['namecheap' => 'taken', 'dynadot' => self::AVAILABLE])->check(['b.com'], Currency::NGN);
        self::assertSame(['b.com' => self::answer('taken')], $answers);
    }

    public function testAnUnclearBackupLeavesTheNextOneToAnswer(): void
    {
        self::assertSame(['a.com' => self::answer('available')], $this->check(self::DOWN, ['namecheap' => 'unknown', 'dynadot' => self::AVAILABLE])->check(['a.com'], Currency::NGN));
        self::assertSame(['b.com' => self::answer('unknown')], $this->check(self::DOWN, ['namecheap' => 'unknown'])->check(['b.com'], Currency::NGN));
    }

    /** @return iterable<string, array{string}> */
    public static function undeliverable(): iterable
    {
        yield 'switched off' => ['off'];
        yield 'paused' => ['paused'];
        yield 'costs more than the price' => ['dear'];
        yield 'cost too old' => ['stale'];
        yield 'register breaker open' => ['register'];
        yield 'check breaker open' => ['check'];
        yield 'registrar breaker open' => ['shared'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('undeliverable')]
    public function testABackupThatCouldNotDeliverIsNeverAsked(string $case): void
    {
        match ($case) {
            'off' => $this->levels['namecheap'] = OrderLevel::Off,
            'paused' => $this->levels['namecheap'] = OrderLevel::Paused,
            'dear' => $this->cost('namecheap', 1201),
            'stale' => $this->cost('namecheap', 1100, '2026-12-23T11:00:00Z'),
            'register' => $this->circuit = new RecordingCircuit(['namecheap-register' => 60]),
            'check' => $this->circuit = new RecordingCircuit(['namecheap-check' => 60]),
            default => $this->circuit = new RecordingCircuit(['namecheap' => 60]),
        };

        self::assertSame(['a.com' => self::answer('try_later')], $this->check(self::DOWN, ['namecheap' => self::AVAILABLE])->check(['a.com'], Currency::USD));
        self::assertSame(['default: a.com'], $this->asked, 'C-52');
    }

    public function testABackupAtExactlyThePriceMayDeliver(): void
    {
        $this->cost('namecheap', 1200);

        self::assertSame(['a.com' => self::answer('available')], $this->check(self::DOWN, ['namecheap' => self::AVAILABLE])->check(['a.com'], Currency::USD));
    }

    public function testTheQuotesOwnRegistrarIsAskedFirst(): void
    {
        $this->levels['spaceship'] = OrderLevel::On;
        $this->cost('spaceship', 800);

        $this->check(self::DOWN, ['namecheap' => self::AVAILABLE, 'spaceship' => self::AVAILABLE])->check(['a.com'], Currency::NGN);

        self::assertSame(['default: a.com', 'spaceship: a.com'], $this->asked);
    }

    public function testADefaultCheckKnownToBeDownIsSkipped(): void
    {
        foreach (['domainnameapi', 'domainnameapi-check', 'domainnameapi-checkout'] as $breaker) {
            $this->asked = [];
            $this->redis = new InMemoryRedis();
            $this->circuit = new RecordingCircuit([$breaker => 60]);

            self::assertSame(['a.com' => self::answer('available')], $this->check(self::DOWN, ['namecheap' => self::AVAILABLE])->check(['a.com'], Currency::NGN));
            self::assertSame(['namecheap: a.com'], $this->asked, $breaker);
        }
    }

    public function testARefusedKeyIsNoOutageButBackupsStillAnswer(): void
    {
        self::assertSame(['a.com' => self::answer('available')], $this->check('unauthorised', ['namecheap' => self::AVAILABLE])->check(['a.com'], Currency::NGN));
        self::assertSame(['namecheap-checkout'], array_column($this->circuit->records, 0));
    }

    public function testNigerianNamesFallBackToGo54Only(): void
    {
        $all = ['namecheap' => self::AVAILABLE, 'dynadot' => self::AVAILABLE, 'go54' => self::AVAILABLE];
        self::assertSame(['a.ng' => self::answer('available')], $this->check(self::DOWN, $all)->check(['a.ng'], Currency::NGN));
        self::assertSame(['default: a.ng', 'go54: a.ng'], $this->asked);

        $all['go54'] = 'unauthorised';
        self::assertSame(['b.ng' => self::answer('try_later')], $this->check(self::DOWN, $all)->check(['b.ng'], Currency::NGN), 'GO-15: until go54 enables its lookup');
    }

    public function testGo54IsNeverAskedAboutOtherNames(): void
    {
        $this->costs->saveSnapshot('go54', ScriptedPriceFeed::list(['com' => 500]), null, new \DateTimeImmutable('2026-12-26T03:00:00Z'));

        self::assertSame(['a.com' => self::answer('try_later')], $this->check(self::DOWN, ['go54' => self::AVAILABLE])->check(['a.com'], Currency::NGN));
        self::assertSame(['default: a.com'], $this->asked);
    }

    public function testABackupsAnswerIsRememberedForARetry(): void
    {
        $this->check(self::DOWN, ['namecheap' => self::AVAILABLE])->check(['a.com'], Currency::NGN);
        $this->asked = [];

        self::assertSame(['a.com' => self::answer('available')], $this->check(self::DOWN, ['namecheap' => self::DOWN])->check(['a.com'], Currency::NGN));
        self::assertSame(['default: a.com'], $this->asked);

        $this->levels['namecheap'] = OrderLevel::Off;
        self::assertSame(['a.com' => self::answer('try_later')], $this->check(self::DOWN, ['namecheap' => self::AVAILABLE])->check(['a.com'], Currency::NGN), 'not once it could not deliver');
    }

    public function testNothingIsAvailableWhenTimeRunsOut(): void
    {
        self::assertSame(['a.com' => self::answer('unknown')], $this->check(self::AVAILABLE, ['namecheap' => self::AVAILABLE], budgetMs: 0)->check(['a.com'], Currency::NGN));
        self::assertSame([], $this->asked);
    }

    public function testTheWorkerAnswersACheckoutJobWithTheseRules(): void
    {
        $settings = new InMemoryExtensionSettingsStore();
        $rates = new InMemoryFxRateStore();
        $web = new RegistrarCheck(new ExtensionQuotes([], $this->costs, $settings, $rates, $this->clock, new FixedOrderLevels()), $this->redis, new ScriptedRateLimiter());
        [$id] = $web->queueForCheckout(['a.com', 'a.ng'], Currency::NGN);
        self::assertSame(['checkout' => ['a.com', 'a.ng'], 'currency' => 'NGN'], json_decode((string) $this->redis->get(RegistrarCheck::jobKey($id)), true), 'names and currency only');

        $search = $this->checker('search', self::AVAILABLE);
        $check = $this->check(self::DOWN, ['namecheap' => self::AVAILABLE]);
        $worker = new RegistrarCheckWorker($this->redis, static fn (): AvailabilityChecker => $search, $settings, $rates, checkout: static fn (): CheckoutNameCheck => $check);

        self::assertSame(1, $worker->runOnce());
        self::assertSame(['a.com' => 'available', 'a.ng' => 'try_later'], array_column($web->result($id)['results'], 'status', 'domain'));
        self::assertNotContains('search: a.com a.ng', $this->asked);

        [$id] = $web->queueForCheckout(['a.com'], Currency::NGN);
        (new RegistrarCheckWorker($this->redis, static fn (): AvailabilityChecker => $search, $settings, $rates))->runOnce();
        self::assertSame(['a.com' => 'unknown'], array_column($web->result($id)['results'], 'status', 'domain'), 'without the checkout rules nothing is available');
    }
}
