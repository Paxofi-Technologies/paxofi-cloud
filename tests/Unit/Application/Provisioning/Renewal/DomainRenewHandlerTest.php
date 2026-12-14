<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning\Renewal;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewHandler;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalLine;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalStore;
use PaxofiCloud\Application\Provisioning\Renewal\RenewedDomain;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Pricing\CostCurrency;
use PaxofiCloud\Domain\Pricing\FxRateVerdict;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Registrar\CostAmount;
use PaxofiCloud\Domain\Registrar\TldCost;
use PaxofiCloud\Domain\Registrar\TldCostList;
use PaxofiCloud\Domain\Registrar\TldName;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FixedClock;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryDomainCostStore;
use PaxofiCloud\Tests\Support\InMemoryFxRateStore;
use PaxofiCloud\Tests\Support\PricingFixtures;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-144 to PV-147; PV-T87, PV-T88, PV-T90. */
final class DomainRenewHandlerTest extends TestCase
{
    public ?RenewalLine $line;
    /** @var list<RenewedDomain> */
    public array $recorded = [];
    /** @var list<string> */
    public array $calls = [];
    private InMemoryDomainCostStore $costs;
    private InMemoryFxRateStore $rates;
    private InMemoryAuditLog $audit;

    protected function setUp(): void
    {
        $this->line = self::line();
        $this->costs = new InMemoryDomainCostStore();
        $this->rates = new InMemoryFxRateStore();
        $this->audit = new InMemoryAuditLog();
        $this->rates->record(PricingFixtures::rates('1500'), FxRateVerdict::Accepted, new \DateTimeImmutable('2026-12-10T00:00:00Z'));
        // Renew cost ₦3,000.00 against a price of ₦3,400.00.
        $this->cost('go54', 'com.ng', 300_000);
    }

    private function cost(string $registrar, string $tld, int $renewNgnMinor): void
    {
        $this->costs->saveSnapshot($registrar, new TldCostList([new TldCost(
            new TldName($tld),
            CostAmount::ofMinor(CostCurrency::NGN, 100_000),
            CostAmount::ofMinor(CostCurrency::NGN, $renewNgnMinor),
            null,
            null,
            1,
            5,
            'active',
        )], [], 'live'), null, new \DateTimeImmutable('2026-12-10T00:00:00Z'));
    }

    private static function line(string $domain = 'example.com.ng', string $registrar = 'go54', int $years = 1, bool $simulated = false, string $domainAccount = 'acct1', bool $recorded = false, string $expiresBefore = '2027-03-01T00:00:00Z'): RenewalLine
    {
        return new RenewalLine('o2', 1, 'acct1', $domain, $registrar, $years, 340_000, Currency::NGN, 'dom1', $domainAccount, $domain, $registrar, $simulated, new \DateTimeImmutable($expiresBefore), $recorded);
    }

    private static function job(bool $uncertain = false, bool $approved = false): ClaimedJob
    {
        return new ClaimedJob('job1', 'o2', 1, JobKind::DomainRenew, $uncertain ? 2 : 1, $uncertain, str_repeat('a', 32), lossApproved: $approved);
    }

    /**
     * @param list<JobOutcome> $renewReplies
     * @param list<JobOutcome> $confirmReplies
     */
    private function handler(array $renewReplies = [], array $confirmReplies = [], bool $simulated = false, string $now = '2026-12-14T12:00:00Z'): DomainRenewHandler
    {
        $test = $this;
        $store = new class ($test) implements RenewalStore {
            public function __construct(private DomainRenewHandlerTest $test)
            {
            }

            public function line(string $orderId, int $lineNo): ?RenewalLine
            {
                return $this->test->line;
            }

            public function record(RenewedDomain $renewal): void
            {
                $this->test->recorded[] = $renewal;
            }
        };
        $renewer = new class ($test, $renewReplies, $confirmReplies, $simulated) implements DomainRenewer {
            /**
             * @param list<JobOutcome> $renew
             * @param list<JobOutcome> $confirm
             */
            public function __construct(private DomainRenewHandlerTest $test, private array $renew, private array $confirm, private bool $simulated)
            {
            }

            public function provider(): string
            {
                return 'go54';
            }

            public function simulated(): bool
            {
                return $this->simulated;
            }

            public function renew(RenewalRequest $request): JobOutcome
            {
                $this->test->calls[] = 'renew ' . $request->domain . ' ' . $request->years . ' ' . $request->expiresBefore->format('Y-m-d');

                return array_shift($this->renew) ?? throw new \LogicException('unexpected renew');
            }

            public function confirm(RenewalRequest $request): JobOutcome
            {
                $this->test->calls[] = 'confirm ' . $request->domain;

                return array_shift($this->confirm) ?? throw new \LogicException('unexpected confirm');
            }
        };

        return new DomainRenewHandler($store, [$renewer], $this->costs, ['go54' => 'live'], $this->rates, AuditFixtures::trail($this->audit), new FixedClock(new \DateTimeImmutable($now)));
    }

    public function testARenewalIsSentAndRecordedFromThePreviousExpiry(): void
    {
        $outcome = $this->handler([JobOutcome::succeeded('R-1')])->run(self::job());

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame(['renew example.com.ng 1 2027-03-01'], $this->calls);
        self::assertCount(1, $this->recorded);
        $r = $this->recorded[0];
        self::assertSame(['dom1', 'o2', 1, 1], [$r->domainId, $r->orderId, $r->lineNo, $r->years]);
        self::assertSame('2027-03-01', $r->expiresBefore->format('Y-m-d'));
        self::assertSame('2028-03-01', $r->expiresAt->format('Y-m-d'), 'previous expiry plus one year');
        self::assertFalse($r->simulated);
        self::assertSame(JobKind::DomainRenew, $this->handler()->kind());
    }

