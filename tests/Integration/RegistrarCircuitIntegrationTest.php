<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\RedisClient;
use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\CircuitState;
use PaxofiCloud\Application\Provisioning\Registration\RegistrarCircuit;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\FailingRedis;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\RecordingLogger;

/** RegistrarCircuit's Lua scripts on Redis 7 (THREAT-MODEL-PROVISIONING.md PV-49 to PV-55; PV-T32, PV-T33, PV-T35). */
final class RegistrarCircuitIntegrationTest extends IntegrationTestCase
{
    private RedisClient $redis;
    private InMemoryAuditLog $audit;
    private RecordingLogger $logger;
    private string $registrar;

    protected function setUp(): void
    {
        parent::setUp();
        $this->redis = Resolve::get(AppFactory::create(self::basePath())->container(), RedisClient::class);
        $this->audit = new InMemoryAuditLog();
        $this->logger = new RecordingLogger();
        // A fresh name per test, so no state is shared between tests or runs.
        $this->registrar = 'test' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        // Skipped without PAXOFICLOUD_INTEGRATION: setUp stopped before Redis was resolved.
        if (!isset($this->redis)) {
            parent::tearDown();

            return;
        }
        foreach (['open', 'failures', 'probe', 'level'] as $name) {
            $this->redis->delete('pc:circuit:registrar:' . $this->registrar . ':' . $name);
        }
        parent::tearDown();
    }

    private function circuit(?RedisClient $redis = null): RegistrarCircuit
    {
        return new RegistrarCircuit($redis ?? $this->redis, AuditFixtures::trail($this->audit), $this->logger);
    }

    private function failTimes(RegistrarCircuit $circuit, int $times): void
    {
        for ($i = 0; $i < $times; ++$i) {
            $circuit->record($this->registrar, JobOutcome::retryUncertain('transport'));
        }
    }

    public function testFiveFailuresInARowOpenItOnceForFiveMinutes(): void
    {
        $circuit = $this->circuit();
        $this->failTimes($circuit, RegistrarCircuit::FAILURES_TO_OPEN - 1);
        self::assertSame(0, $circuit->wait($this->registrar));

        $this->failTimes($circuit, 1);
        $wait = $circuit->wait($this->registrar);
        self::assertGreaterThan(RegistrarCircuit::FIRST_OPEN_SECONDS - 5, $wait);
        self::assertLessThanOrEqual(RegistrarCircuit::FIRST_OPEN_SECONDS, $wait);

        $this->failTimes($circuit, 3);
        self::assertSame([AuditEventType::PROVISIONING_CIRCUIT_OPENED], $this->audit->types(), 'opened once, by one worker');
        self::assertSame(['registrar' => $this->registrar, 'open_seconds' => 300, 'level' => 1], $this->audit->events[0]->details);
    }

    public function testAnAnswerResetsTheCount(): void
    {
        $circuit = $this->circuit();
        foreach ([JobOutcome::failed('registrar_refused'), JobOutcome::retryUncertain('registration_unconfirmed'), JobOutcome::needsStaff('registrar_unauthorised'), JobOutcome::succeeded()] as $answer) {
            $this->failTimes($circuit, RegistrarCircuit::FAILURES_TO_OPEN - 1);
            $circuit->record($this->registrar, $answer);
        }
        $this->failTimes($circuit, RegistrarCircuit::FAILURES_TO_OPEN - 1);

        self::assertSame(0, $circuit->wait($this->registrar), 'PV-50, PV-T33: answers never trip it');
        self::assertSame([], $this->audit->events);
    }

    public function testExceptionsAndRateLimitsCountAndDeferralsDoNot(): void
    {
        $circuit = $this->circuit();
        $circuit->record($this->registrar, null);
        $circuit->record($this->registrar, JobOutcome::retry('rate_limited'));
        $circuit->record($this->registrar, JobOutcome::retryUncertain('registrar_error'));
        $circuit->record($this->registrar, JobOutcome::deferred('circuit_open', 60));
        $circuit->record($this->registrar, JobOutcome::retryUncertain('reply_unreadable'));
        self::assertSame(0, $circuit->wait($this->registrar));

        $circuit->record($this->registrar, JobOutcome::retryUncertain('transport'));
        self::assertGreaterThan(0, $circuit->wait($this->registrar));
    }

