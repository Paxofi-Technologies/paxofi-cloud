<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Domain\Reconciliation;

use PaxofiCloud\Application\Reconciliation\Comparison;
use PaxofiCloud\Domain\Reconciliation\Area;
use PaxofiCloud\Domain\Reconciliation\Difference;
use PaxofiCloud\Domain\Reconciliation\DifferenceKind;
use PaxofiCloud\Domain\Reconciliation\Source;
use PHPUnit\Framework\TestCase;

/** THREAT-MODEL-RECONCILIATION.md RC-T4, RC-T8. */
final class DifferenceTest extends TestCase
{
    public function testWhateverTheOtherSideSentBecomesShortVisibleAscii(): void
    {
        $difference = new Difference(DifferenceKind::PaymentNotOurs, "a\x00b\u{202E}c\nd" . str_repeat('x', 300), " \t", str_repeat('y', 300));

        self::assertStringStartsWith('a?b?c?d', $difference->subject);
        self::assertSame(200, strlen($difference->subject));
        self::assertSame('?', $difference->ours);
        self::assertSame('-', (new Difference(DifferenceKind::PaymentNotOurs, '  ', '', ''))->subject);
        self::assertSame(100, strlen($difference->theirs));
        self::assertFalse($difference->critical);
        self::assertTrue((new Difference(DifferenceKind::PaymentAmount, 'x', 'a', 'b'))->critical);
        self::assertTrue((new Difference(DifferenceKind::PaymentMissed, 'x', 'a', 'b', critical: true))->critical);
    }

    public function testAComparisonListsTheSeriousOnesFirstAndSaysWhenThereWereMore(): void
    {
        $found = array_fill(0, Comparison::MAX_DIFFERENCES, new Difference(DifferenceKind::DomainNotOurs, 'a.com', 'x', 'y'));
        self::assertFalse((new Comparison($found, 1, closesOthers: true))->cutOff);

        $found[] = new Difference(DifferenceKind::DomainNotThere, 'b.com', 'x', 'y');
        $comparison = new Comparison($found, 1, closesOthers: true);
        self::assertTrue($comparison->cutOff);
        self::assertCount(Comparison::MAX_DIFFERENCES, $comparison->differences);
        self::assertSame('b.com', $comparison->differences[0]->subject);
    }

    public function testASourceIdIsAShortCode(): void
    {
        self::assertSame('hosting:55', (new Source('hosting:55', Area::Hosting, 'Web 1'))->id);
        $this->expectException(\InvalidArgumentException::class);
        new Source('Web 1', Area::Hosting, 'Web 1');
    }
}
