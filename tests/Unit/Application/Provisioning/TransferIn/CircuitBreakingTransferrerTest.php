<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning\TransferIn;

use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Provisioning\Registration\Registrant;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationLine;
use PaxofiCloud\Application\Provisioning\TransferIn\CircuitBreakingTransferrer;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferCodePurge;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInRequest;
use PaxofiCloud\Application\Provisioning\TransferIn\TransferInStatus;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Domain\Provisioning\WhoisPrivacy;
use PaxofiCloud\Tests\Support\InMemoryDomainTransfersIn;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedTransferrer;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-268 (breaker) and PV-262 (purge of codes that will never be sent). */
final class CircuitBreakingTransferrerTest extends TestCase
{
    /** @var list<?JobOutcome> */
    public array $recorded = [];
    public int $wait = 0;

    private function circuit(): ProviderCircuit
    {
        $test = $this;

        return new class ($test) implements ProviderCircuit {
            public function __construct(private CircuitBreakingTransferrerTest $test)
            {
            }

            public function wait(string $provider): int
            {
                return $this->test->wait;
            }

            public function state(string $provider): CircuitState
            {
                return $this->test->wait > 0 ? CircuitState::Open : CircuitState::Closed;
            }

            public function record(string $provider, ?JobOutcome $outcome): void
            {
                $this->test->recorded[] = $outcome;
            }
        };
    }

    private static function request(): TransferInRequest
    {
        $registrant = Registrant::from(new RegistrationLine('o1', 1, 'a', 'shop.com', 1, 1, Currency::NGN, 'domainnameapi', 'Ada Obi', null, '1 St', null, 'Ikeja', 'Lagos', '100001', 'NG', '+2348012345678', 'ada@example.com'));
        self::assertNotNull($registrant);

        return new TransferInRequest('shop.com', 'Code-12345', 1, WhoisPrivacy::Private, $registrant);
    }

    public function testAnOpenBreakerSendsNothingAndReadsNothing(): void
    {
        $inner = new ScriptedTransferrer();
        $this->wait = 120;
        $breaker = new CircuitBreakingTransferrer($inner, $this->circuit(), static fn (int $min, int $max): int => 0);

        $sent = $breaker->transfer(self::request());
        $status = $breaker->transferStatus('shop.com');

        self::assertSame([JobOutcome::DEFERRED, 120], [$sent->result, $sent->deferSeconds]);
        self::assertSame(TransferInStatus::PROBLEM, $status->state);
        self::assertSame(JobOutcome::DEFERRED, $status->problem?->result);
        self::assertSame([[], []], [$inner->sent, $inner->statusReads]);
        self::assertSame([], $this->recorded);
    }

    public function testCallsAreRecordedAndOnlyAnUnreadableStatusCountsAgainstTheRegistrar(): void
    {
        $inner = new ScriptedTransferrer();
        $inner->statusAnswers = [TransferInStatus::rejected(), TransferInStatus::problem(JobOutcome::retry('registrar_error'))];
        $breaker = new CircuitBreakingTransferrer($inner, $this->circuit());

        $breaker->transfer(self::request());
        $breaker->transferStatus('shop.com');
        $breaker->transferStatus('shop.com');

        self::assertSame([JobOutcome::SUCCEEDED, JobOutcome::SUCCEEDED, JobOutcome::RETRY], array_map(static fn (?JobOutcome $o): ?string => $o?->result, $this->recorded));
    }

    /** PV-301: setting privacy is a registrar write behind the same breaker; null (carried by the transfer) is not counted. */
    public function testApplyingPrivacyIsBehindTheBreaker(): void
    {
        $inner = new ScriptedTransferrer();
        $inner->privacyAnswers = [JobOutcome::retry('transport'), null];
        $breaker = new CircuitBreakingTransferrer($inner, $this->circuit(), static fn (int $min, int $max): int => 0);

        $this->wait = 30;
        self::assertSame(JobOutcome::DEFERRED, $breaker->applyPrivacy('shop.com', WhoisPrivacy::Private)?->result);
        self::assertSame([], $inner->privacyCalls, 'nothing is sent while open');

        $this->wait = 0;
        $answers = [];
        foreach (range(1, 2) as $ignored) {
            $answers[] = $breaker->applyPrivacy('shop.com', WhoisPrivacy::Private);
        }
        self::assertSame(['transport', null], array_map(static fn (?JobOutcome $o): ?string => $o === null ? null : $o->code, $answers));
        self::assertCount(1, $this->recorded);
    }

    public function testThePurgeRunsAtMostEveryFifteenMinutesWithFourteenDays(): void
    {
        $store = new InMemoryDomainTransfersIn();
        $store->abandoned = 3;
        $clock = new MutableClock(new \DateTimeImmutable('2026-12-20T12:00:00Z'));
        $purge = new TransferCodePurge($store, $clock);

        self::assertSame(3, $purge->runOnce());
        self::assertSame(14, $store->lastUnsentDays);
        self::assertSame(0, $purge->runOnce());
        $clock->setTo(new \DateTimeImmutable('2026-12-20T12:15:00Z'));
        self::assertSame(3, $purge->runOnce());
    }
}