    public function testHalfOpenLetsOneProbeThroughAndAFailedProbeDoublesThePause(): void
    {
        $circuit = $this->circuit();
        $this->failTimes($circuit, RegistrarCircuit::FAILURES_TO_OPEN);
        // The open time is over.
        $this->redis->delete('pc:circuit:registrar:' . $this->registrar . ':open');

        self::assertSame(0, $circuit->wait($this->registrar), 'the probe');
        self::assertSame(RegistrarCircuit::HALF_OPEN_DEFER_SECONDS, $circuit->wait($this->registrar), 'everyone else waits (PV-53)');

        $this->failTimes($circuit, 1);
        $wait = $circuit->wait($this->registrar);
        self::assertGreaterThan(2 * RegistrarCircuit::FIRST_OPEN_SECONDS - 5, $wait, 'level 2: 10 minutes');
        self::assertSame(2, $this->audit->events[1]->details['level'] ?? null);
    }

    public function testASuccessfulProbeClosesIt(): void
    {
        $circuit = $this->circuit();
        $this->failTimes($circuit, RegistrarCircuit::FAILURES_TO_OPEN);
        $this->redis->delete('pc:circuit:registrar:' . $this->registrar . ':open');
        self::assertSame(0, $circuit->wait($this->registrar));

        $circuit->record($this->registrar, JobOutcome::succeeded('ref'));

        self::assertSame(0, $circuit->wait($this->registrar));
        self::assertSame(0, $circuit->wait($this->registrar), 'closed: no probe needed');
        self::assertContains('provisioning.circuit_closed', array_column($this->logger->records, 'message'));
        $this->failTimes($circuit, RegistrarCircuit::FAILURES_TO_OPEN);
        self::assertSame(1, $this->audit->events[1]->details['level'] ?? null, 'the level was cleared too');
    }

    public function testThePauseStopsGrowingAtOneHour(): void
    {
        $circuit = $this->circuit();
        $this->redis->setEx('pc:circuit:registrar:' . $this->registrar . ':level', 3600, '9');
        $this->failTimes($circuit, RegistrarCircuit::FAILURES_TO_OPEN);

        self::assertSame(RegistrarCircuit::MAX_OPEN_SECONDS, $this->audit->events[0]->details['open_seconds'] ?? null);
    }

    public function testRedisFaultsFailOpen(): void
    {
        $circuit = $this->circuit(new FailingRedis());
        $this->failTimes($circuit, RegistrarCircuit::FAILURES_TO_OPEN + 1);

        self::assertSame(0, $circuit->wait($this->registrar), 'PV-54, PV-T35: calls go ahead');
        self::assertContains('provisioning.circuit_failed', array_column($this->logger->records, 'message'));
    }

    public function testReadingTheStateClaimsNothing(): void
    {
        // PV-375, PV-T165.
        $circuit = $this->circuit();
        self::assertSame(CircuitState::Closed, $circuit->state($this->registrar));
        $this->failTimes($circuit, RegistrarCircuit::FAILURES_TO_OPEN);
        self::assertSame(CircuitState::Open, $circuit->state($this->registrar));

        $this->redis->delete('pc:circuit:registrar:' . $this->registrar . ':open');
        self::assertSame([CircuitState::HalfOpen, CircuitState::HalfOpen], [$circuit->state($this->registrar), $circuit->state($this->registrar)]);
        self::assertSame(0, $circuit->wait($this->registrar), 'the probe is still free');

        self::assertSame(CircuitState::Closed, $this->circuit(new FailingRedis())->state($this->registrar), 'PV-54');
    }
}
