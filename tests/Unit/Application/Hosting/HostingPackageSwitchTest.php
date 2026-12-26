<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Hosting;

use PaxofiCloud\Application\Contracts\HostingPlanChangeStore;
use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Hosting\FoundHostingAccount;
use PaxofiCloud\Application\Hosting\HostingChangeHandler;
use PaxofiCloud\Application\Hosting\HostingPackageSwitch;
use PaxofiCloud\Application\Hosting\HostingPlanChange;
use PaxofiCloud\Application\Hosting\HostingService;
use PaxofiCloud\Application\Hosting\HostingTerm;
use PaxofiCloud\Application\Hosting\HostingWriteGuard;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Provisioning\ClaimedJob;
use PaxofiCloud\Domain\Catalogue\BillingCycle;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Hosting\ServiceState;
use PaxofiCloud\Domain\Money\Currency;
use PaxofiCloud\Domain\Provisioning\JobKind;
use PaxofiCloud\Domain\Provisioning\JobOutcome;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryHostingServers;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\ScriptedHostingAccounts;
use PHPUnit\Framework\TestCase;

/** Changing a package once, and the paid job that does it (THREAT-MODEL-HOSTING.md HO-43; H-25). */
final class HostingPackageSwitchTest extends TestCase
{
    private ScriptedHostingAccounts $accounts;
    private InMemoryHostingServers $servers;
    private MutableClock $clock;
    private bool $on = true;

    protected function setUp(): void
    {
        $this->clock = new MutableClock(new \DateTimeImmutable('2026-12-26T12:00:00Z'));
        $this->accounts = new ScriptedHostingAccounts();
        $this->accounts->accounts['abcdefgh'] = new FoundHostingAccount('shop-test.com', 'small');
        $this->servers = new InMemoryHostingServers();
        $this->servers->add(new HostingServer(str_repeat('5', 32), 'Web 1', 'web1.hosting.test', ServerState::Open, 200, 80), 'staff', $this->clock->now());
    }

    private function service(ServiceState $state = ServiceState::Active, bool $simulated = true): HostingService
    {
        return new HostingService(str_repeat('a', 32), str_repeat('b', 32), str_repeat('c', 32), 1, 'shop-test.com', str_repeat('d', 32), 'small', BillingCycle::Annual, str_repeat('5', 32), 'abcdefgh', $state, $simulated);
    }

    private function switch_(): HostingPackageSwitch
    {
        $switches = $this->createStub(SwitchReader::class);
        $switches->method('isOn')->willReturnCallback(fn (): bool => $this->on);

        return new HostingPackageSwitch($this->servers, $this->accounts, new HostingWriteGuard(true, $switches));
    }

    private static function fault(string $reason): HostingServerUnreadable
    {
        return new HostingServerUnreadable($reason === 'refused' ? HostingServerUnreadable::REFUSED : HostingServerUnreadable::UNREACHABLE);
    }

    public function testThePackageIsChangedOnceAndSeenOnTheServer(): void
    {
        $results = [$this->switch_()->run($this->service(), 'small', 'big'), $this->switch_()->run($this->service(), 'small', 'big')];
        self::assertSame(['done', 'done'], $results);
        self::assertSame(['find', 'change:big', 'find', 'find'], $this->accounts->calls);
    }

    public function testALostAnswerIsSettledByLookingAgain(): void
    {
        $this->accounts->changesAnyway = true;
        $this->accounts->faults['change'] = [self::fault('lost')];
        self::assertSame('done', $this->switch_()->run($this->service(), 'small', 'big'));
    }

