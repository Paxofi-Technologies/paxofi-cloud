<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Domains\Dns\Outside;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\HostingDomainProofReader;
use PaxofiCloud\Application\Contracts\PublicNameServers;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomain;
use PaxofiCloud\Application\Domains\Dns\Outside\OutsideDomainWorker;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryOutsideDomainStore;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedDnsZones;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-PROVISIONING.md PV-404, PV-408, PV-410, PV-411 (PV-T173, PV-T174, PV-T177, PV-T178, PV-T180). */
final class OutsideDomainWorkerTest extends TestCase
{
    private const string ACCOUNT = 'a1000000000000000000000000000001';
    private const string OTHER = 'a2000000000000000000000000000002';
    private const string FIRST = 'f1000000000000000000000000000001';
    private const string SECOND = 'f1000000000000000000000000000002';

    private InMemoryOutsideDomainStore $store;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    /** @var list<array{string, string}> */
    private array $asked = [];
    private ?bool $shown = true;
    private ?bool $ours = null;

    protected function setUp(): void
    {
        $this->store = new InMemoryOutsideDomainStore();
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2027-02-01T09:00:00Z'));
    }

    private function worker(ScriptedDnsZones ...$zones): OutsideDomainWorker
    {
        $proofs = new class (function (string $name, string $value): ?bool {
            $this->asked[] = [$name, $value];

            return $this->shown;
        }) implements HostingDomainProofReader {
            public function __construct(private \Closure $answer)
            {
            }

            public function shows(string $recordName, string $value): ?bool
            {
                $answer = ($this->answer)($recordName, $value);

                return is_bool($answer) ? $answer : null;
            }
        };
        $servers = new class (fn (): ?bool => $this->ours) implements PublicNameServers {
            public function __construct(private \Closure $answer)
            {
            }

            public function usesOurs(string $domain): ?bool
            {
                $answer = ($this->answer)();

                return is_bool($answer) ? $answer : null;
            }
        };

        return new OutsideDomainWorker($this->store, $proofs, $servers, array_values($zones), AuditFixtures::trail($this->audit), $this->clock);
    }

    /** @param array<string, mixed> $changes */
    private function domain(string $id, array $changes = [], string $account = self::ACCOUNT): void
    {
        $this->store->put($id, $account, 'shop.com', $changes);
    }

    public function testOnlyTheDomainsOwnCodeProvesIt(): void
    {
        $this->domain(self::FIRST, ['checkRequestedAt' => $this->clock->now()]);
        $worker = $this->worker();
        foreach ([[false, OutsideDomain::MISSING], [null, OutsideDomain::NO_ANSWER]] as [$shown, $code]) {
            $this->shown = $shown;
            $this->store->requestCheck(self::FIRST, $this->clock->now());
            self::assertSame(1, $worker->runOnce());
            self::assertSame([$code, null, null], [$this->store->domains[self::FIRST]->lastCode, $this->store->domains[self::FIRST]->verifiedAt, $this->store->domains[self::FIRST]->checkRequestedAt]);
        }
        self::assertSame([], $this->audit->events);

        $this->shown = true;
        $this->store->requestCheck(self::FIRST, $this->clock->now());
        $worker->runOnce();
        self::assertNotNull($this->store->domains[self::FIRST]->verifiedAt);
        self::assertSame(['_paxoficloud.shop.com', 'paxoficloud-dns=' . str_repeat('7', 32)], $this->asked[0]);
        self::assertSame([AuditEventType::OUTSIDE_DOMAIN_VERIFIED], $this->audit->types());
        self::assertSame(0, $worker->runOnce(), 'read only when asked');
    }

    /** PV-404: whoever controls the domain now holds it. */
    public function testANewerProofTakesTheNameAndItsOldZoneGoes(): void
    {
        $this->domain(self::FIRST, ['verifiedAt' => $this->clock->now(), 'usesOurs' => true]);
        $this->domain(self::SECOND, ['checkRequestedAt' => $this->clock->now()], self::OTHER);
        $zones = new ScriptedDnsZones(true, []);
        $worker = $this->worker($zones);

        $worker->runOnce();
        self::assertSame([self::FIRST => 'proved_again'], $this->store->removed);
        self::assertSame(self::SECOND, $this->store->named('shop.com')?->id);

        $worker->runOnce();
        $worker->runOnce();
        self::assertSame(['shop.com'], $zones->zonesDeleted);
    }

