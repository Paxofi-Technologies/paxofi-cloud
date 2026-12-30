<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Application\Reconciliation;

use PaxofiCloud\Application\Contracts\HostingServerUnreadable;
use PaxofiCloud\Application\Reconciliation\HostingAccountLister;
use PaxofiCloud\Application\Reconciliation\HostingReconciliation;
use PaxofiCloud\Application\Reconciliation\ListedHostingAccount;
use PaxofiCloud\Application\Reconciliation\NightlyRun;
use PaxofiCloud\Application\Reconciliation\OurHosting;
use PaxofiCloud\Application\Reconciliation\ReconciliationAlerts;
use PaxofiCloud\Domain\Hosting\HostingServer;
use PaxofiCloud\Domain\Hosting\ServerState;
use PaxofiCloud\Domain\Reconciliation\Difference;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryHostingServers;
use PaxofiCloud\Tests\Support\InMemoryReconciliationStore;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\MutableClock;
use PaxofiCloud\Tests\Support\RecordingLogger;
use PaxofiCloud\Tests\Support\RecordingOutbox;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-RECONCILIATION.md RC-7, RC-8. */
final class HostingReconciliationTest extends TestCase
{
    /** @var list<ListedHostingAccount>|HostingServerUnreadable */
    public array|HostingServerUnreadable $there = [];
    /** @var array<string, array{domain: string, state: string, settled: bool}> */
    public array $ours = [];

    public function testOneServerACallAndEveryDifferenceIsOnlyListed(): void
    {
        $servers = new InMemoryHostingServers();
        $clock = new MutableClock(new \DateTimeImmutable('2027-01-14T01:00:30Z'));
        foreach (['s1' => ServerState::Draining, 's2' => ServerState::Off, 's3' => ServerState::Open] as $id => $state) {
            $servers->add(new HostingServer($id, 'Web ' . $id, $id . '.hosting.test', $state, 200, 80), 'x', $clock->now());
        }
        $lister = new class ($this) implements HostingAccountLister {
            public function __construct(private HostingReconciliationTest $test)
            {
            }

            public function accounts(HostingServer $server): array
            {
                return is_array($this->test->there) ? $this->test->there : throw $this->test->there;
            }
        };
        $ours = new class ($this) implements OurHosting {
            public function __construct(private HostingReconciliationTest $test)
            {
            }

            public function onServer(string $serverId, \DateTimeImmutable $quietSince): array
            {
                return $this->test->ours;
            }
        };
        $store = new InMemoryReconciliationStore();
        $night = new NightlyRun($store, new ReconciliationAlerts(new InMemoryStaffDirectory(), new RecordingOutbox(), new RecordingLogger()), AuditFixtures::trail(), $clock, new RecordingLogger());
        $reconciliation = new HostingReconciliation($servers, $lister, $ours, $night, $clock);

        $service = static fn (string $domain, string $state, bool $settled = true): array => ['domain' => $domain, 'state' => $state, 'settled' => $settled];
        $this->there = [
            new ListedHostingAccount('same', 'same.com', false), new ListedHostingAccount('halted', 'halted.com', true), new ListedHostingAccount('kept', 'kept.com', true),
            new ListedHostingAccount('stranger', 'stranger.com', false), new ListedHostingAccount('gone', 'gone.com', true), new ListedHostingAccount('never', 'never.com', false),
            new ListedHostingAccount('live', 'live.com', true), new ListedHostingAccount('unpaid', 'unpaid.com', false), new ListedHostingAccount('ended', 'ended.com', false),
            new ListedHostingAccount('busy', 'busy.com', true),
        ];
        $this->ours = [
            'same' => $service('same.com', 'active'), 'halted' => $service('halted.com', 'suspended'), 'kept' => $service('kept.com', 'terminated'),
            'gone' => $service('gone.com', 'removed'), 'never' => $service('never.com', 'abandoned'),
            'live' => $service('live.com', 'active'), 'unpaid' => $service('unpaid.com', 'suspended'), 'ended' => $service('ended.com', 'terminated'),
            'busy' => $service('busy.com', 'active', false), 'lost' => $service('lost.com', 'active'), 'late' => $service('late.com', 'active', false),
            'new' => $service('new.com', 'creating', false), 'done' => $service('done.com', 'removed'), 'nokeep' => $service('nokeep.com', 'terminated'),
        ];

        self::assertSame(1, $reconciliation->runOnce());
        self::assertSame(['hosting:s1'], array_keys($store->completed));
        self::assertSame(['hosting:s1', 'hosting:s3'], array_keys($store->rows));
        self::assertTrue($store->completed['hosting:s1']->closesOthers);
        self::assertSame(10, $store->completed['hosting:s1']->compared);
        self::assertSame([
            ['hosting_not_there', 'lost.com (lost)', 'active', 'no such account', true],
            ['hosting_not_there', 'nokeep.com (nokeep)', 'ended, kept for now', 'no such account', true],
            ['hosting_not_ours', 'stranger.com (stranger)', 'no such service', 'active', false],
            ['hosting_left_over', 'gone.com (gone)', 'deleted', 'stopped', false],
            ['hosting_left_over', 'never.com (never)', 'never started', 'active', false],
            ['hosting_stopped', 'live.com (live)', 'active', 'stopped', false],
            ['hosting_stopped', 'unpaid.com (unpaid)', 'stopped', 'active', false],
            ['hosting_stopped', 'ended.com (ended)', 'ended', 'active', false],
        ], array_map(static fn (Difference $d): array => [$d->kind->value, $d->subject, $d->ours, $d->theirs, $d->critical], $store->completed['hosting:s1']->differences));

        // At most one look a minute; then the next server, which does not answer.
        self::assertSame(0, $reconciliation->runOnce());
        $clock->advance('+61 seconds');
        $this->there = new HostingServerUnreadable(HostingServerUnreadable::UNREACHABLE);
        self::assertSame(1, $reconciliation->runOnce());
        self::assertSame('unreachable', $store->rows['hosting:s3']['code']);
        self::assertSame(['hosting:s1'], array_keys($store->completed));
        $clock->advance('+61 seconds');
        self::assertSame(0, $reconciliation->runOnce());
    }
}
