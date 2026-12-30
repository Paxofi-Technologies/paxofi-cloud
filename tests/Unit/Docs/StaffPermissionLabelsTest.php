<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Docs;

use PaxofiCloud\Domain\Staff\Permission;
use PHPUnit\Framework\TestCase;

/** The staff page "What each role can do" shows words, never a permission's code name (identity threat model §6.31). */
final class StaffPermissionLabelsTest extends TestCase
{
    public function testEveryPermissionHasWords(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/frontend/src/admin/adminApi.ts');
        self::assertIsString($source);
        $block = explode("\n};", explode('PERMISSION_LABELS: Record<string, string> = {', $source, 2)[1] ?? '', 2)[0];
        preg_match_all("/^  '([a-z_.]+)':/m", $block, $labelled);

        self::assertSame([], array_values(array_diff(array_map(static fn (Permission $p): string => $p->value, Permission::cases()), $labelled[1])));
        self::assertSame([], array_values(array_diff($labelled[1], array_map(static fn (Permission $p): string => $p->value, Permission::cases()))));
    }
}