    public function testANameHeldHereOrSuspendedIsNotTaken(): void
    {
        $this->domain(self::FIRST, ['verifiedAt' => $this->clock->now(), 'suspendedAt' => $this->clock->now(), 'suspendedBy' => 'b1']);
        $this->domain(self::SECOND, ['checkRequestedAt' => $this->clock->now()], self::OTHER);
        $this->worker()->runOnce();
        self::assertSame([], $this->store->removed);
        self::assertSame(OutsideDomain::HELD, $this->store->domains[self::SECOND]->lastCode);

        unset($this->store->domains[self::FIRST]);
        $this->store->set(self::SECOND, ['registeredHere' => true, 'checkRequestedAt' => $this->clock->now()]);
        $this->worker()->runOnce();
        self::assertNull($this->store->domains[self::SECOND]->verifiedAt);
        self::assertSame([AuditEventType::OUTSIDE_DOMAIN_REFUSED, AuditEventType::OUTSIDE_DOMAIN_REFUSED], $this->audit->types());
    }

    /** PV-408: removed after 30 days without our name servers, and never because nobody answered. */
    public function testADomainThatDoesNotUseUsIsRemovedAfterThirtyDays(): void
    {
        $this->domain(self::FIRST, ['verifiedAt' => $this->clock->now()]);
        $worker = $this->worker(new ScriptedDnsZones(true, []));
        $day = function (int $days) use ($worker): void {
            for ($i = 0; $i < $days; $i++) {
                $this->clock->advance('+86401 seconds');
                $worker->runOnce();
            }
        };

        $day(40);
        self::assertSame([], $this->store->removed, 'no answer is no reason');
        $this->ours = true;
        $day(1);
        $this->ours = false;
        $day(29);
        self::assertSame([], $this->store->removed);
        self::assertNotNull($this->store->domains[self::FIRST]->removedAfter());
        $day(1);
        self::assertSame([self::FIRST => 'not_used'], $this->store->removed);
        $removed = array_values(array_filter($this->audit->events, static fn ($e): bool => $e->type === AuditEventType::OUTSIDE_DOMAIN_REMOVED));
        self::assertSame([['domain' => self::FIRST, 'reason' => 'not_used']], array_column($removed, 'details'));
    }

    /** PV-411: the zone of a suspended domain leaves our DNS servers; a refusal is tried again later. */
    public function testZonesOfRemovedAndSuspendedDomainsGo(): void
    {
        $this->domain(self::FIRST, ['verifiedAt' => $this->clock->now(), 'suspendedAt' => $this->clock->now(), 'suspendedBy' => 'b1']);
        $this->ours = true;
        $failing = new ScriptedDnsZones(true, [], deleteZone: JobOutcome::retry('transport'));
        $worker = $this->worker($failing);
        $worker->runOnce();
        $worker->runOnce();
        self::assertSame(['shop.com'], $failing->zonesDeleted, 'not every loop');
        $this->clock->advance('+301 seconds');
        $worker->runOnce();
        self::assertCount(2, $failing->zonesDeleted);
        self::assertSame([], $this->store->zonesGone);

        $real = new ScriptedDnsZones(false, []);
        $this->worker($real)->runOnce();
        self::assertSame([], $real->zonesDeleted, 'a test domain never touches the real DNS servers');

        $this->worker(new ScriptedDnsZones(true, []))->runOnce();
        self::assertSame([self::FIRST => true], $this->store->zonesGone);
        self::assertSame(['domain' => self::FIRST, 'provider' => 'simulated', 'reason' => 'outside_suspended'], $this->audit->events[count($this->audit->events) - 1]->details);
    }

    /** PV-410: a domain that was transferred to us brings its records; its zone is kept. */
    public function testRecordsFollowTheDomainToUs(): void
    {
        $this->domain(self::FIRST, ['verifiedAt' => $this->clock->now(), 'registeredHere' => true]);
        $this->store->moves[self::SECOND] = self::FIRST;
        $zones = new ScriptedDnsZones(true, []);
        $this->worker($zones)->runOnce();

        self::assertSame([self::FIRST => 'moved_here'], $this->store->removed);
        self::assertSame([], $zones->zonesDeleted);
        self::assertSame(['domain' => self::FIRST, 'reason' => 'moved_here', 'moved_to' => self::SECOND], $this->audit->events[0]->details);
    }
}
