<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning\Renewal;

use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Provisioning\Registration\CircuitBreakingRegistrar;
use PaxofiCloud\Application\Provisioning\Renewal\CircuitBreakingRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\DomainRenewer;
use PaxofiCloud\Application\Provisioning\Renewal\RenewalRequest;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-150: renew and confirm both go through the registrar's breaker. */
final class CircuitBreakingRenewerTest extends TestCase
{
    /** @var list<array{0: string, 1: ?JobOutcome}> */
    public array $recorded = [];
    public int $wait = 0;
    public int $calls = 0;

    private function renewer(JobOutcome|\Throwable $answer): CircuitBreakingRenewer
    {
        $test = $this;
        $inner = new class ($test, $answer) implements DomainRenewer {
            public function __construct(private CircuitBreakingRenewerTest $test, private JobOutcome|\Throwable $answer)
            {
            }

            public function provider(): string
            {
                return 'go54';
            }

            public function simulated(): bool
            {
                return true;
            }

            public function renew(RenewalRequest $request): JobOutcome
            {
                return $this->confirm($request);
            }

            public function confirm(RenewalRequest $request): JobOutcome
            {
                ++$this->test->calls;
                if ($this->answer instanceof \Throwable) {
                    throw $this->answer;
                }

                return $this->answer;
            }
        };
        $circuit = new class ($test) implements ProviderCircuit {
            public function __construct(private CircuitBreakingRenewerTest $test)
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
                $this->test->recorded[] = [$provider, $outcome];
            }
        };

        return new CircuitBreakingRenewer($inner, $circuit, static fn (int $min, int $max): int => $max);
    }

    private static function request(): RenewalRequest
    {
        return new RenewalRequest('shop.com.ng', 1, new \DateTimeImmutable('2027-03-01'));
    }

    public function testAClosedBreakerPassesBothCallsAndRecordsTheirResults(): void
    {
        $answer = JobOutcome::retryUncertain('transport');
        $renewer = $this->renewer($answer);

        self::assertSame($answer, $renewer->renew(self::request()));
        self::assertSame($answer, $renewer->confirm(self::request()));
        self::assertSame(2, $this->calls);
        self::assertSame([['go54', $answer], ['go54', $answer]], $this->recorded);
        self::assertSame(['go54', true], [$renewer->provider(), $renewer->simulated()]);
    }

    public function testAnOpenBreakerSendsNothingAndDefersTheJob(): void
    {
        $this->wait = 60;
        $renewer = $this->renewer(JobOutcome::succeeded('SIM-1'));

        $outcome = $renewer->renew(self::request());
        self::assertSame([JobOutcome::DEFERRED, CircuitBreakingRegistrar::CODE], [$outcome->result, $outcome->code]);
        self::assertSame(60 + CircuitBreakingRegistrar::MAX_SPREAD_SECONDS, $outcome->deferSeconds);
        self::assertSame(0, $this->calls);
        self::assertSame([], $this->recorded);
    }

    public function testAThrownErrorCountsAsAFailureAndIsRethrown(): void
    {
        $renewer = $this->renewer(new \RuntimeException('boom'));

        try {
            $renewer->confirm(self::request());
            self::fail('expected the error');
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        self::assertSame([['go54', null]], $this->recorded);
    }
}
