<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Hosting;

use PaxofiCloud\Application\Audit\AuditEventType;
use PaxofiCloud\Application\Contracts\HostingServerReader;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Hosting\HostingChangeRefused;
use PaxofiCloud\Application\Hosting\HostingPlan;
use PaxofiCloud\Application\Hosting\HostingPlansAdmin;
use PaxofiCloud\Application\Hosting\HostingServerReadings;
use PaxofiCloud\Application\Hosting\HostingServersAdmin;
use PaxofiCloud\Application\Hosting\HostingStepUp;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Application\Staff\StaffPermissionDenied;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerReading;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Integration\Hosting\Simulated\SimulatedHostingServers;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryAuditLog;
use PaxofiCloud\Tests\Support\InMemoryHostingPlans;
use PaxofiCloud\Tests\Support\InMemoryHostingServers;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Hosting plans, servers and readings (THREAT-MODEL-HOSTING.md HO-1 to HO-4, HO-6; H-02, H-07, H-08). */
final class HostingAdminTest extends TestCase
{
    private const string CATALOGUE = 'c0000000000000000000000000000000';
    private const string SECURITY = 'a0000000000000000000000000000000';
    private const string SUPPORT = 'e0000000000000000000000000000000';
    private const string CODE = '123456';

    private InMemoryHostingServers $servers;
    private InMemoryHostingPlans $plans;
    private InMemoryAuditLog $audit;
    private MutableClock $clock;
    private HostingPlansAdmin $plansAdmin;
    private HostingServersAdmin $serversAdmin;

    protected function setUp(): void
    {
        $directory = new InMemoryStaffDirectory();
        $directory->add(self::CATALOGUE, 'active', StaffRole::Catalogue);
        $directory->add(self::SECURITY, 'active', StaffRole::SecurityAdmin);
        $directory->add(self::SUPPORT, 'active', StaffRole::Support);
        $this->servers = new InMemoryHostingServers();
        $this->plans = new InMemoryHostingPlans();
        $this->audit = new InMemoryAuditLog();
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-26T12:00:00Z'));
        $trail = AuditFixtures::trail($this->audit);
        $authorizer = new StaffAuthorizer($directory, $trail);
        $stepUp = new HostingStepUp(new ScriptedRateLimiter(), static fn (string $staffId, string $code): bool => $code === self::CODE, $trail);
        $this->plansAdmin = new HostingPlansAdmin($authorizer, $this->plans, $this->servers, $stepUp, $this->clock, $trail);
        $this->serversAdmin = new HostingServersAdmin($authorizer, $this->servers, $this->plans, $stepUp, $this->clock, $trail, 'hosting.test', true);
    }

