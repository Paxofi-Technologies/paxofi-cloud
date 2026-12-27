<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Hosting\HostingDeletionGuard;
use PaxofiCloud\Application\Hosting\HostingDeletionRun;
use PaxofiCloud\Application\Hosting\HostingDeletionsAdmin;
use PaxofiCloud\Application\Hosting\HostingStepUp;
use PaxofiCloud\Application\Hosting\HostingWriteGuard;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Application\Staff\StaffAuthorizer;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Domain\Hosting\StopCause;
use PaxofiCloud\Domain\Staff\StaffRole;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Hosting\MysqlHostingDeletionStore;
use PaxofiCloud\Infrastructure\Hosting\SimulatedHostingAccounts;
use PaxofiCloud\Infrastructure\Hosting\SimulatedHostingRemovals;
use PaxofiCloud\Tests\Support\AuditFixtures;
use PaxofiCloud\Tests\Support\InMemoryStaffDirectory;
use PaxofiCloud\Tests\Support\RecordingLock;
use PaxofiCloud\Tests\Support\ScriptedRateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;

/** Which ended accounts staff may approve for deletion, on MySQL (migration 0091; THREAT-MODEL-HOSTING.md HO-82 to HO-85; H-38, H-39). */
final class HostingDeletionIntegrationTest extends HostingSuspensionTestCase
{
    /** @var list<OperatingSwitch> */
    private array $off = [];

    /** Ended hosting, with the last warning sent 11 days later. */
    private function warned(): string
    {
        $id = $this->hosted(self::DOMAIN);
        self::pdo()->exec("UPDATE hosting_services SET renew = 0 WHERE id = '{$id}'");
        $this->days(365);
        $this->stop();
        $this->days(11);
        $this->stop();
        self::assertContains('deleting', $this->told());

        return $id;
    }

    private function deletions(StaffRole $role = StaffRole::ProvisioningOperator, ?RecordingLock $lock = null): HostingDeletionsAdmin
    {
        $container = AppFactory::create(self::basePath())->container();
        $staff = new InMemoryStaffDirectory();
        $staff->add(self::STAFF, 'active', $role);
        $stepUp = new HostingStepUp(new ScriptedRateLimiter(), static fn (string $staffId, string $code): bool => $code === '123456', AuditFixtures::trail());
        $store = new MysqlHostingDeletionStore(Resolve::get($container, Connection::class), Resolve::get($container, Repository::class), Resolve::get($container, TransactionManager::class));

        return new HostingDeletionsAdmin(new StaffAuthorizer($staff, AuditFixtures::trail()), $store, $stepUp, $lock ?? new RecordingLock(), $this->clock, AuditFixtures::trail(), $this->switches());
    }

    private function switches(): SwitchReader
    {
        $switches = $this->createStub(SwitchReader::class);
        $switches->method('isOn')->willReturnCallback(fn (OperatingSwitch $s): bool => !in_array($s, $this->off, true));

        return $switches;
    }

    private function worker(string $setting = 'enabled'): HostingDeletionRun
    {
        $container = AppFactory::create(self::basePath())->container();
        [$connection, $repository] = [Resolve::get($container, Connection::class), Resolve::get($container, Repository::class)];
        $store = new MysqlHostingDeletionStore($connection, $repository, Resolve::get($container, TransactionManager::class));
        $removals = new SimulatedHostingRemovals(new SimulatedHostingAccounts($connection, $repository, $this->clock, 'testing'), $connection, $repository, $this->clock);
        $guard = new HostingDeletionGuard(HostingWriteGuard::ceiling($setting, 'production'), new HostingWriteGuard(true, $this->switches()), $this->switches());

        return new HostingDeletionRun($store, $this->servers, $removals, $guard, $this->suspensions, $this->outbox, AuditFixtures::trail(), $this->clock, function (string $order, string $code): void {
            $this->alerts[] = $code;
        });
    }

    /** A new worker each time: nothing may depend on what an earlier one remembered. */
    private function pass(string $setting = 'enabled'): void
    {
        $this->worker($setting)->runOnce();
    }