    public function testNothingIsSentWhenSwitchedOffOrTheAccountIsNotAsExpected(): void
    {
        $this->on = false;
        $results = [$this->switch_()->run($this->service(), 'small', 'big')];
        $this->on = true;
        $results[] = $this->switch_()->run($this->service(simulated: false), 'small', 'big');
        $results[] = $this->switch_()->run($this->service(), 'medium', 'big');
        $this->accounts->accounts['abcdefgh'] = new FoundHostingAccount('other-test.com', 'small');
        $results[] = $this->switch_()->run($this->service(), 'small', 'big');
        $this->accounts->accounts = [];
        $results[] = $this->switch_()->run($this->service(), 'small', 'big');
        self::assertSame(['hosting_writes_off', 'account_differs', 'account_differs', 'account_differs', 'account_differs'], $results);
        self::assertNotContains('change:big', $this->accounts->calls);
    }

    public function testFaultsAreToldApart(): void
    {
        $results = [];
        foreach ([['find', ['lost']], ['find', ['refused']], ['change', ['refused']], ['change', ['lost']], ['find', [null, 'lost']]] as [$call, $faults]) {
            $this->setUp();
            $this->accounts->faults[$call] = array_map(static fn (?string $f): ?HostingServerUnreadable => $f === null ? null : self::fault($f), $faults);
            $results[] = $this->switch_()->run($this->service(), 'small', 'big');
        }
        self::assertSame(['server_unreachable', 'server_refused', 'server_refused', 'change_unconfirmed', 'change_unconfirmed'], $results);
    }

    /** @param HostingPlanChange::* $state */
    private function job(string $state, ServiceState $service = ServiceState::Active, int $applied = 0): JobOutcome
    {
        $store = $this->createMock(HostingPlanChangeStore::class);
        $store->method('forLine')->willReturn(new HostingPlanChange(str_repeat('e', 32), str_repeat('a', 32), str_repeat('f', 32), 'small', str_repeat('9', 32), 'Big', 'big', $state, null, $this->clock->now()));
        $store->method('termOf')->willReturn(new HostingTerm($this->service($service), 'Small', $this->clock->now()->modify('-1 month'), $this->clock->now()->modify('+11 months'), 100, Currency::NGN));
        $store->expects(self::exactly($applied))->method('applied')->willReturn(true);
        $handler = new HostingChangeHandler($store, $this->switch_(), AuditFixtures::trail(), $this->clock);
        self::assertSame(JobKind::HostingChange, $handler->kind());

        return $handler->run(new ClaimedJob(str_repeat('1', 32), str_repeat('2', 32), 1, JobKind::HostingChange, 1, false, 'lease'));
    }

    public function testThePaidJobAppliesOnlyAnOpenOrderOnAnActiveService(): void
    {
        $results = [];
        foreach ([
            $this->job(HostingPlanChange::ORDERED, applied: 1),
            $this->job(HostingPlanChange::DONE),
            $this->job(HostingPlanChange::CANCELLED),
            $this->job(HostingPlanChange::ORDERED, ServiceState::Suspended),
        ] as $outcome) {
            $results[] = [$outcome->result, $outcome->code];
        }
        self::assertSame([[JobOutcome::SUCCEEDED, null], [JobOutcome::SUCCEEDED, null], [JobOutcome::NEEDS_STAFF, 'change_closed'], [JobOutcome::NEEDS_STAFF, 'service_not_active']], $results);
    }

    public function testThePaidJobKeepsTryingAnUnreachableServerAndLeavesARefusalToStaff(): void
    {
        $this->accounts->faults['find'] = [self::fault('lost')];
        $lost = $this->job(HostingPlanChange::ORDERED);
        $this->accounts->faults['change'] = [self::fault('lost'), self::fault('refused')];
        $unsure = $this->job(HostingPlanChange::ORDERED);
        $refused = $this->job(HostingPlanChange::ORDERED);
        self::assertSame(
            [[JobOutcome::RETRY, false], [JobOutcome::RETRY, true], [JobOutcome::NEEDS_STAFF, false]],
            [[$lost->result, $lost->uncertain], [$unsure->result, $unsure->uncertain], [$refused->result, $refused->uncertain]],
        );
    }
}
