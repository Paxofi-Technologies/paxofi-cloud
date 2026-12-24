<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Provisioning\Registration;

use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Contracts\ProviderCircuit;
use PaxofiCloud\Application\Provisioning\Registration\CircuitBreakingRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\DomainRegistrar;
use PaxofiCloud\Application\Provisioning\Registration\RegistrationRequest;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-49 to PV-53 / PV-T31, PV-T34. */
final class CircuitBreakingRegistrarTest extends TestCase
{
    /** @var list<array{0: string, 1: ?JobOutcome}> */
    public array $recorded = [];
    public int $wait = 0;
    public int $calls = 0;

    private function registrar(JobOutcome|\Throwable $answer): CircuitBreakingRegistrar
    {
        $test = $this;
        $inner = new class ($test, $answer) implements DomainRegistrar {
            public function __construct(private CircuitBreakingRegistrarTest $test, private JobOutcome|\Throwable $answer)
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

            public function register(RegistrationRequest $request): JobOutcome
            {
                return $this->find($request->domain);
            }

            public function find(string $domain): JobOutcome
            {
                ++$this->test->calls;
                if ($this->answer instanceof \Throwable) {
                    throw $this->answer;
                }

                return $this->answer;
            }
        };
        $circuit = new class ($test) implements ProviderCircuit {
            public function __construct(private CircuitBreakingRegistrarTest $test)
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

        return new CircuitBreakingRegistrar($inner, $circuit, static fn (int $min, int $max): int => $max);
    }

    public function testAClosedBreakerPassesTheCallAndRecordsItsResult(): void
    {
        $answer = JobOutcome::retryUncertain('transport');
        $registrar = $this->registrar($answer);

        self::assertSame($answer, $registrar->find('example.ng'));
        self::assertSame(1, $this->calls);
        self::assertSame([['go54', $answer]], $this->recorded);
        self::assertSame(['go54', true], [$registrar->provider(), $registrar->simulated()]);
    }

    public function testAnOpenBreakerDefersWithoutCallingOrRecording(): void
    {
        $this->wait = 240;

        $outcome = $this->registrar(JobOutcome::succeeded('ref'))->find('example.ng');

        self::assertSame(0, $this->calls, 'PV-52: nothing is sent while open');
        self::assertSame([], $this->recorded);
        self::assertSame([JobOutcome::DEFERRED, CircuitBreakingRegistrar::CODE, 240 + CircuitBreakingRegistrar::MAX_SPREAD_SECONDS, false], [
            $outcome->result, $outcome->code, $outcome->deferSeconds, $outcome->uncertain,
        ]);
    }

    public function testAnAdapterExceptionCountsAsAFailureAndIsRethrown(): void
    {
        $error = new \RuntimeException('connection reset');

        try {
            $this->registrar($error)->find('example.ng');
            self::fail('the exception must reach the worker, which marks the job uncertain (PV-8)');
        } catch (\RuntimeException $e) {
            self::assertSame($error, $e);
        }
        self::assertSame([['go54', null]], $this->recorded);
    }

    public function testDeferralsAreClampedAndNeverUncertain(): void
    {
        self::assertSame(JobOutcome::MAX_DEFER_SECONDS, JobOutcome::deferred('circuit_open', 999_999)->deferSeconds);
        self::assertSame(1, JobOutcome::deferred('circuit_open', 0)->deferSeconds);
        self::assertSame('invalid_code', JobOutcome::deferred('Paused!', 60)->code);
    }
}
