<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Cli;

use PaxofiCloud\Cli\Console;
use PaxofiCloud\Cli\DbGrantsCommand;
use PaxofiCloud\Infrastructure\Database\RuntimeGrants;
use PaxofiCloud\Tests\Support\InMemoryMigrationDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DbGrantsCommandTest extends TestCase
{
    /** @return iterable<string, array{list<string>}> */
    public static function wrongArguments(): iterable
    {
        yield 'an unknown option' => [['paxoficloud_app', '--force']];
        yield 'something after the option' => [['paxoficloud_app', '--older-release', 'x']];
    }

    /** @param list<string> $arguments */
    #[DataProvider('wrongArguments')]
    public function testAnythingButTheOneOptionIsRefusedBeforeAnyRightChanges(array $arguments): void
    {
        $db = new InMemoryMigrationDatabase();
        $before = $db->executed;
        $out = fopen('php://memory', 'w+');
        self::assertIsResource($out);

        self::assertSame(1, (new DbGrantsCommand(new RuntimeGrants($db, $db), new Console($out, $out)))->execute($arguments));
        self::assertSame($before, $db->executed);
        rewind($out);
        self::assertStringContainsString('Usage: db:grants', (string) stream_get_contents($out));
    }
}
