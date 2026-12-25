<?php
declare(strict_types=1);

/**
 * Unified CLI test runner for the Campaign for North Africa (1940-43) PHP backend.
 * Discovers and executes DataLayerTest, LandEngineTest, LogisticsAirTest,
 * AiCampaignTest, ApiSmokeTest, and any additional *Test.php files in tests/.
 */

$testsDir = __DIR__;

$orderedSuites = [
    'DataLayerTest.php',
    'LandEngineTest.php',
    'LogisticsAirTest.php',
    'AiCampaignTest.php',
    'ApiSmokeTest.php',
];

// Discover any extra *Test.php files not in the canonical order
$discovered = glob($testsDir . '/*Test.php') ?: [];
sort($discovered, SORT_STRING);
foreach ($discovered as $fullPath) {
    $base = basename($fullPath);
    if (!in_array($base, $orderedSuites, true)) {
        $orderedSuites[] = $base;
    }
}

$verbose = in_array('--verbose', $argv, true) || in_array('-v', $argv, true);
$strictAll = in_array('--strict-all', $argv, true);

$results = [];
$anyFailed = false;
$totalPassedSuites = 0;
$totalFailedSuites = 0;
$totalSkippedSuites = 0;
$overallStart = microtime(true);

foreach ($orderedSuites as $suiteFile) {
    $path = $testsDir . DIRECTORY_SEPARATOR . $suiteFile;
    if (!is_file($path)) {
        $totalSkippedSuites++;
        if ($strictAll) {
            $anyFailed = true;
        }
        $results[] = [
            'suite' => $suiteFile,
            'status' => $strictAll ? 'MISSING' : 'SKIPPED',
            'duration_ms' => 0,
            'summary' => 'File not present',
            'stderr' => '',
        ];
        continue;
    }

    $t0 = microtime(true);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open([PHP_BINARY, $path], $descriptors, $pipes, dirname($testsDir));
    if (!is_resource($proc)) {
        $anyFailed = true;
        $totalFailedSuites++;
        $results[] = [
            'suite' => $suiteFile,
            'status' => 'ERROR',
            'duration_ms' => 0,
            'summary' => 'Failed to spawn PHP process',
            'stderr' => '',
        ];
        continue;
    }

    fclose($pipes[0]);
    $stdout = trim((string) stream_get_contents($pipes[1]));
    $stderr = trim((string) stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    $elapsedMs = (int) round((microtime(true) - $t0) * 1000);

    $lines = $stdout !== '' ? preg_split('/\r?\n/', $stdout) : [];
    $summaryLine = $exitCode === 0 ? 'OK' : 'Failed';
    if ($lines !== false && $lines !== []) {
        for ($li = count($lines) - 1; $li >= 0; $li--) {
            $cand = trim((string) $lines[$li]);
            if ($cand !== '' && preg_match('/^[-=*_#]{3,}$/', $cand) !== 1) {
                $summaryLine = $cand;
                break;
            }
        }
    }

    if ($exitCode === 0) {
        $totalPassedSuites++;
        $status = 'PASS';
    } else {
        $anyFailed = true;
        $totalFailedSuites++;
        $status = 'FAIL';
    }

    $results[] = [
        'suite' => $suiteFile,
        'status' => $status,
        'duration_ms' => $elapsedMs,
        'summary' => $summaryLine,
        'stdout' => $stdout,
        'stderr' => $stderr,
    ];
}

$totalElapsedMs = (int) round((microtime(true) - $overallStart) * 1000);

// Print summary table
echo "\n";
echo "====================================================================================\n";
echo "  Campaign for North Africa (1940-43) — Unified Test Runner Summary\n";
echo "====================================================================================\n";
printf("  %-24s  %-8s  %8s  %s\n", 'Suite', 'Status', 'Time', 'Output');
echo "------------------------------------------------------------------------------------\n";

foreach ($results as $r) {
    printf(
        "  %-24s  %-8s  %6dms  %s\n",
        $r['suite'],
        $r['status'],
        $r['duration_ms'],
        $r['summary']
    );
}

echo "------------------------------------------------------------------------------------\n";
printf(
    "  Totals: %d passed, %d failed, %d skipped  (total time: %dms)\n",
    $totalPassedSuites,
    $totalFailedSuites,
    $totalSkippedSuites,
    $totalElapsedMs
);
echo "====================================================================================\n";

foreach ($results as $r) {
    if ($r['status'] === 'FAIL' || $r['status'] === 'ERROR' || ($verbose && !empty($r['stdout']))) {
        echo "\n--- Details: {$r['suite']} ({$r['status']}) ---\n";
        if (!empty($r['stdout'])) {
            echo $r['stdout'] . "\n";
        }
        if (!empty($r['stderr'])) {
            echo "[STDERR]\n" . $r['stderr'] . "\n";
        }
    }
}

exit($anyFailed ? 1 : 0);
