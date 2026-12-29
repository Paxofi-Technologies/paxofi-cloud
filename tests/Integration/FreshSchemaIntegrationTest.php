<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use PDO;
use PHPUnit\Framework\Attributes\DataProvider;

/** What one test does to the database must never reach the next one. */
final class FreshSchemaIntegrationTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        self::resetDatabase();
    }

    protected function tearDown(): void
    {
        if (getenv('PAXOFICLOUD_INTEGRATION') === '1') {
            self::resetDatabase();
        }
    }

    /** @return iterable<string, array{list<string>}> */
    public static function changes(): iterable
    {
        yield 'a row added' => [["INSERT INTO accounts (id, type, name) VALUES ('left-behind', 'personal', 'Left behind')"]];
        yield 'a migration row changed' => [["UPDATE schema_migrations SET name = 'changed' WHERE version = '0001'"]];
        yield 'migration rows removed' => [['SET FOREIGN_KEY_CHECKS = 0', 'DELETE FROM ledger_accounts', 'SET FOREIGN_KEY_CHECKS = 1']];
        yield 'a column added' => [['ALTER TABLE accounts ADD COLUMN left_behind INT NULL']];
        yield 'an index added' => [['CREATE INDEX left_behind ON accounts (name)']];
        yield 'a table added' => [['CREATE TABLE left_behind (id INT PRIMARY KEY)']];
        yield 'a table dropped' => [['SET FOREIGN_KEY_CHECKS = 0', 'DROP TABLE accounts', 'SET FOREIGN_KEY_CHECKS = 1']];
    }

    /** @param list<string> $changes */
    #[DataProvider('changes')]
    public function testPutsBackWhatATestChanged(array $changes): void
    {
        $fresh = self::contents();
        $pdo = self::pdo();
        foreach ($changes as $change) {
            $pdo->exec($change);
        }
        self::assertNotSame($fresh, self::contents());

        self::resetDatabase();

        self::assertSame($fresh, self::contents());
    }

    public function testPutsBackTheCounterEvenWhenTheRowsAreGone(): void
    {
        $pdo = self::pdo();
        $table = $pdo->query("SELECT TABLE_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND EXTRA LIKE '%auto_increment%' ORDER BY TABLE_NAME LIMIT 1");
        self::assertNotFalse($table);
        $name = $table->fetchColumn();
        self::assertIsString($name);
        $fresh = self::contents();
        $pdo->exec('ALTER TABLE ' . FreshSchema::quote($name) . ' AUTO_INCREMENT = 5000');
        self::assertNotSame($fresh, self::contents());

        self::resetDatabase();

        self::assertSame($fresh, self::contents());
    }

    /** @return array<string, mixed> every table's definition with its counter, and its rows; rebuilt tables get new timestamps, so those are left out */
    private static function contents(): array
    {
        $pdo = self::pdo();
        $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME");
        self::assertNotFalse($tables);
        $contents = [];
        foreach ($tables->fetchAll(PDO::FETCH_COLUMN) as $table) {
            self::assertIsString($table);
            $create = $pdo->query('SHOW CREATE TABLE ' . FreshSchema::quote($table));
            $rows = $pdo->query('SELECT * FROM ' . FreshSchema::quote($table));
            self::assertNotFalse($create);
            self::assertNotFalse($rows);
            $kept = [];
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
                self::assertIsArray($row);
                unset($row['execution_ms']);
                $kept[] = serialize(array_filter($row, static fn (mixed $v): bool => !is_string($v) || preg_match('/^\d{4}-\d\d-\d\d \d\d:/', $v) !== 1));
            }
            sort($kept);
            $contents[$table] = [$create->fetchColumn(1), $kept];
        }

        return $contents;
    }
}
