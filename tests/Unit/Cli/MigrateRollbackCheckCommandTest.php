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
    private string $directory;
    private InMemoryMigrationDatabase $db;
    private Migrator $migrator;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/rollback-check-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->db = new InMemoryMigrationDatabase();
        $this->migrator = new Migrator($this->db, $this->db, $this->db);
        $this->file('0001_create_a', 'CREATE TABLE a (id INT, n INT);');
        $this->file('0002_create_b', 'CREATE TABLE b (id INT);');
        $this->file('0003_drop_n', "-- rollback: no\nALTER TABLE a DROP COLUMN n;");
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->directory . '/*.sql') ?: []);
        rmdir($this->directory);
    }

    public function testAnOlderReleaseMayRunWhenOnlyAdditionsCameAfterIt(): void
    {
        $this->file('0003_drop_n', 'CREATE TABLE c (id INT);');
        $this->migrate();

        self::assertSame([0, "rollback allowed\n"], $this->check('0001'));
    }

    public function testTheMigrationThatStopsItIsNamedAndNothingIsApplied(): void
    {
        $this->migrate();
        $this->file('0004_later', 'CREATE TABLE d (id INT);');
        $before = $this->db->executed;

        self::assertSame([2, "rollback blocked by 0003_drop_n\n"], $this->check('0002'));
        self::assertSame([0, "rollback allowed\n"], $this->check('0003'), 'the older release had this migration itself');
        self::assertSame($before, $this->db->executed);
    }

    public function testAMigrationWhoseFileIsGoneOrChangedStopsIt(): void
    {
        $this->migrate();
        unlink($this->directory . '/0003_drop_n.sql');
        $this->file('0002_create_b', 'CREATE TABLE b (id BIGINT);');

        self::assertSame([2, "rollback blocked by 0002_create_b\nrollback blocked by 0003_drop_n\n"], $this->check('0001'));
    }

    public function testAnythingButOneNumberIsRefused(): void
    {
        foreach ([[], ['x'], ['12'], ['0001', '0002']] as $arguments) {
            self::assertSame(1, $this->check(...$arguments)[0]);
        }
    }

    private function file(string $name, string $sql): void
    {
        file_put_contents($this->directory . '/' . $name . '.sql', $sql);
    }

    private function migrate(): void
    {
        $this->migrator->migrate((new MigrationLoader())->load($this->directory));
    }

    /** @return array{int, string} */
    private function check(string ...$arguments): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        $command = new MigrateRollbackCheckCommand($this->migrator, new MigrationLoader(), $this->directory, new Console($out, $err));
        $exit = $command->execute(array_values($arguments));
        rewind($out);

        return [$exit, (string) stream_get_contents($out)];
    }
}
