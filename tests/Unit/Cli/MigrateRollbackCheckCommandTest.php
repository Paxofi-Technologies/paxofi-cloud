<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Cli;

use PaxofiCloud\Cli\Console;
use PaxofiCloud\Cli\MigrateRollbackCheckCommand;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\Migrator;
use PaxofiCloud\Tests\Support\InMemoryMigrationDatabase;
use PHPUnit\Framework\TestCase;

final class MigrateRollbackCheckCommandTest extends TestCase
{
    /** Each folder there is the set of migration files of one release. */
    private const string RELEASES = __DIR__ . '/../../Fixtures/rollback-check/';

    private InMemoryMigrationDatabase $db;
    private Migrator $migrator;

    protected function setUp(): void
    {
        $this->db = new InMemoryMigrationDatabase();
        $this->migrator = new Migrator($this->db, $this->db, $this->db);
    }

    public function testAnOlderReleaseMayRunWhenOnlyAdditionsCameAfterIt(): void
    {
        $this->migrate('only-additions');

        self::assertSame([0, "rollback allowed\n"], $this->check('only-additions', '0001'));
    }

    public function testTheMigrationThatStopsItIsNamedAndNothingIsApplied(): void
    {
        $this->migrate('column-dropped');
        $before = $this->db->executed;

        self::assertSame([2, "rollback blocked by 0003_drop_n\n"], $this->check('newer-file-waiting', '0002'));
        self::assertSame([0, "rollback allowed\n"], $this->check('newer-file-waiting', '0003'), 'the older release had this migration itself');
        self::assertSame($before, $this->db->executed);
    }

    public function testAMigrationWhoseFileIsGoneOrChangedStopsIt(): void
    {
        $this->migrate('column-dropped');

        self::assertSame([2, "rollback blocked by 0002_create_b\nrollback blocked by 0003_drop_n\n"], $this->check('file-gone-and-changed', '0001'));
    }

    public function testAnythingButOneNumberIsRefused(): void
    {
        foreach ([[], ['x'], ['12'], ['0001', '0002']] as $arguments) {
            self::assertSame(1, $this->check('column-dropped', ...$arguments)[0]);
        }
    }

    private function migrate(string $release): void
    {
        $this->migrator->migrate((new MigrationLoader())->load(self::RELEASES . $release));
    }

    /** @return array{int, string} */
    private function check(string $release, string ...$arguments): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        $command = new MigrateRollbackCheckCommand($this->migrator, new MigrationLoader(), self::RELEASES . $release, new Console($out, $err));
        $exit = $command->execute(array_values($arguments));
        rewind($out);

        return [$exit, (string) stream_get_contents($out)];
    }
}