    /** @return list<mixed> state and code of each approval, the oldest first */
    private function states(): array
    {
        return array_map(static fn (array $r): array => [$r['state'], $r['code']], self::rows('SELECT state, code FROM hosting_deletions ORDER BY approved_at, id'));
    }

    private function onServer(string $domain = self::DOMAIN): bool
    {
        return self::rows("SELECT user_name FROM hosting_simulated_accounts WHERE domain = '{$domain}'") !== [];
    }

    /** @return list<mixed> the domains on the list */
    private function ready(): array
    {
        return array_column($this->deletions()->overview(self::STAFF, AuditFixtures::client())['ready'], 'domain');
    }

    /** @param array<string, mixed> $input */
    private function approve(string $serviceId, array $input = [], StaffRole $role = StaffRole::ProvisioningOperator, ?RecordingLock $lock = null): string
    {
        $admin = $this->deletions($role, $lock);

        return self::staffRefusal(static fn () => $admin->approve(self::STAFF, AuditFixtures::client(), $input + ['service_ids' => [$serviceId], 'code' => '123456']));
    }

    /** HO-82, HO-83: after 14 days and three days after the warning; approved once, and nothing is deleted by it. */
    public function testItIsReadyAfterTheLastDayAndApprovedOnce(): void
    {
        $id = $this->warned();
        $this->clock->advance('+71 hours');
        self::assertSame([[], 'changed_elsewhere'], [$this->ready(), $this->approve($id)]);
        $this->clock->advance('+1 hour');
        self::assertSame([self::DOMAIN], $this->ready());

        self::assertSame(
            ['denied', 'denied', 'step_up_failed', 'invalid', 'invalid', 'invalid', 'changed_elsewhere', 'changed_elsewhere'],
            [
                $this->approve($id, role: StaffRole::Abuse),
                $this->approve($id, role: StaffRole::Billing),
                $this->approve($id, ['code' => '000000']),
                $this->approve($id, ['service_ids' => []]),
                $this->approve($id, ['service_ids' => [$id, $id]]),
                $this->approve($id, ['all' => true]),
                // One that is not ready stops the whole list.
                $this->approve($id, ['service_ids' => [$id, str_repeat('9', 32)]]),
                $this->approve($id, lock: self::busy()),
            ],
        );
        self::assertSame([['n' => 0]], self::rows('SELECT COUNT(*) AS n FROM hosting_deletions'));
        self::assertSame(['done', 'changed_elsewhere', []], [$this->approve($id), $this->approve($id), $this->ready()]);
        self::assertSame(19, $this->deletions()->overview(self::STAFF, AuditFixtures::client())['left_today']);
        self::assertSame(['terminated', 'Not renewed', '2027-12-01'], $this->now($id));
    }

    /** HO-84: a hold takes it off the list and makes an approval void for good. */
    public function testAHoldMakesTheApprovalVoid(): void
    {
        $id = $this->warned();
        $this->days(3);
        self::assertSame('done', $this->approve($id));
        $this->closures->hold($id, 'Dispute', self::STAFF, $this->clock->now());
        self::assertSame([['state' => 'void']], self::rows('SELECT state FROM hosting_deletions'));
        self::assertSame([[], 'changed_elsewhere'], [$this->ready(), $this->approve($id)]);
        $this->closures->liftHold($id, 'Settled', self::STAFF, $this->clock->now());
        self::assertSame([[self::DOMAIN], 'done'], [$this->ready(), $this->approve($id)]);
        self::assertSame(18, $this->deletions()->overview(self::STAFF, AuditFixtures::client())['left_today'], 'a void approval still counts for the day');
    }