    public function testAPlanStartsAsADraftAndSaysWhatIsMissing(): void
    {
        $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), self::plan());

        $plan = $this->onlyPlan();
        self::assertSame(['starter-plan', 'draft', ['active'], [HostingPlan::NO_OPEN_SERVER]], [$plan['slug'], $plan['state'], $plan['next_states'], $plan['missing']]);
        self::assertSame(
            [['cycle' => 'annual', 'months' => 12, 'ngn_first_minor' => 2_000_000, 'ngn_renewal_minor' => 2_500_000, 'usd_first_minor' => 2000, 'usd_renewal_minor' => 2500, 'cost_minor' => 900, 'cost_currency' => 'USD']],
            $plan['cycles'],
        );
        self::assertSame([AuditEventType::HOSTING_PLAN_CREATED], $this->audit->types());
    }

    public function testAPlanGoesActiveOnlyWhenEveryOpenServerOffersItsPackage(): void
    {
        $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), self::plan());
        self::assertSame(HostingPlan::NO_OPEN_SERVER, $this->refusal(fn () => $this->movePlan('active')));

        $this->server('a', ServerState::Open, ['paxofi_starter']);
        $this->server('b', ServerState::Open, ['other']);
        self::assertSame(HostingPlan::PACKAGE_MISSING, $this->refusal(fn () => $this->movePlan('active')));

        $this->server('b', ServerState::Draining, ['other']);
        $this->movePlan('active');
        self::assertSame('active', $this->onlyPlan()['state']);
        self::assertSame(HostingChangeRefused::MOVE_NOT_ALLOWED, $this->refusal(fn () => $this->movePlan('retired')));
        self::assertSame(
            HostingPlan::PACKAGE_MISSING,
            $this->refusal(fn () => $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), $this->edit(['package' => 'unknown']))),
            'an active plan keeps a package its servers offer',
        );
    }

    public function testAStaleFormChangesNothing(): void
    {
        $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), self::plan());
        $first = $this->edit(['name' => 'First']);
        $second = $this->edit(['name' => 'Second']);
        $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), $first);

        self::assertSame(HostingChangeRefused::CHANGED_ELSEWHERE, $this->refusal(fn () => $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), $second)));
        self::assertSame('First', $this->onlyPlan()['name']);
    }

    public function testStaffChooseTheOrderOfThePlans(): void
    {
        [$a, $b, $c] = $this->threePlans();
        $open = $this->edit(['name' => 'Renamed']);

        $this->order([$a, $b, $c], [$c, $a, $b]);

        self::assertSame([$c, $a, $b], $this->planIds());
        self::assertSame(AuditEventType::HOSTING_PLANS_ORDERED, $this->audit->types()[3]);
        $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), $open);
        self::assertSame([$c, $a, $b], $this->planIds(), 'an edit form opened before the new order still saves, and keeps it');

        self::assertSame(HostingChangeRefused::CHANGED_ELSEWHERE, $this->refusal(fn () => $this->order([$a, $b, $c], [$b, $a, $c])), 'made from an order that is no longer there');
        self::assertSame(HostingChangeRefused::CHANGED_ELSEWHERE, $this->refusal(fn () => $this->order([$c, $a], [$a, $c])), 'a plan is left out');
        self::assertSame([$c, $a, $b], $this->planIds());
    }

    public function testAPlanCarriesALabelFromTheFixedListOnly(): void
    {
        $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), self::plan());
        self::assertSame('none', $this->onlyPlan()['label']);

        $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), $this->edit(['label' => 'recommended']));
        self::assertSame('recommended', $this->onlyPlan()['label']);

        foreach (['Cheapest in Nigeria', '<b>', '', 7, ['popular']] as $bad) {
            self::assertSame(HostingChangeRefused::INVALID, $this->refusal(fn () => $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), $this->edit(['label' => $bad]))));
        }
        self::assertSame('recommended', $this->onlyPlan()['label']);
    }

    /** @return iterable<string, array{\Closure(mixed, mixed, mixed): mixed}> */
    public static function badOrders(): iterable
    {
        yield 'nothing' => [static fn (mixed $a, mixed $b, mixed $c): mixed => null];
        yield 'empty' => [static fn (mixed $a, mixed $b, mixed $c): mixed => []];
        yield 'text' => [static fn (mixed $a, mixed $b, mixed $c): mixed => 'x'];
        yield 'one missing' => [static fn (mixed $a, mixed $b, mixed $c): mixed => [$a, $b]];
        yield 'one twice' => [static fn (mixed $a, mixed $b, mixed $c): mixed => [$a, $b, $b]];
        yield 'another plan' => [static fn (mixed $a, mixed $b, mixed $c): mixed => [$a, $b, str_repeat('f', 32)]];
        yield 'a number' => [static fn (mixed $a, mixed $b, mixed $c): mixed => [$a, $b, 7]];
        yield 'named' => [static fn (mixed $a, mixed $b, mixed $c): mixed => ['x' => $a, 'y' => $b, 'z' => $c]];
        yield 'one too many' => [static fn (mixed $a, mixed $b, mixed $c): mixed => [$a, $b, $c, $c]];
    }

    /** @param \Closure(mixed, mixed, mixed): mixed $to */
    #[DataProvider('badOrders')]
    public function testABadOrderChangesNothing(\Closure $to): void
    {
        [$a, $b, $c] = $this->threePlans();

        self::assertSame(HostingChangeRefused::INVALID, $this->refusal(fn () => $this->order([$a, $b, $c], $to($a, $b, $c))));
        self::assertSame([$a, $b, $c], $this->planIds());
    }

    public function testAnOrderNeedsAFreshCodeAndTheRightPermission(): void
    {
        [$a, $b, $c] = $this->threePlans();
        $from = [$a, $b, $c];
        self::assertSame(HostingChangeRefused::STEP_UP, $this->refusal(fn () => $this->order($from, [$c, $b, $a], code: '000000')));
        try {
            $this->order($from, [$c, $b, $a], self::SECURITY);
            self::fail('allowed');
        } catch (StaffPermissionDenied) {
            self::assertSame($from, $this->planIds());
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function badPlans(): iterable
    {
        yield 'unknown field' => [['state' => 'active']];
        yield 'markup in the name' => [['name' => '<b>Starter</b>']];
        yield 'name without letters for an address' => [['name' => 'Ω']];
        yield 'package with a path' => [['package' => '../x']];
        yield 'no cycles' => [['cycles' => []]];
        yield 'same cycle twice' => [['cycles' => [self::cycle(), self::cycle()]]];
        yield 'zero price' => [['cycles' => [self::cycle(['ngn_first_minor' => 0])]]];
        yield 'price as text' => [['cycles' => [self::cycle(['usd_first_minor' => '2000'])]]];
        yield 'no renewal price' => [['cycles' => [self::cycle(['usd_renewal_minor' => null])]]];
        yield 'no cost' => [['cycles' => [self::cycle(['cost_minor' => null])]]];
        yield 'unknown cost currency' => [['cycles' => [self::cycle(['cost_currency' => 'EUR'])]]];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('badPlans')]
    public function testABadPlanIsRefusedWhole(array $change): void
    {
        self::assertSame(HostingChangeRefused::INVALID, $this->refusal(fn () => $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), $change + self::plan())));
        self::assertSame([], $this->plans->plans);
    }

    public function testEveryChangeNeedsAFreshCodeAndTheRightPermission(): void
    {
        self::assertSame(HostingChangeRefused::STEP_UP, $this->refusal(fn () => $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), ['code' => '000000'] + self::plan())));
        self::assertSame(HostingChangeRefused::STEP_UP, $this->refusal(fn () => $this->serversAdmin->save(self::SECURITY, AuditFixtures::client(), ['code' => null] + self::newServer())));
        self::assertSame([AuditEventType::HOSTING_CHANGE_REFUSED, AuditEventType::HOSTING_CHANGE_REFUSED], $this->audit->types());

        foreach ([
            fn () => $this->plansAdmin->save(self::SECURITY, AuditFixtures::client(), self::plan()),
            fn () => $this->plansAdmin->overview(self::SUPPORT, AuditFixtures::client()),
            fn () => $this->serversAdmin->save(self::CATALOGUE, AuditFixtures::client(), self::newServer()),
            fn () => $this->serversAdmin->overview(self::CATALOGUE, AuditFixtures::client()),
        ] as $call) {
            try {
                $call();
                self::fail('allowed');
            } catch (StaffPermissionDenied) {
                $this->addToAssertionCount(1);
            }
        }
        self::assertSame([[], []], [$this->plans->plans, $this->servers->servers]);
    }

    public function testANewServerTakesNoAccountsUntilItWasReadAndOpened(): void
    {
        $this->serversAdmin->save(self::SECURITY, AuditFixtures::client(), self::newServer());
        $server = $this->servers->all()[0];
        self::assertSame(ServerState::Draining, $server->state);
        self::assertSame(HostingChangeRefused::NO_FRESH_READING, $this->refusal(fn () => $this->moveServer($server->id, 'open')));

        self::assertSame(1, $this->readings(new SimulatedHostingServers('staging'))->runOnce());
        $this->moveServer($server->id, 'open');
        $view = $this->serversAdmin->overview(self::SECURITY, AuditFixtures::client())['servers'][0];
        self::assertSame(['open', true, SimulatedHostingServers::PACKAGES], [$view['state'], $view['has_room'], $view['packages']]);

        $this->clock->advance('+1800 seconds');
        $view = $this->serversAdmin->overview(self::SECURITY, AuditFixtures::client())['servers'][0];
        self::assertSame([false, false], [$view['reading_fresh'], $view['has_room']]);
    }

    public function testAServerNeedsItsDiskSpaceForAccountsWithinBounds(): void
    {
        foreach ([null, 9, 60001, '140', 140.5] as $disk) {
            $input = self::newServer();
            if ($disk === null) {
                unset($input['disk_gb']);
            } else {
                $input['disk_gb'] = $disk;
            }
            self::assertSame(HostingChangeRefused::INVALID, $this->refusal(fn () => $this->serversAdmin->save(self::SECURITY, AuditFixtures::client(), $input)));
        }
        self::assertSame([], $this->servers->servers);

        $this->serversAdmin->save(self::SECURITY, AuditFixtures::client(), self::newServer());
        $id = $this->servers->all()[0]->id;
        $this->serversAdmin->save(self::SECURITY, AuditFixtures::client(), ['id' => $id, 'disk_gb' => 300] + array_diff_key(self::newServer(), ['id' => 1, 'host_name' => 1]));
        self::assertSame(300, $this->servers->find($id)?->diskGb);
        self::assertSame(300, $this->serversAdmin->overview(self::SECURITY, AuditFixtures::client())['servers'][0]['disk_gb']);
    }

    public function testAServerThatLacksAnActivePlansPackageCannotOpen(): void
    {
        $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), self::plan());
        $this->server('a', ServerState::Open, ['paxofi_starter']);
        $this->movePlan('active');
        $this->server('b', ServerState::Draining, ['other']);

        self::assertSame(HostingPlan::PACKAGE_MISSING, $this->refusal(fn () => $this->moveServer(str_repeat('b', 32), 'open')));
    }

    public function testAServerOutsideOurSuffixIsRefusedAndNoHostNameIsAudited(): void
    {
        self::assertSame(HostingChangeRefused::HOST_NOT_ALLOWED, $this->refusal(fn () => $this->serversAdmin->save(self::SECURITY, AuditFixtures::client(), ['host_name' => 'web1.evil.test'] + self::newServer())));
        $this->serversAdmin->save(self::SECURITY, AuditFixtures::client(), self::newServer());
        self::assertSame(HostingChangeRefused::TAKEN, $this->refusal(fn () => $this->serversAdmin->save(self::SECURITY, AuditFixtures::client(), self::newServer())));

        $edit = ['id' => $this->servers->all()[0]->id] + self::newServer();
        self::assertSame(HostingChangeRefused::INVALID, $this->refusal(fn () => $this->serversAdmin->save(self::SECURITY, AuditFixtures::client(), $edit)), 'a host name never changes');
        self::assertStringNotContainsString('hosting.test', serialize($this->audit));
    }

    public function testAFailedReadingKeepsTheLastGoodOneAndIsTriedAgainAfterTenMinutes(): void
    {
        $this->server('a', ServerState::Open, ['paxofi_starter']);
        $this->clock->advance('+600 seconds');
        $down = new class () implements HostingServerReader {
            public function read(HostingServer $server): ServerReading
            {
                throw new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
            }
        };

        self::assertSame(1, $this->readings($down)->runOnce());
        $server = $this->servers->all()[0];
        self::assertSame(['unreachable', 5], [$server->lastCode, $server->reading?->accounts]);
        self::assertSame(0, $this->readings($down)->runOnce());
    }

    public function testAnImpossibleAnswerIsRecordedAsBadAndOffServersAreNeverCalled(): void
    {
        $this->server('a', ServerState::Draining, []);
        $this->server('b', ServerState::Off, []);
        $this->clock->advance('+600 seconds');
        $odd = new class () implements HostingServerReader {
            /** @var list<string> */
            public array $asked = [];

            public function read(HostingServer $server): ServerReading
            {
                $this->asked[] = $server->name;

                return new ServerReading(-5, 0, []);
            }
        };

        $readings = $this->readings($odd);
        self::assertSame([1, 0], [$readings->runOnce(), $readings->runOnce()]);
        self::assertSame(['a'], $odd->asked);
        self::assertSame('bad_answer', $this->servers->all()[0]->lastCode);
    }

    public function testTheSimulatorNeverRunsInProduction(): void
    {
        $this->expectException(\LogicException::class);
        new SimulatedHostingServers('production');
    }

    private function readings(HostingServerReader $reader): HostingServerReadings
    {
        return new HostingServerReadings($this->servers, $reader, $this->clock);
    }

    /** @param list<string> $packages */
    private function server(string $letter, ServerState $state, array $packages): void
    {
        $now = $this->clock->now();
        $this->servers->servers[$letter] = new HostingServer(str_repeat($letter, 32), $letter, $letter . '.hosting.test', $state, 100, 80, new ServerReading(5, 10, $packages), $now, $now);
        $this->servers->servers[str_repeat($letter, 32)] = $this->servers->servers[$letter];
        unset($this->servers->servers[$letter]);
    }

    private function movePlan(string $state): void
    {
        $plan = $this->plans->all()[0];
        $this->plansAdmin->move(self::CATALOGUE, AuditFixtures::client(), ['id' => $plan->definition->id, 'version' => $plan->version, 'state' => $state, 'code' => self::CODE]);
    }

    private function moveServer(string $id, string $state): void
    {
        $this->serversAdmin->move(self::SECURITY, AuditFixtures::client(), ['id' => $id, 'state' => $state, 'code' => self::CODE]);
    }

    /** @return array<string, mixed> */
    private function onlyPlan(): array
    {
        $plans = $this->plansAdmin->overview(self::CATALOGUE, AuditFixtures::client())['plans'];
        self::assertCount(1, $plans);

        return $plans[0];
    }

    /** @return array{mixed, mixed, mixed} */
    private function threePlans(): array
    {
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->plansAdmin->save(self::CATALOGUE, AuditFixtures::client(), ['name' => $name] + self::plan());
        }
        $ids = $this->planIds();
        self::assertCount(3, $ids);

        return [$ids[0], $ids[1], $ids[2]];
    }

    /** @return list<mixed> */
    private function planIds(): array
    {
        return array_column($this->plansAdmin->overview(self::CATALOGUE, AuditFixtures::client())['plans'], 'id');
    }

    private function order(mixed $from, mixed $to, string $staffId = self::CATALOGUE, string $code = self::CODE): void
    {
        $this->plansAdmin->reorder($staffId, AuditFixtures::client(), ['from' => $from, 'to' => $to, 'code' => $code]);
    }

    /** @param \Closure(): mixed $call */
    private function refusal(\Closure $call): string
    {
        try {
            $call();
        } catch (HostingChangeRefused $e) {
            return $e->reason;
        }
        self::fail('The change was accepted.');
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private function edit(array $change): array
    {
        $plan = $this->plans->all()[0];

        return $change + ['id' => $plan->definition->id, 'version' => $plan->version] + self::plan();
    }

    /** @return array<string, mixed> */
    private static function plan(): array
    {
        return ['id' => null, 'version' => null, 'name' => 'Starter Plan', 'description' => 'For one website', 'package' => 'paxofi_starter', 'cycles' => [self::cycle()], 'code' => self::CODE];
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private static function cycle(array $change = []): array
    {
        return $change + ['cycle' => 'annual', 'ngn_first_minor' => 2_000_000, 'ngn_renewal_minor' => 2_500_000, 'usd_first_minor' => 2000, 'usd_renewal_minor' => 2500, 'cost_minor' => 900, 'cost_currency' => 'USD'];
    }

    /** @return array<string, mixed> */
    private static function newServer(): array
    {
        return ['id' => null, 'name' => 'Web 1', 'host_name' => 'web1.hosting.test', 'max_accounts' => 200, 'max_disk_percent' => 80, 'disk_gb' => 140, 'code' => self::CODE];
    }
}
