<?php

declare(strict_types=1);

namespace PaxofiCloud\Tests\Coverage;

/**
 * NFR-011: line coverage of chosen source layers, read from a PHPUnit Clover report.
 * Used by tools/coverage-gate.php in CI; a layer below its minimum fails the build.
 */
final class CoverageGate
{
    /**
     * @param array<string, float> $minimums layer directory relative to the project root (e.g. "src/Domain") => minimum percent
     */
    public function __construct(private string $projectRoot, private array $minimums)
    {
    }

    /**
     * @return array<string, array{covered: int, statements: int, percent: float, minimum: float, passed: bool}>
     */
    public function evaluate(string $cloverXml): array
    {
        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string($cloverXml);
        libxml_use_internal_errors($previous);
        if ($document === false) {
            throw new \InvalidArgumentException('The coverage report is not valid XML.');
        }

        /** @var array<string, array{covered: int, statements: int}> $totals */
        $totals = array_fill_keys(array_keys($this->minimums), ['covered' => 0, 'statements' => 0]);
        foreach ($document->xpath('//file') ?: [] as $file) {
            $path = $this->relative((string) $file['name']);
            $metrics = $file->metrics;
            if ($metrics === null) {
                continue;
            }
            foreach (array_keys($this->minimums) as $layer) {
                if (str_starts_with($path, rtrim($layer, '/') . '/')) {
                    $sum = $totals[$layer];
                    $totals[$layer] = [
                        'covered' => $sum['covered'] + (int) $metrics['coveredstatements'],
                        'statements' => $sum['statements'] + (int) $metrics['statements'],
                    ];
                }
            }
        }

        $result = [];
        foreach ($this->minimums as $layer => $minimum) {
            ['covered' => $covered, 'statements' => $statements] = $totals[$layer];
            // A layer with no measured lines fails: an empty report must never pass the gate.
            $percent = $statements === 0 ? 0.0 : round(100 * $covered / $statements, 2);
            $result[$layer] = ['covered' => $covered, 'statements' => $statements, 'percent' => $percent, 'minimum' => $minimum, 'passed' => $statements > 0 && $percent >= $minimum];
        }

        return $result;
    }

    private function relative(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $root = rtrim(str_replace('\\', '/', $this->projectRoot), '/') . '/';

        return str_starts_with($path, $root) ? substr($path, strlen($root)) : ltrim($path, '/');
    }
}
