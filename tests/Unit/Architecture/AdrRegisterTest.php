<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * Keeps docs/architecture/README.md true: it lists every decision record once,
 * with the status the record itself gives, and no number is used twice.
 */
final class AdrRegisterTest extends TestCase
{
    private const string FOLDER = __DIR__ . '/../../../docs/architecture/';

    public function testTheRegisterListsEveryRecordWithItsStatus(): void
    {
        $records = [];
        foreach (glob(self::FOLDER . 'ADR-*.md') ?: [] as $path) {
            $file = basename($path);
            self::assertMatchesRegularExpression('/^ADR-\d{3}-[A-Z0-9-]+\.md$/D', $file);
            $text = (string) file_get_contents($path);
            self::assertStringStartsWith('# ' . substr($file, 0, 7), $text, $file . ' has another number in its title.');
            self::assertSame(1, preg_match('/^- \*\*Status:\*\* (Proposed|Accepted|Rejected|Superseded)\b/m', $text, $status), $file . ' has no known status.');
            $records[] = [substr($file, 0, 7), $file, $status[1] ?? ''];
        }
        self::assertNotSame([], $records);
        $numbers = array_column($records, 0);
        self::assertSame(array_values(array_unique($numbers)), $numbers, 'An ADR number is used twice.');

        preg_match_all(
            '/^\| \[(ADR-\d{3})\]\(([^)]+)\) \| [^|]+ \| (\w+) \|$/m',
            (string) file_get_contents(self::FOLDER . 'README.md'),
            $rows,
            PREG_SET_ORDER,
        );
        $listed = array_map(static fn (array $row): array => [$row[1], $row[2], $row[3]], $rows);

        self::assertSame($records, $listed);
    }
}