    public function testARefusalIsNotRecordedAndIsRefundable(): void
    {
        $outcome = $this->handler([JobOutcome::failed('registrar_refused')])->run(self::job());

        self::assertSame(JobOutcome::FAILED, $outcome->result);
        self::assertSame([], $this->recorded);
    }

    public function testAnUncertainJobOnlyConfirmsAndNeverRenewsAgain(): void
    {
        $outcome = $this->handler(confirmReplies: [JobOutcome::succeeded()])->run(self::job(uncertain: true));

        self::assertSame(JobOutcome::SUCCEEDED, $outcome->result);
        self::assertSame(['confirm example.com.ng'], $this->calls);
        self::assertCount(1, $this->recorded);

        $this->calls = [];
        $this->recorded = [];
        $outcome = $this->handler(confirmReplies: [JobOutcome::retryUncertain('renewal_unconfirmed')])->run(self::job(uncertain: true));
        self::assertSame(JobOutcome::RETRY, $outcome->result);
        self::assertSame(['confirm example.com.ng'], $this->calls);
        self::assertSame([], $this->recorded);
    }

    public function testAnAlreadyRecordedRenewalSucceedsWithoutACall(): void
    {
        $this->line = self::line(recorded: true);

        self::assertSame(JobOutcome::SUCCEEDED, $this->handler()->run(self::job(uncertain: true))->result);
        self::assertSame([], $this->calls);
        self::assertSame([], $this->recorded);
    }

    public function testALineThatDoesNotMatchItsDomainWaitsForStaff(): void
    {
        foreach ([null, self::line(domainAccount: 'acct2')] as $line) {
            $this->line = $line;
            self::assertSame('line_missing', $this->handler()->run(self::job())->code);
        }
        $this->line = new RenewalLine('o2', 1, 'acct1', 'example.com.ng', 'go54', 1, 340_000, Currency::NGN, 'dom1', 'acct1', 'example.com.ng', 'domainnameapi', false, new \DateTimeImmutable('2027-03-01T00:00:00Z'), false);
        self::assertSame('line_missing', $this->handler()->run(self::job())->code, 'line and domain registrars differ');
        self::assertSame([], $this->calls);
    }

    public function testARegistrarWithoutARenewerWaitsForStaff(): void
    {
        $this->line = self::line('example.com', 'namecheap');

        $outcome = $this->handler()->run(self::job());
        self::assertSame(JobOutcome::NEEDS_STAFF, $outcome->result);
        self::assertSame('registrar_unsupported', $outcome->code);
    }

    public function testASimulatedDomainIsNeverRenewedForRealNorTheOtherWayRound(): void
    {
        $this->line = self::line(simulated: true);
        self::assertSame('simulated_mismatch', $this->handler()->run(self::job())->code);
        $this->line = self::line();
        self::assertSame('simulated_mismatch', $this->handler(simulated: true)->run(self::job())->code);
        self::assertSame([], $this->calls);
    }

    public function testOnlyOneYearIsRenewed(): void
    {
        $this->line = self::line(years: 2);

        self::assertSame('period_unsupported', $this->handler()->run(self::job())->code);
    }

    public function testPastTheTenYearLimitNothingIsSentAndTheLineFails(): void
    {
        $this->line = self::line(expiresBefore: '2036-06-01T00:00:00Z');

        $outcome = $this->handler()->run(self::job());
        self::assertSame(JobOutcome::FAILED, $outcome->result);
        self::assertSame('renewal_term_limit', $outcome->code);
        self::assertSame([], $this->calls);
    }

    public function testTheLossGuardUsesTheRenewCost(): void
    {
        // The renew cost has risen to ₦3,500.00, above the ₦3,400.00 paid.
        $this->cost('go54', 'com.ng', 350_000);

        $outcome = $this->handler()->run(self::job());
        self::assertSame(JobOutcome::NEEDS_STAFF, $outcome->result);
        self::assertSame('loss_hold', $outcome->code);
        self::assertSame([], $this->calls);
        $event = $this->audit->events[0];
        self::assertSame(AuditEventType::PROVISIONING_LOSS_HOLD, $event->type);
        self::assertSame(350_000, $event->details['cost_minor']);

        // A member's price approval skips only the loss guard.
        self::assertSame(JobOutcome::SUCCEEDED, $this->handler([JobOutcome::succeeded()])->run(self::job(approved: true))->result);
    }

    public function testAMissingCostWaitsForStaff(): void
    {
        $this->costs = new InMemoryDomainCostStore();

        self::assertSame('cost_unknown', $this->handler()->run(self::job())->code);
        self::assertSame([], $this->calls);
    }

    public function testConfirmationToleratesClockDifferences(): void
    {
        $request = new RenewalRequest('example.com', 1, new \DateTimeImmutable('2027-03-01T00:00:00Z'));

        self::assertTrue($request->confirmedBy(new \DateTimeImmutable('2028-02-28T00:00:00Z')), 'a day short of ours');
        self::assertTrue($request->confirmedBy(new \DateTimeImmutable('2028-04-01T00:00:00Z')));
        self::assertFalse($request->confirmedBy(new \DateTimeImmutable('2027-03-01T00:00:00Z')), 'not renewed');
        self::assertFalse($request->confirmedBy(new \DateTimeImmutable('2028-01-29T00:00:00Z')), 'more than 31 days short');
    }
}
