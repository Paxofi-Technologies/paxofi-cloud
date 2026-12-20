<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Unit\Coverage;

use PaxofiCloud\Tests\Coverage\CoverageGate;
use PHPUnit\Framework\TestCase;

/** NFR-011: the CI gate on Domain and Application line coverage. */
final class CoverageGateTest extends TestCase
{
    private const array MINIMUMS = ['src/Domain' => 80.0, 'src/Application' => 80.0];

    /** @param array<string, array{int, int}> $files path => [statements, covered] */
    private static function clover(array $files): string
    {
        $xml = '<?xml version="1.0"?><coverage><project>';
        foreach ($files as $path => [$statements, $covered]) {
            $xml .= sprintf('<file name="%s"><metrics statements="%d" coveredstatements="%d"/></file>', $path, $statements, $covered);
        }

        return $xml . '</project></coverage>';
    }

    public function testSumsEachLayerAndComparesItWithItsMinimum(): void
    {
        $result = (new CoverageGate('/app', self::MINIMUMS))->evaluate(self::clover([
            '/app/src/Domain/A.php' => [100, 90],
            '/app/src/Domain/Sub/B.php' => [100, 70],
            '/app/src/Application/C.php' => [200, 150],
            '/app/src/Infrastructure/D.php' => [1000, 0],
        ]));

        self::assertSame(['covered' => 160, 'statements' => 200, 'percent' => 80.0, 'minimum' => 80.0, 'passed' => true], $result['src/Domain']);
        self::assertSame(['covered' => 150, 'statements' => 200, 'percent' => 75.0, 'minimum' => 80.0, 'passed' => false], $result['src/Application']);
    }

    public function testOnlyWholeDirectoryNamesMatch(): void
    {
        $result = (new CoverageGate('/app/', self::MINIMUMS))->evaluate(self::clover([
            '/app/src/Domain/A.php' => [10, 10],
            '/app/src/DomainTools/B.php' => [10, 0],
        ]));

        self::assertSame(100.0, $result['src/Domain']['percent']);
    }

    public function testALayerWithNothingMeasuredFails(): void
    {
        $result = (new CoverageGate('/app', self::MINIMUMS))->evaluate(self::clover(['/app/src/Domain/A.php' => [10, 10]]));

        self::assertFalse($result['src/Application']['passed']);
        self::assertSame(0, $result['src/Application']['statements']);
    }

    public function testWindowsStylePathsAreRead(): void
    {
        $result = (new CoverageGate('C:\\app', self::MINIMUMS))->evaluate(self::clover(['C:\\app\\src\\Domain\\A.php' => [4, 3]]));

        self::assertSame(75.0, $result['src/Domain']['percent']);
    }

    public function testABrokenReportIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new CoverageGate('/app', self::MINIMUMS))->evaluate('<coverage><project>');
    }
}
