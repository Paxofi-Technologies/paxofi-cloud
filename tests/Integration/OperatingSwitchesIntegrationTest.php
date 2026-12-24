<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Paxofi\Core\Contracts\Connection;
use Paxofi\Core\Contracts\Repository;
use Paxofi\Core\Contracts\TransactionManager;
use PaxofiCloud\Application\Operations\Switches\OperatingSwitch;
use PaxofiCloud\Application\Operations\Switches\OrderLevel;
use PaxofiCloud\Application\Operations\Switches\OrderLevels;
use PaxofiCloud\Application\Operations\Switches\SwitchReader;
use PaxofiCloud\Bootstrap\AppFactory;
use PaxofiCloud\Infrastructure\Container\Resolve;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Infrastructure\Migrations\MysqlAdvisoryLock;
use PaxofiCloud\Infrastructure\Operations\MysqlSwitchStore;
use PDOException;

/** Migration 0064 and MysqlSwitchStore on MySQL 8.4 (THREAT-MODEL-OPERATING-SWITCHES.md OS-5, OS-10, OS-13). */
final class OperatingSwitchesIntegrationTest extends IntegrationTestCase
{
    private MysqlSwitchStore $store;
    private TransactionManager $transactions;
    private SwitchReader $reader;
    private OrderLevels $levels;

    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
        $container = AppFactory::create(self::basePath())->container();
        $repository = Resolve::get($container, Repository::class);
        $connection = Resolve::get($container, Connection::class);
        (new Migrator($connection, $repository, new MysqlAdvisoryLock($repository)))->migrate((new MigrationLoader())->load(self::basePath() . '/migrations'));
        $this->store = new MysqlSwitchStore($connection, $repository);
        $this->transactions = Resolve::get($container, TransactionManager::class);
        $this->reader = Resolve::get($container, SwitchReader::class);
        $this->levels = Resolve::get($container, OrderLevels::class);
    }

    public function testRenewalsCarryOverAsOnAndEverythingElseStartsOff(): void
    {
        $on = $this->store->onSwitches();
        usort($on, static fn (array $a, array $b): int => strcmp($a['scope'], $b['scope']));

        self::assertSame(['domainnameapi', 'dynadot', 'go54', 'namecheap', 'spaceship'], array_column($on, 'scope'));
        self::assertSame(['renewals'], array_values(array_unique(array_column($on, 'switch'))));
        self::assertTrue($this->reader->isOn(OperatingSwitch::Renewals, 'namecheap'));
        self::assertFalse($this->reader->isOn(OperatingSwitch::RegistrarWrites));
        self::assertFalse($this->reader->isOn(OperatingSwitch::TransfersIn, 'domainnameapi'));
    }

    public function testARequestIsApprovedAndTheHistoryKeepsWhoAndWhen(): void
    {
        $at = new \DateTimeImmutable('2026-12-20T09:00:00.123456Z');
        $id = str_repeat('a', 32);
        $this->transactions->transaction(function () use ($at, $id): void {
            self::assertFalse($this->store->lockSwitch('transfers_in', 'domainnameapi', $at), 'a switch never set is off');
            $this->store->addChange($id, 'transfers_in', 'domainnameapi', 'turn_on', 'OTE passed', str_repeat('1', 32), $at, $at->modify('+24 hours'), 'open');
        });
        self::assertSame([$id], $this->store->openRequests('transfers_in', 'domainnameapi'));

        $this->transactions->transaction(function () use ($at, $id): void {
            self::assertFalse($this->store->lockSwitch('transfers_in', 'domainnameapi', $at));
            $this->store->decide($id, 'approved', str_repeat('2', 32), $at->modify('+1 hour'));
            $this->store->setSwitch('transfers_in', 'domainnameapi', true, str_repeat('2', 32), $at->modify('+1 hour'), $id);
        });
        // A decided request cannot be decided again.
        $this->store->decide($id, 'cancelled', str_repeat('3', 32), $at->modify('+2 hours'));

        $change = $this->store->changeForUpdate($id);
        self::assertNotNull($change);
        self::assertSame(['approved', str_repeat('2', 32), 'OTE passed'], [$change['state'], $change['decided_by'], $change['reason']]);
        self::assertSame('2026-12-20T10:00:00.123456+00:00', $change['decided_at']?->format('Y-m-d\TH:i:s.uP'));
        self::assertSame([], $this->store->openRequests('transfers_in', 'domainnameapi'));
        self::assertContains(['switch' => 'transfers_in', 'scope' => 'domainnameapi'], $this->store->onSwitches());

        $off = str_repeat('b', 32);
        $this->store->addChange($off, 'transfers_in', 'domainnameapi', 'turn_off', 'Stop', str_repeat('3', 32), $at->modify('+3 hours'), null, 'done');
        $history = $this->store->changes(10);
        self::assertSame([$off, $id], array_column($history, 'id'));
        self::assertSame([str_repeat('3', 32), 'done'], [$history[0]['decided_by'], $history[0]['state']]);
    }

    public function testTheDatabaseRefusesBadRows(): void
    {
        $refused = 0;
        foreach ([
            "INSERT INTO operating_switches VALUES ('renewals', 'x', 2, NULL, NOW(6), 'x', NULL)",
            "INSERT INTO operating_switches VALUES ('renewals', 'namecheap', 1, NULL, NOW(6), 'x', NULL)",
            "INSERT INTO operating_switch_changes VALUES (REPEAT('c', 32), 'renewals', 'x', 'explode', NULL, 'r', REPEAT('1', 32), NOW(6), NULL, 'open', NULL, NULL)",
            "INSERT INTO operating_switch_changes VALUES (REPEAT('c', 32), 'renewals', 'x', 'turn_on', NULL, '', REPEAT('1', 32), NOW(6), NULL, 'open', NULL, NULL)",
            "INSERT INTO operating_switch_changes VALUES (REPEAT('c', 32), 'renewals', 'x', 'turn_on', NULL, 'r', REPEAT('1', 32), NOW(6), NULL, 'maybe', NULL, NULL)",
        ] as $sql) {
            try {
                self::pdo()->exec($sql);
            } catch (PDOException) {
                $refused++;
            }
        }

        self::assertSame(5, $refused);
    }

    /** OS-19: the CEO's starting settings, and OS-15: go54's two scopes. */
    public function testTheStartingOrderSettings(): void
    {
        self::assertSame(OrderLevel::On, $this->levels->level('domainnameapi', 'com'));
        self::assertSame(OrderLevel::On, $this->levels->level('go54', 'com.ng'));
        self::assertSame(OrderLevel::On, $this->levels->level('go54', 'com'));
        foreach (['namecheap', 'dynadot', 'spaceship'] as $registrar) {
            self::assertSame(OrderLevel::Backup, $this->levels->level($registrar, 'com'));
        }
    }

    public function testAnOrderSettingIsStoredWithItsHistory(): void
    {
        $at = new \DateTimeImmutable('2026-12-24T09:00:00Z');
        $id = str_repeat('e', 32);
        $this->transactions->transaction(function () use ($at, $id): void {
            self::assertSame('on', $this->store->lockLevel('go54', $at));
            $this->store->addChange($id, 'new_orders', 'go54', 'turn_off', 'Stop', str_repeat('1', 32), $at, null, 'done', 'paused');
            $this->store->setLevel('go54', 'paused', str_repeat('1', 32), $at, $id);
            self::assertSame('paused', $this->store->lockLevel('go54', $at));
            self::assertSame('off', $this->store->lockLevel('newregistrar', $at), 'OS-18: never set is Off');
        });

        self::assertSame('paused', $this->store->changes(1)[0]['level']);
        self::assertSame(['renewals'], array_values(array_unique(array_column($this->store->onSwitches(), 'switch'))), 'settings are not on/off switches');
    }

    public function testTheDatabaseRefusesBadOrderSettings(): void
    {
        $refused = 0;
        foreach ([
            "UPDATE operating_switches SET order_level = 'backup', is_on = 0 WHERE scope = 'go54-ng'",
            "UPDATE operating_switches SET order_level = 'off' WHERE switch_key = 'new_orders' AND scope = 'domainnameapi'",
            "UPDATE operating_switches SET order_level = NULL WHERE switch_key = 'new_orders' AND scope = 'domainnameapi'",
            "UPDATE operating_switches SET order_level = 'on' WHERE switch_key = 'renewals' AND scope = 'namecheap'",
            "INSERT INTO operating_switch_changes VALUES (REPEAT('c', 32), 'new_orders', 'x', 'turn_on', NULL, 'r', REPEAT('1', 32), NOW(6), NULL, 'open', NULL, NULL)",
        ] as $sql) {
            try {
                self::pdo()->exec($sql);
            } catch (PDOException) {
                $refused++;
            }
        }

        self::assertSame(5, $refused);
    }
}
