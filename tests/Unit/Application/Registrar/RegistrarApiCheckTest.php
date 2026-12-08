<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Registrar;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\RegistrarApiProbe;
use PaxofiCloud\Application\Registrar\ApiCheckRun;
use PaxofiCloud\Application\Registrar\ApiProbeResult;
use PaxofiCloud\Application\Registrar\RegistrarApiCheck;
use PaxofiCloud\Application\Registrar\RegistrarUnavailable;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryApiCheckStore;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryProviderSyncRequests;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-DOMAIN-PRICING.md GO-10, GO-T9. */
final class RegistrarApiCheckTest extends TestCase
{
    private const string STAFF = 'c0000000000000000000000000000000';

    private InMemoryApiCheckStore $store;
    private InMemoryProviderSyncRequests $requests;
    private InMemoryAuditLog $audit;
    /** @var list<string> */
    public array $probed = [];
    public ?string $failOn = null;

    protected function setUp(): void
    {
        $this->store = new InMemoryApiCheckStore();
        $this->requests = new InMemoryProviderSyncRequests();
        $this->audit = new InMemoryAuditLog();
    }

    public function probed(string $operation): ApiProbeResult
    {
        $this->probed[] = $operation;
        if ($operation === $this->failOn) {
            throw new RegistrarUnavailable('credential_invalid');
        }

        return $operation === 'b'
            ? new ApiProbeResult($operation, 401, 'unauthorised', 'json', 20, '{error:string}')
            : new ApiProbeResult($operation, 200, 'ok', 'json', 120, '{data:list[2]<{tld:string}>}');
    }

    private function check(): RegistrarApiCheck
    {
        $probe = new class ($this) implements RegistrarApiProbe {
            public function __construct(private RegistrarApiCheckTest $test)
            {
            }

            public function provider(): string
            {
                return 'go54';
            }

            public function operations(): array
            {
                return ['a', 'b', 'c'];
            }

            public function probe(string $operation): ApiProbeResult
            {
                return $this->test->probed($operation);
            }
        };

        return new RegistrarApiCheck($probe, $this->store, $this->requests, AuditFixtures::trail($this->audit), new MutableClock(new \DateTimeImmutable('2026-12-08T14:00:00Z')), new RecordingLogger());
    }

    public function testEveryOperationOnceAndOnlyCountsAreAudited(): void
    {
        $run = $this->check()->run('cli');

        self::assertSame(['a', 'b', 'c'], $this->probed);
        self::assertNull($run->failure);
        self::assertSame('go54', $run->provider);
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $run->id);
        self::assertCount(3, $run->items);
        self::assertSame(2, $run->ok());
        self::assertSame([$run], $this->store->runs);
        self::assertSame([AuditEventType::PROVIDER_PRICES_CHECKED], $this->audit->types());
        self::assertSame(['provider' => 'go54', 'kind' => 'api_check', 'trigger' => 'cli', 'calls' => 3, 'ok' => 2], $this->audit->events[0]->details);
    }

    public function testACredentialProblemStopsTheRunAndKeepsOnlyTheReason(): void
    {
        $this->failOn = 'b';

        $run = $this->check()->run('cli');

        self::assertSame(['a', 'b'], $this->probed, 'nothing more is called after the credential fails');
        self::assertSame('credential_invalid', $run->failure);
        self::assertSame([], $run->items);
        self::assertSame([$run], $this->store->runs);
        self::assertSame([AuditEventType::PROVIDER_PRICES_CHECK_FAILED], $this->audit->types());
        self::assertSame('credential_invalid', $this->audit->events[0]->details['reason']);
    }

    public function testRunsOnlyWhenAskedOnItsOwnQueueAndOnceForManyRequests(): void
    {
        $check = $this->check();
        self::assertNull($check->runIfRequested());
        self::assertSame([], $this->probed);

        $this->requests->add('go54', self::STAFF, new \DateTimeImmutable('2026-12-08T13:59:00Z'));
        self::assertNull($check->runIfRequested(), 'a price sync request is not an API check request');

        $this->requests->add('go54_api', self::STAFF, new \DateTimeImmutable('2026-12-08T13:59:00Z'));
        $this->requests->add('go54_api', self::STAFF, new \DateTimeImmutable('2026-12-08T13:59:30Z'));
        $run = $check->runIfRequested();
        self::assertNotNull($run);
        self::assertSame('manual', $run->trigger);
        self::assertNull($check->runIfRequested());
        self::assertSame(['a', 'b', 'c'], $this->probed);
        self::assertNotNull($this->requests->pendingSince('go54'), 'the price sync request is left alone');
    }

    public function testResultsAndRunsRefuseAnythingOutsideTheirFixedSets(): void
    {
        $bad = [
            static fn () => new ApiProbeResult('Bad-Op', 200, 'ok', 'json', 1, null),
            static fn () => new ApiProbeResult('a', 600, 'ok', 'json', 1, null),
            static fn () => new ApiProbeResult('a', 200, 'great', 'json', 1, null),
            static fn () => new ApiProbeResult('a', 200, 'ok', 'pdf', 1, null),
            static fn () => new ApiProbeResult('a', 200, 'ok', 'json', -1, null),
            static fn () => new ApiProbeResult('a', 200, 'ok', 'json', 1, ''),
            static fn () => new ApiProbeResult('a', 200, 'ok', 'json', 1, str_repeat('x', 4001)),
            static fn () => new ApiProbeResult('a', 200, 'ok', 'json', 1, "{a:\nstring}"),
            static fn () => new ApiProbeResult('a', 200, 'ok', 'json', 1, "{\u{e9}:string}"),
            static fn () => new ApiCheckRun('nothex', 'go54', 'cli', new \DateTimeImmutable(), null, []),
            static fn () => new ApiCheckRun(str_repeat('a', 32), 'go54', 'cron', new \DateTimeImmutable(), null, []),
            static fn () => new ApiCheckRun(str_repeat('a', 32), 'go54', 'cli', new \DateTimeImmutable(), 'not_a_reason', []),
            static fn () => new ApiCheckRun(str_repeat('a', 32), 'go54', 'cli', new \DateTimeImmutable(), 'unauthorised', [new ApiProbeResult('a', 200, 'ok', 'json', 1, null)]),
        ];
        foreach ($bad as $i => $make) {
            try {
                $make();
                self::fail('case ' . $i . ' should be refused');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