    /** HO-83: whoever stopped the account may not also approve its deletion. */
    public function testWhoStoppedItMayNotApprove(): void
    {
        $id = $this->hosted(self::DOMAIN);
        $this->suspensions->stop($id, StopCause::Spam, 'Report', self::STAFF, $this->clock->now());
        self::pdo()->exec("UPDATE hosting_services SET renew = 0 WHERE id = '{$id}'");
        $this->days(365);
        $this->stop();
        $this->days(11);
        $this->stop();
        $this->days(3);
        self::assertSame([true], array_column($this->deletions()->overview(self::STAFF, AuditFixtures::client())['ready'], 'own_stop'));
        self::assertSame('own_stop', $this->approve($id));
        self::pdo()->exec("UPDATE hosting_suspensions SET opened_by = '" . str_repeat('8', 32) . "' WHERE opened_by IS NOT NULL");
        self::assertSame('done', $this->approve($id));
    }

    /** HO-83: at most 20 a day for the company, counted from midnight in Lagos. */
    public function testTheDailyLimit(): void
    {
        $id = $this->warned();
        $this->days(3);
        self::assertSame('done', $this->approve($id));
        $closure = self::text('SELECT closure_id FROM hosting_deletions');
        for ($i = 0; $i < 19; $i++) {
            self::pdo()->prepare("INSERT INTO hosting_deletions (id, closure_id, approved_at, approved_by, state, state_changed_at) SELECT ?, ?, approved_at, approved_by, 'void', approved_at FROM hosting_deletions WHERE state = 'approved'")
                ->execute([bin2hex(random_bytes(16)), $closure]);
        }
        self::pdo()->exec("UPDATE hosting_deletions SET state = 'void'");
        self::assertSame('daily_limit', $this->approve($id));
        // 13:00 in Lagos; the next day starts 11 hours later.
        $answers = [];
        foreach (['+659 minutes', '+1 minute'] as $later) {
            $this->clock->advance($later);
            $answers[] = $this->approve($id);
        }
        self::assertSame(['daily_limit', 'done'], $answers);
    }

    /** Approved, on a weekday at 10:00 in Lagos. */
    private function approved(): string
    {
        $id = $this->warned();
        $this->days(3);
        $local = $this->clock->now()->setTimezone(new \DateTimeZone('Africa/Lagos'));
        $this->days((int) $local->format('N') > 5 ? 3 : 1);
        $this->clock->advance(($local->setTime(10, 0)->getTimestamp() - $local->getTimestamp()) . ' seconds');
        self::assertSame('done', $this->approve($id));

        return $id;
    }

    /** HO-86 to HO-91: deleted once, told once, the domain is free, the readings are gone and the records stay. */
    public function testAnApprovedAccountIsDeletedOnce(): void
    {
        $id = $this->approved();
        self::pdo()->exec("INSERT INTO hosting_service_readings (service_id, next_at, dns, dns_checked_at) VALUES ('{$id}', '2027-01-01', 'here', '2027-01-01') ON DUPLICATE KEY UPDATE dns = 'here', dns_checked_at = '2027-01-01'");
        $orders = self::rows('SELECT (SELECT COUNT(*) FROM orders) AS o, (SELECT COUNT(*) FROM invoices) AS i');
        $this->pass();
        $this->pass();

        self::assertSame([[['deleted', null]], false, []], [$this->states(), $this->onServer(), $this->alerts]);
        self::assertSame([['close_code' => 'deleted']], self::rows('SELECT close_code FROM hosting_closures'));
        self::assertSame([['live_domain' => null, 'state' => 'terminated']], self::rows("SELECT live_domain, state FROM hosting_services WHERE id = '{$id}' AND removed_at IS NOT NULL"));
        self::assertSame([], self::rows('SELECT service_id FROM hosting_service_readings'));
        self::assertSame($orders, self::rows('SELECT (SELECT COUNT(*) FROM orders) AS o, (SELECT COUNT(*) FROM invoices) AS i'));
        self::assertSame(1, count(array_keys($this->told(), 'deleted', true)));
        $mail = $this->outbox->queued[count($this->outbox->queued) - 1];
        self::assertSame(['deleted', '1'], [$mail['parameters']['stage'], $mail['parameters']['points_here']]);
        self::assertSame([], $this->services->liveCounts());
        self::assertNotNull($this->services->listFor(self::ALICE)[0]['removed_at']);
        self::assertSame(['deleted'], array_column($this->deletions()->overview(self::STAFF, AuditFixtures::client())['recent'], 'state'));
        self::assertSame('not_found', self::staffRefusal(fn () => $this->admin(StaffRole::Abuse)->keep(self::STAFF, AuditFixtures::client(), ['service_id' => $id, 'note' => 'Late', 'code' => '123456'])));
    }

