<?php

declare(strict_types=1);

// NFR-011: fails when line coverage of the Domain or Application layer is below 80%.
// Usage: php tools/coverage-gate.php build/coverage/clover.xml
// Writes a Markdown table to $GITHUB_STEP_SUMMARY when that is set.

use PaxofiCloud\Tests\Coverage\CoverageGate;

require dirname(__DIR__) . '/vendor/autoload.php';

const MINIMUMS = ['src/Domain' => 80.0, 'src/Application' => 80.0];

$report = $argv[1] ?? '';
$xml = $report !== '' && is_file($report) ? file_get_contents($report) : false;
if ($xml === false) {
    fwrite(STDERR, "Coverage report not found: {$report}\n");
    exit(2);
}

$results = (new CoverageGate(dirname(__DIR__), MINIMUMS))->evaluate($xml);

$lines = ['| Layer | Lines covered | Coverage | Minimum | Result |', '|---|---|---|---|---|'];
$failed = false;
foreach ($results as $layer => $r) {
    $lines[] = sprintf('| `%s` | %d / %d | %.2f%% | %.0f%% | %s |', $layer, $r['covered'], $r['statements'], $r['percent'], $r['minimum'], $r['passed'] ? 'pass' : 'FAIL');
    $failed = $failed || !$r['passed'];
    if (!$r['passed']) {
        fwrite(STDOUT, sprintf("::error title=Coverage below minimum::%s line coverage is %.2f%%, below %.0f%% (NFR-011).\n", $layer, $r['percent'], $r['minimum']));
    }
}
$table = implode("\n", $lines) . "\n";
fwrite(STDOUT, $table);
$summary = getenv('GITHUB_STEP_SUMMARY');
if (is_string($summary) && $summary !== '') {
    file_put_contents($summary, "### Code coverage (NFR-011)\n\n" . $table, FILE_APPEND);
}

exit($failed ? 1 : 0);
