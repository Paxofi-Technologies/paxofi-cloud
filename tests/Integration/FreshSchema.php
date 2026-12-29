<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Integration;

use Closure;
use PDO;
use RuntimeException;

/**
 * Gives every test the database a full migration run leaves, without running
 * the migrations again. The first call in a process empties the schema, runs
 * every migration and remembers the result: each table's definition, its
 * auto-increment counter and its rows. Later calls compare the database with
 * that and put back only what differs. A changed definition, or a table that
 * was added or dropped, starts again from an empty schema.
 */
final class FreshSchema
{
    /** @var array<string, string>|null table => definition without its counter */
    private static ?array $definitions = null;
    /** @var array<string, string> table => counter */
    private static array $counters = [];
    /** @var array<string, list<array<string, mixed>>> only tables that migrations fill */
    private static array $rows = [];

    /** @param Closure(): void $migrate runs every migration */
    public static function restore(PDO $pdo, Closure $migrate): void
    {
        [$definitions, $counters] = self::read($pdo);
        if (self::$definitions === null || $definitions !== self::$definitions) {
            self::empty($pdo);
            $migrate();
            self::remember($pdo);

            return;
        }

        $filled = self::filled($pdo, array_keys($definitions));
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach (self::$counters as $table => $counter) {
                $expected = self::$rows[$table] ?? [];
                $sameCounter = $counters[$table] === $counter;
                if ($sameCounter && ($expected === [] ? !isset($filled[$table]) : self::rows($pdo, $table) === $expected)) {
                    continue;
                }
                // TRUNCATE also resets the counter; DELETE is much quicker.
                if ($sameCounter) {
                    $pdo->exec('DELETE FROM ' . self::quote($table));
                } else {
                    $pdo->exec('TRUNCATE TABLE ' . self::quote($table));
                }
                self::insert($pdo, $table, $expected);
                if (!$sameCounter && self::definition($pdo, $table)[1] !== $counter) {
                    $pdo->exec('ALTER TABLE ' . self::quote($table) . ' AUTO_INCREMENT = ' . self::number($counter));
                }
            }
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /** Drops every table, so that a test can run migrations itself. */
    public static function empty(PDO $pdo): void
    {
        $tables = self::tables($pdo);
        if ($tables === []) {
            return;
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            $pdo->exec('DROP TABLE ' . self::quoteAll($tables));
        } finally {
            $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    private static function remember(PDO $pdo): void
    {
        [self::$definitions, self::$counters] = self::read($pdo);
        self::$rows = [];
        foreach (array_keys(self::filled($pdo, array_keys(self::$definitions))) as $table) {
            self::$rows[$table] = self::rows($pdo, $table);
        }
    }

    /** @return array{array<string, string>, array<string, string>} definitions and counters by table */
    private static function read(PDO $pdo): array
    {
        $definitions = $counters = [];
        foreach (self::tables($pdo) as $table) {
            [$definitions[$table], $counters[$table]] = self::definition($pdo, $table);
        }

        return [$definitions, $counters];
    }

    /** @return array{string, string} the definition without its counter, and the counter ('' when unused) */
    private static function definition(PDO $pdo, string $table): array
    {
        $sql = self::column($pdo, 'SHOW CREATE TABLE ' . self::quote($table), 1)[0] ?? '';
        $counter = preg_match('/ AUTO_INCREMENT=(\d+)/', $sql, $match) === 1 ? $match[1] : '';

        return [str_replace(' AUTO_INCREMENT=' . $counter, '', $sql), $counter];
    }

    /** @return list<string> */
    private static function tables(PDO $pdo): array
    {
        return self::column($pdo, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' ORDER BY TABLE_NAME", 0);
    }

    /**
     * @param list<string> $tables
     * @return array<string, true> the tables that hold at least one row
     */
    private static function filled(PDO $pdo, array $tables): array
    {
        $checks = array_map(static fn (string $t): string => "SELECT '" . trim(self::quote($t), '`') . "' WHERE EXISTS (SELECT 1 FROM " . self::quote($t) . ')', $tables);

        return $checks === [] ? [] : array_fill_keys(self::column($pdo, implode(' UNION ALL ', $checks), 0), true);
    }

    /** @return list<array<string, mixed>> without generated columns, in a stable order */
    private static function rows(PDO $pdo, string $table): array
    {
        $names = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND GENERATION_EXPRESSION = '' ORDER BY ORDINAL_POSITION");
        $names->execute(['table' => $table]);
        $columns = array_values(array_filter($names->fetchAll(PDO::FETCH_COLUMN), is_string(...)));
        $statement = $pdo->query('SELECT ' . self::quoteAll($columns) . ' FROM ' . self::quote($table));
        $rows = [];
        foreach ($statement === false ? [] : $statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (is_array($row)) {
                $rows[serialize($row)] = array_combine(array_map(strval(...), array_keys($row)), array_values($row));
            }
        }
        ksort($rows, SORT_STRING);

        return array_values($rows);
    }

    /** @param list<array<string, mixed>> $rows */
    private static function insert(PDO $pdo, string $table, array $rows): void
    {
        foreach ($rows as $row) {
            $pdo->prepare('INSERT INTO ' . self::quote($table) . ' (' . self::quoteAll(array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')
                ->execute(array_values($row));
        }
    }

    /** @return list<string> */
    private static function column(PDO $pdo, string $sql, int $index): array
    {
        $statement = $pdo->query($sql);
        $values = [];
        foreach ($statement === false ? [] : $statement->fetchAll(PDO::FETCH_COLUMN, $index) as $value) {
            $values[] = is_string($value) ? $value : throw new RuntimeException('Expected text from the test database.');
        }

        return $values;
    }

    /** Names cannot be parameters, so only plain ones are accepted. */
    public static function quote(string $name): string
    {
        return preg_match('/^[a-z][a-z0-9_]*$/', $name) === 1 ? '`' . $name . '`' : throw new RuntimeException('Unexpected name in the test database: ' . $name);
    }

    /** @param list<string> $names */
    private static function quoteAll(array $names): string
    {
        return implode(', ', array_map(self::quote(...), $names));
    }

    private static function number(string $counter): string
    {
        return (string) max(1, (int) $counter);
    }
}