    /** HO-89, HO-90: nothing without both switches and the deploy setting, at night or at the weekend; the approval waits. */
    public function testItWaitsForTheSwitchesAndWorkingHours(): void
    {
        $this->approved();
        $this->pass('');
        foreach ([OperatingSwitch::HostingDeletions, OperatingSwitch::HostingWrites] as $switch) {
            $this->off = [$switch];
            $this->pass();
        }
        $this->off = [];
        $morning = $this->clock->now();
        foreach (['-61 minutes', '+7 hours', (6 - (int) $morning->format('N')) . ' days'] as $away) {
            $this->clock->advance($away);
            $this->pass();
            $this->clock->advance('+' . ($morning->getTimestamp() - $this->clock->now()->getTimestamp()) . ' seconds');
        }
        self::assertSame([[['approved', null]], true], [$this->states(), $this->onServer()]);
        $this->pass();
        self::assertFalse($this->onServer());
    }

    /**
     * HO-86, HO-87: anything not as expected sends nothing, goes to staff, and stops the day.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function surprises(): iterable
    {
        yield 'another domain' => ["UPDATE hosting_simulated_accounts SET domain = 'other.example.com'", 'account_differs'];
        yield 'a foreign reason' => ["UPDATE hosting_simulated_accounts SET suspend_reason = 'Kept by hand'", 'not_suspended_by_us'];
        yield 'not suspended' => ['UPDATE hosting_simulated_accounts SET suspend_reason = NULL', 'not_suspended_by_us'];
        yield 'no such account' => ['DELETE FROM hosting_simulated_accounts', 'account_missing'];
        yield 'a real server' => ['UPDATE hosting_services SET simulated = 0', 'account_differs'];
        yield 'never seen suspended' => ['UPDATE hosting_suspensions SET suspended_at = NULL', 'backup_missing'];
        yield 'a backup from the day after' => ["UPDATE hosting_suspensions SET suspended_at = '2099-01-01'", 'backup_missing'];
        yield 'a silent server' => ["UPDATE hosting_servers SET host_name = CONCAT('simulate-down-', host_name)", 'server_unreachable'];
    }

    #[DataProvider('surprises')]
    public function testASurpriseSendsNothing(string $change, string $code): void
    {
        $this->approved();
        $before = self::rows('SELECT COUNT(*) AS n FROM hosting_simulated_accounts');
        self::pdo()->exec($change);
        $this->pass();
        $left = $code === 'account_missing' ? [['n' => 0]] : $before;
        self::assertSame([[['staff', $code]], [$code], $left], [$this->states(), $this->alerts, self::rows('SELECT COUNT(*) AS n FROM hosting_simulated_accounts')]);
        self::assertSame([['sent_at' => null]], self::rows('SELECT sent_at FROM hosting_deletions'));
        self::assertNotContains('deleted', $this->told());
        self::assertSame([$code], array_column($this->deletions()->overview(self::STAFF, AuditFixtures::client())['ready'], 'last_code'));
    }

    /** HO-84, HO-85, HO-86: what changed since the approval makes it void without a surprise. */
    #[DataProvider('changes')]
    public function testAChangeSinceTheApprovalMakesItVoid(string $change): void
    {
        $id = $this->approved();
        self::pdo()->exec(str_replace(':id', "'{$id}'", $change));
        $this->pass();
        self::assertSame([[['void', null]], true, []], [$this->states(), $this->onServer(), $this->alerts]);
    }

