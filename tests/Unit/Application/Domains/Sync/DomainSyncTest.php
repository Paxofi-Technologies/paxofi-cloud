<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Sync;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Audit\AuditTrail;
use PaxofiCloud\Application\Domains\Sync\DomainReader;
use PaxofiCloud\Application\Domains\Sync\DomainReading;
use PaxofiCloud\Application\Domains\Sync\DomainSync;
use PaxofiCloud\Application\Domains\Sync\DomainSyncStore;
use PaxofiCloud\Application\Domains\Sync\RegistryRead;
use PaxofiCloud\Application\Domains\Sync\RegistrantVerification;
use PaxofiCloud\Application\Domains\Sync\SyncDomain;
use PaxofiCloud\Application\Domains\Sync\VerificationReader;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingCircuit;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md section 4.36, PV-302 to PV-311; PV-T146 to PV-T148. */
final class DomainSyncTest extends TestCase
{
    private const string OURS = '2027-12-20T10:00:00Z';

    private MutableClock $clock;
    private InMemoryAuditLog $audit;
    private RecordingLogger $logger;
    /** @var array<string, RegistryRead> */
    public array $saved = [];
    /** @var list<SyncDomain> */
    public array $domains = [];
    /** @var list<array{\DateTimeImmutable, \DateTimeImmutable, \DateTimeImmutable, int}> */
    public array $dueAsked = [];
    /** @var array<string, list<DomainReading>> domain => replies */
    public array $replies = [];
    /** @var list<string> */
    public array $readCalls = [];
    /** @var array<string, list<?RegistrantVerification>> domain => verification replies */
    public array $verifyReplies = [];
    /** @var list<array{string, string}> domain, handle */
    public array $verifyCalls = [];
    /** @var list<array{string, string, ?string}> */
    private array $told = [];
    /** @var list<int> */
    private array $pauses = [];

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-21T09:00:00Z'));
        $this->audit = new InMemoryAuditLog();
        $this->logger = new RecordingLogger();
    }

    private function domain(string $name, string $registrar = 'domainnameapi', bool $simulated = false, bool $wantsVerification = false): SyncDomain
    {
        $id = substr(hash('sha256', $name), 0, 32);

        return new SyncDomain($id, str_repeat('a', 32), $name, $registrar, $simulated, new \DateTimeImmutable(self::OURS), $this->saved[$id] ?? null, $wantsVerification);
    }

    private function store(): DomainSyncStore
    {
        $test = $this;

        return new class ($test) implements DomainSyncStore {
            public function __construct(private DomainSyncTest $test)
            {
            }

            public function due(array $keys, \DateTimeImmutable $readBefore, \DateTimeImmutable $goneReadBefore, \DateTimeImmutable $expiredBefore, int $limit): array
            {
                $this->test->dueAsked[] = [$readBefore, $goneReadBefore, $expiredBefore, $limit];

                return array_values(array_filter($this->test->domains, static fn (SyncDomain $d): bool => in_array($d->key(), $keys, true)));
            }

            public function save(RegistryRead $read): void
            {
                $this->test->saved[$read->domainId] = $read;
            }
        };
    }

    private function reader(string $provider, bool $simulated = false): DomainReader
    {
        $test = $this;

        return new class ($test, $provider, $simulated) implements DomainReader {
            public function __construct(private DomainSyncTest $test, private string $provider, private bool $simulated)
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

            public function readDomain(string $domain, \DateTimeImmutable $recordedExpiry): DomainReading
            {
                $this->test->readCalls[] = $domain;

                return array_shift($this->test->replies[$domain]) ?? throw new \LogicException('Unexpected read of ' . $domain);
            }
        };
    }

    /** PV-331: a reader whose registrar also reports the registrant's verification. */
    private function verifyingReader(string $provider): VerificationReader
    {
        $test = $this;

        return new class ($test, $provider) implements VerificationReader {
            public function __construct(private DomainSyncTest $test, private string $provider)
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

            public function readDomain(string $domain, \DateTimeImmutable $recordedExpiry): DomainReading
            {
                $this->test->readCalls[] = $domain;

                return array_shift($this->test->replies[$domain]) ?? throw new \LogicException('Unexpected read of ' . $domain);
            }

            public function readVerification(string $domain, string $registrantHandle): ?RegistrantVerification
            {
                $this->test->verifyCalls[] = [$domain, $registrantHandle];
                if (!isset($this->test->verifyReplies[$domain]) || $this->test->verifyReplies[$domain] === []) {
                    throw new \LogicException('Unexpected verification read of ' . $domain);
                }

                return array_shift($this->test->verifyReplies[$domain]);
            }
        };
    }

    /**
     * @param array<string, int> $open
     * @param list<DomainReader>|null $readers
     */
    private function sync(array $open = [], ?array $readers = null): DomainSync
    {
        $time = 0.0;

        return new DomainSync(
            $this->store(),
            $readers ?? [$this->reader('domainnameapi'), $this->reader('namecheap')],
            new RecordingCircuit($open),
            new AuditTrail($this->audit, $this->clock, new RecordingLogger()),
            $this->clock,
            function (string $finding, SyncDomain $domain, ?\DateTimeImmutable $expiry): void {
                $this->told[] = [$finding, $domain->name, $expiry?->format('Y-m-d')];
            },
            function (int $ms): void {
                $this->pauses[] = $ms;
            },
            static function () use (&$time): float {
                return $time += 0.1;
            },
            $this->logger,
        );
    }

    /**
     * Runs a fresh sync once for these domains, with these replies.
     *
     * @param array<string, list<DomainReading>> $replies
     * @param list<SyncDomain>|null $domains
     * @param array<string, int> $open
     */
    private function sweep(array $replies, ?array $domains = null, array $open = []): int
    {
        $this->replies = $replies;
        $this->domains = $domains ?? array_map(fn (string $name): SyncDomain => $this->domain($name), array_keys($replies));

        return $this->sync($open)->runOnce();
    }

    private function state(string $name): RegistryRead
    {
        return $this->saved[substr(hash('sha256', $name), 0, 32)] ?? throw new \LogicException('Not saved.');
    }

    public function testAFoundDomainKeepsTheRegistryExpiryAndAsksForTheRightDomains(): void
    {
        self::assertSame(1, $this->sweep(['a.com' => [DomainReading::found(new \DateTimeImmutable('2027-12-21T03:00:00+01:00'))]]));

        $state = $this->state('a.com');
        self::assertSame(['found', '2027-12-21', null, null], [$state->code, $state->registryExpiry?->format('Y-m-d'), $state->goneAt, $state->differsExpiry]);
        self::assertSame('2026-12-21T09:00:00Z', $state->readAt->format('Y-m-d\TH:i:s\Z'));
        [$readBefore, $goneBefore, $expiredBefore, $limit] = $this->dueAsked[0];
        self::assertSame(['2026-12-20', '2026-12-14', '2026-09-22', 40], [$readBefore->format('Y-m-d'), $goneBefore->format('Y-m-d'), $expiredBefore->format('Y-m-d'), $limit]);
        self::assertSame([], $this->audit->types());
        self::assertSame([], $this->told);
    }

    public function testItRunsAtMostEveryFifteenMinutes(): void
    {
        $this->replies = ['a.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS)), DomainReading::found(new \DateTimeImmutable(self::OURS))]];
        $this->domains = [$this->domain('a.com')];
        $sync = $this->sync();
        self::assertSame(1, $sync->runOnce());
        $this->clock->advance('+14 minutes');
        self::assertSame(0, $sync->runOnce());
        $this->clock->advance('+1 minute');
        self::assertSame(1, $sync->runOnce());
    }

    public function testOneNotFoundAnswerHidesNothingButTwelveHoursLaterTheDomainIsGone(): void
    {
        // PV-306, PV-T146.
        $this->sweep(['gone.com' => [DomainReading::notAtRegistrar()]]);
        self::assertNull($this->state('gone.com')->goneAt);
        self::assertSame([], $this->told);

        $this->clock->advance('+11 hours');
        $this->sweep(['gone.com' => [DomainReading::notAtRegistrar()]]);
        self::assertNull($this->state('gone.com')->goneAt, 'under 12 hours apart');

        $this->clock->advance('+1 hour');
        $this->sweep(['gone.com' => [DomainReading::notAtRegistrar()]]);
        self::assertNotNull($this->state('gone.com')->goneAt);
        self::assertSame([AuditEventType::DOMAIN_REGISTRY_GONE], $this->audit->types());
        self::assertSame([['gone', 'gone.com', null]], $this->told);

        $this->clock->advance('+1 day');
        $this->sweep(['gone.com' => [DomainReading::notAtRegistrar()]]);
        self::assertCount(1, $this->told, 'told once');

        $this->sweep(['gone.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS))]]);
        self::assertNull($this->state('gone.com')->goneAt, 'a later found clears it');
        self::assertNull($this->state('gone.com')->missingSince);
        self::assertSame([AuditEventType::DOMAIN_REGISTRY_GONE, AuditEventType::DOMAIN_REGISTRY_BACK], $this->audit->types());
    }

    public function testADifferentExpiryIsReportedAfterTwoReadsAndOnlyOncePerDate(): void
    {
        // PV-307, PV-T147.
        $later = DomainReading::found(new \DateTimeImmutable('2028-12-20T10:00:00Z'));
        $this->sweep(['d.com' => [$later]]);
        self::assertSame([], $this->told, 'one read alone tells nobody');
        self::assertSame('2028-12-20', $this->state('d.com')->differsExpiry?->format('Y-m-d'));

        $this->sweep(['d.com' => [$later]]);
        self::assertSame([['differs', 'd.com', '2028-12-20']], $this->told);
        self::assertSame([AuditEventType::DOMAIN_REGISTRY_EXPIRY_DIFFERS], $this->audit->types());
        self::assertSame(['domain' => substr(hash('sha256', 'd.com'), 0, 32), 'registrar' => 'domainnameapi', 'ours' => '2027-12-20', 'registry' => '2028-12-20'], $this->audit->events[0]->details);

        $this->sweep(['d.com' => [$later]]);
        self::assertCount(1, $this->told, 'the same date is not reported again');

        $this->sweep(['d.com' => [DomainReading::found(new \DateTimeImmutable('2027-12-22T10:00:00Z'))]]);
        self::assertNull($this->state('d.com')->differsExpiry, 'within 2 days agrees');
        self::assertCount(1, $this->told);
    }

    public function testUnknownAnswersKeepWhatWasKnownAndCredentialProblemsStopThatRegistrar(): void
    {
        // PV-308.
        $this->sweep(['u.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS))]]);
        $this->clock->advance('+1 day');
        $this->sweep([
            'u.com' => [DomainReading::unknown(DomainReading::REGISTRAR_ERROR)],
            'v.com' => [DomainReading::unknown(DomainReading::UNAUTHORISED)],
            'w.com' => [],
            'n.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS))],
        ], [$this->domain('u.com'), $this->domain('v.com'), $this->domain('w.com'), $this->domain('n.com', 'namecheap')]);
        self::assertSame(['u.com', 'v.com'], array_slice($this->readCalls, 1, 2));
        self::assertNotContains('w.com', $this->readCalls, 'stopped after the unauthorised answer');
        self::assertContains('n.com', $this->readCalls, 'other registrars go on');
        $state = $this->state('u.com');
        self::assertSame(['registrar_error', '2027-12-20'], [$state->code, $state->registryExpiry?->format('Y-m-d')]);
        self::assertNotNull($state->unknownSince);
        self::assertContains('domains.sync_registrar_stopped', array_column($this->logger->records, 'message'));
    }

    public function testARegistrarWithAnOpenBreakerIsSkippedAndReadsArePacedPerRegistrar(): void
    {
        // PV-303, PV-311, PV-T148.
        $this->replies = [
            'a.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS))],
            'b.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS))],
        ];
        $this->domains = [$this->domain('a.com'), $this->domain('b.com'), $this->domain('n.com', 'namecheap')];

        self::assertSame(2, $this->sync(['namecheap' => 300])->runOnce());
        self::assertSame(['a.com', 'b.com'], $this->readCalls);
        self::assertSame([900], $this->pauses, 'one second between reads at the same registrar');
    }

    public function testTheRegistrantVerificationIsReadPacedWhileItMattersAndKeptWhenUnknown(): void
    {
        // PV-331, PV-311: a second read, a second after the domain's own, only for domains that want it.
        $at = new \DateTimeImmutable('2026-12-20T08:00:00Z');
        $this->replies = [
            'a.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS), 'D-1'), DomainReading::found(new \DateTimeImmutable(self::OURS), 'D-1')],
            'b.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS), 'D-2')],
            'c.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS))],
        ];
        $this->verifyReplies = ['a.com' => [new RegistrantVerification(true, $at), null]];
        $wants = fn (string $name): SyncDomain => $this->domain($name, wantsVerification: true);
        $this->domains = [$wants('a.com'), $this->domain('b.com'), $wants('c.com')];

        self::assertSame(3, $this->sync([], [$this->verifyingReader('domainnameapi')])->runOnce());
        self::assertSame([['a.com', 'D-1']], $this->verifyCalls, 'not for b.com (not wanted) nor c.com (no handle)');
        self::assertSame([900, 900, 900], $this->pauses, 'every read a second after the one before');
        $a = $this->state('a.com');
        self::assertSame([true, '2026-12-20T08:00:00+00:00', '2026-12-21T09:00:00+00:00'], [$a->verified, $a->verifiedAt?->format(\DATE_ATOM), $a->verificationReadAt?->format(\DATE_ATOM)]);
        self::assertNull($this->state('b.com')->verified);

        // An unknown answer keeps what was known.
        $this->clock->setTo(new \DateTimeImmutable('2026-12-22T09:00:00Z'));
        $this->domains = [$wants('a.com')];
        $this->sync([], [$this->verifyingReader('domainnameapi')])->runOnce();
        $a = $this->state('a.com');
        self::assertSame([true, '2026-12-21T09:00:00+00:00'], [$a->verified, $a->verificationReadAt?->format(\DATE_ATOM)]);
    }

    public function testAnUnconfirmedRegistrantKeepsNoDateAndAReaderWithoutTheCallIsNeverAsked(): void
    {
        // PV-331, R-54.
        $this->replies = ['a.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS), 'D-1')], 'n.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS), 'N-1')]];
        $this->verifyReplies = ['a.com' => [new RegistrantVerification(false, new \DateTimeImmutable('2026-12-20T08:00:00Z'))]];
        $wants = fn (string $name, string $registrar): SyncDomain => $this->domain($name, $registrar, wantsVerification: true);
        $this->domains = [$wants('a.com', 'domainnameapi'), $wants('n.com', 'namecheap')];

        self::assertSame(2, $this->sync([], [$this->verifyingReader('domainnameapi'), $this->reader('namecheap')])->runOnce());
        self::assertSame([false, null], [$this->state('a.com')->verified, $this->state('a.com')->verifiedAt]);
        self::assertNull($this->state('n.com')->verificationReadAt);
        self::assertCount(1, $this->verifyCalls);
    }

    public function testDomainsWithoutAReaderOfTheirKindAreNotRead(): void
    {
        $this->replies = ['s.com' => [DomainReading::found(new \DateTimeImmutable(self::OURS))]];
        $this->domains = [$this->domain('s.com', 'domainnameapi', true)];

        self::assertSame(0, $this->sync()->runOnce(), 'a simulated domain is never read by a real registrar');
        self::assertSame(1, $this->sync([], [$this->reader('domainnameapi', true)])->runOnce());
    }

    public function testAFailureIsLoggedAndNeverThrown(): void
    {
        $this->domains = [$this->domain('x.com')];
        $this->replies = [];

        self::assertSame(0, $this->sync()->runOnce());
        self::assertContains('domains.sync_failed', array_column($this->logger->records, 'message'));
    }
}
