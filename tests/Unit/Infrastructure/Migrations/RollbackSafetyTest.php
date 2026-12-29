<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Infrastructure\Migrations;

use PaxofiCloud\Infrastructure\Migrations\Migration;
use PaxofiCloud\Infrastructure\Migrations\MigrationLoader;
use PaxofiCloud\Infrastructure\Migrations\RollbackSafety;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RollbackSafetyTest extends TestCase
{
    /** The newest migration from before the rule. Applied files cannot be edited, so these stay without a mark. */
    private const int BEFORE_THE_RULE = 95;

    /** @return iterable<string, array{string, bool}> */
    public static function statements(): iterable
    {
        yield 'new table' => ['CREATE TABLE a (id INT NOT NULL, b INT NOT NULL, UNIQUE KEY (b), CHECK (b > 0));', true];
        yield 'index' => ['CREATE INDEX i ON a (b);', true];
        yield 'index by alter' => ['ALTER TABLE a ADD INDEX i (b, c), ADD KEY j (c);', true];
        yield 'optional column' => ['ALTER TABLE a ADD COLUMN note VARCHAR(20) NULL AFTER id;', true];
        yield 'optional column, short form' => ['alter table `a` add note decimal(10,2);', true];
        yield 'required column with a default' => ["ALTER TABLE a ADD COLUMN s VARCHAR(9) NOT NULL DEFAULT 'x,y' , ADD COLUMN n INT;", true];
        yield 'required calculated column' => ['ALTER TABLE a ADD COLUMN n INT GENERATED ALWAYS AS (b + 1) STORED NOT NULL;', true];
        yield 'words in quotes' => ["ALTER TABLE a ADD COLUMN n INT NULL COMMENT 'NOT NULL, DROP COLUMN b';", true];

        yield 'required column without a default' => ['ALTER TABLE a ADD COLUMN n INT NOT NULL;', false];
        yield 'default only in a comment text' => ["ALTER TABLE a ADD COLUMN n INT NOT NULL COMMENT 'no DEFAULT here';", false];
        yield 'dropped column' => ['ALTER TABLE a DROP COLUMN n;', false];
        yield 'dropped after an added one' => ['ALTER TABLE a ADD COLUMN m INT NULL, DROP COLUMN n;', false];
        yield 'dropped table' => ['DROP TABLE a;', false];
        yield 'renamed column' => ['ALTER TABLE a RENAME COLUMN n TO m;', false];
        yield 'renamed table' => ['RENAME TABLE a TO b;', false];
        yield 'changed column' => ['ALTER TABLE a MODIFY n BIGINT NULL;', false];
        yield 'new rule' => ['ALTER TABLE a ADD CONSTRAINT c CHECK (n > 0);', false];
        yield 'new unique key' => ['ALTER TABLE a ADD UNIQUE KEY u (n);', false];
        yield 'new unique column' => ['ALTER TABLE a ADD COLUMN n INT NULL UNIQUE;', false];
        yield 'unique index' => ['CREATE UNIQUE INDEX i ON a (b);', false];
        yield 'changed rows' => ['UPDATE a SET n = 1;', false];
        yield 'new rows' => ['INSERT INTO a (id) VALUES (1);', false];
        yield 'second statement removes' => ['CREATE TABLE b (id INT); DELETE FROM a;', false];
    }

    #[DataProvider('statements')]
    public function testOnlyAdditionsOlderCodeCanIgnoreAreSafe(string $sql, bool $safe): void
    {
        self::assertSame($safe, (new RollbackSafety())->allowsRollback(new Migration('0100', 'x', $sql)));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function marks(): iterable
    {
        yield 'no wins over an addition' => ["-- rollback: no\nCREATE TABLE a (id INT);", false];
        yield 'yes with a reason' => ["-- rollback: yes, no release has read this column since 0090\nALTER TABLE a DROP COLUMN n;", true];
        yield 'yes without a reason' => ["-- rollback: yes\nALTER TABLE a DROP COLUMN n;", false];
        yield 'yes with a token reason' => ["-- rollback: yes, ok\nALTER TABLE a DROP COLUMN n;", false];
        yield 'yes and no' => ["-- rollback: yes, nothing reads the old column\n-- rollback: no\nDROP TABLE a;", false];
        yield 'not on its own line' => ["ALTER TABLE a DROP COLUMN n; -- rollback: yes, nothing reads the old column\n", false];
    }

    #[DataProvider('marks')]
    public function testAMarkDecides(string $sql, bool $safe): void
    {
        self::assertSame($safe, (new RollbackSafety())->allowsRollback(new Migration('0100', 'x', $sql)));
    }

    public function testEveryNewMigrationThatDoesMoreThanAddSaysWhetherOlderCodeStillWorks(): void
    {
        $safety = new RollbackSafety();
        $unmarked = [];
        foreach ((new MigrationLoader())->load(dirname(__DIR__, 4) . '/migrations') as $migration) {
            if ($migration->number() > self::BEFORE_THE_RULE && !$safety->onlyAdds($migration) && $safety->mark($migration) === null) {
                $unmarked[] = $migration->version . '_' . $migration->name;
            }
        }

        self::assertSame([], $unmarked, 'Add "-- rollback: no" or "-- rollback: yes, <why older code still works>" (docs/engineering/MIGRATIONS.md).');
    }

    public function testTheMigrationThatRemovedTheContactColumnsStopsARollback(): void
    {
        $byNumber = [];
        foreach ((new MigrationLoader())->load(dirname(__DIR__, 4) . '/migrations') as $migration) {
            $byNumber[$migration->number()] = $migration;
        }

        self::assertFalse((new RollbackSafety())->allowsRollback($byNumber[95]));
        self::assertTrue((new RollbackSafety())->allowsRollback($byNumber[93]));
    }
}