    /** @return iterable<string, array{string}> */
    public static function changes(): iterable
    {
        yield 'kept longer' => ['UPDATE hosting_closures SET kept_until = DATE_ADD(kept_until, INTERVAL 30 DAY)'];
        yield 'warned too late' => ['UPDATE hosting_closures SET noticed_at = DATE_ADD(noticed_at, INTERVAL 3 DAY)'];
        yield 'never warned' => ['UPDATE hosting_closures SET noticed_at = NULL'];
        yield 'a hold' => ["INSERT INTO hosting_closure_holds (id, closure_id, held_at, held_by, note) SELECT REPEAT('a', 32), id, NOW(6), REPEAT('b', 32), 'x' FROM hosting_closures"];
        yield 'a renewal being made' => ["INSERT INTO hosting_renewals (id, service_id, term_start, state, created_at) VALUES (REPEAT('c', 32), :id, NOW(6), 'making', NOW(6))"];
        yield 'coming back' => ["INSERT INTO hosting_renewals (id, service_id, term_start, state, created_at) VALUES (REPEAT('c', 32), :id, NOW(6), 'making', NOW(6)); UPDATE hosting_closures SET comeback_renewal_id = REPEAT('c', 32)"];
    }

    /** HO-87, HO-89, HO-92: no backup sends nothing; an account that is still there goes to staff and nothing else is deleted that day. */
    public function testTheTestDomainsAndTheStopForTheDay(): void
    {
        $keeps = $this->approved();
        self::rename('simulate-keeps.com');
        $this->pass();
        self::assertSame([[['staff', 'still_there']], ['still_there'], true], [$this->states(), $this->alerts, $this->onServer('simulate-keeps.com')]);
        $this->clock->advance('+1 minute');
        self::assertSame('done', $this->approve($keeps));
        $this->pass();
        self::assertSame(['staff', 'approved'], array_column($this->states(), 0), 'not again on the same day');
        self::rename('simulate-nobackup.com');
        $this->days((int) $this->clock->now()->format('N') === 5 ? 3 : 1);
        $this->pass();
        self::assertSame([['staff', 'still_there'], ['staff', 'backup_missing']], $this->states());
        self::assertSame([null], array_column($this->deletions()->overview(self::STAFF, AuditFixtures::client())['ready'], 'backup_on'));
    }

    /** HO-89: a lost answer is looked at and never repeated; while it is open a hold is refused and nothing else is deleted. */
    public function testALostAnswerIsOnlyLookedAt(): void
    {
        $this->approved();
        self::rename('simulate-lost.com');
        $this->pass();
        self::assertSame([[['deleted', null]], false], [$this->states(), $this->onServer('simulate-lost.com')]);
    }

    public function testASentDeletionIsLookedAtUntilItIsKnown(): void
    {
        $id = $this->approved();
        self::pdo()->prepare("UPDATE hosting_deletions SET state = 'sent', backup_on = '2027-12-01', sent_at = ?")->execute([$this->clock->now()->format('Y-m-d H:i:s')]);
        self::assertNotSame('done', $this->closures->hold($id, 'Too late', self::STAFF, $this->clock->now()));
        $this->off = [OperatingSwitch::HostingDeletions];
        $this->clock->advance('+59 minutes');
        $this->pass();
        self::assertSame([[['sent', null]], true, []], [$this->states(), $this->onServer(), $this->alerts]);
        self::pdo()->exec("UPDATE hosting_servers SET host_name = CONCAT('simulate-down-', host_name)");
        $this->clock->advance('+1 minute');
        $this->pass();
        self::assertSame([[['sent', null]], ['unconfirmed']], [$this->states(), $this->alerts]);
        self::pdo()->exec("UPDATE hosting_servers SET host_name = SUBSTRING(host_name, 15)");
        $this->pass();
        self::assertSame([[['staff', 'still_there']], true], [$this->states(), $this->onServer()], 'looked at, not asked again');
    }

    private static function rename(string $domain): void
    {
        self::pdo()->prepare('UPDATE hosting_simulated_accounts a JOIN hosting_services s ON s.user_name = a.user_name SET a.domain = ?, s.domain = ?')->execute([$domain, $domain]);
    }

    private static function busy(): RecordingLock
    {
        $lock = new RecordingLock();
        $lock->busy = true;

        return $lock;
    }
}
