<?php
declare(strict_types=1);

// GET health endpoint for DwemerDistro custom mod verification & dashboard status.
// No bearer token required. Checks config, PostgreSQL connectivity, and schema migrations.

require_once __DIR__ . '/lib/autoload.php';

use CNA\App\Config;
use CNA\App\Database;
use CNA\App\Http;

ini_set('display_errors', '0');

if (PHP_SAPI !== 'cli' && (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET')) {
    Http::fail(405, 'method_not_allowed', 'Use GET.');
}

try {
    $config = Config::load();
} catch (\Throwable $e) {
    error_log('cna health: config error: ' . $e->getMessage());
    Http::fail(500, 'server_not_configured', 'The server is not configured.');
}

try {
    $db = Database::connect($config);
} catch (\Throwable $e) {
    error_log('cna health: db error: ' . $e->getMessage());
    Http::fail(503, 'database_unavailable', 'The database is unavailable.');
}

$schemaProblem = Database::schemaProblem($db);
if ($schemaProblem !== null) {
    Http::fail(503, $schemaProblem[0], $schemaProblem[1]);
}

$pidFile = (string) ($config['worker']['pid_file'] ?? '/tmp/cna_worker.pid');
$workerRunning = false;
$workerPid = null;
if (is_file($pidFile) && is_readable($pidFile)) {
    $rawPid = trim((string) @file_get_contents($pidFile));
    if (ctype_digit($rawPid) && (int) $rawPid > 0) {
        $candidatePid = (int) $rawPid;
        $alive = is_dir("/proc/{$candidatePid}")
            || (function_exists('posix_kill') && (@posix_kill($candidatePid, 0) || (function_exists('posix_get_last_error') && posix_get_last_error() === 1)));
        if ($alive) {
            $cmdline = is_readable("/proc/{$candidatePid}/cmdline")
                ? (string) @file_get_contents("/proc/{$candidatePid}/cmdline")
                : 'worker.php';
            if ($cmdline === '' || str_contains($cmdline, 'worker.php')) {
                $workerRunning = true;
                $workerPid = $candidatePid;
            }
        }
    }
}

$tableFiles = glob(__DIR__ . '/data/tables/*.json') ?: [];
$errataFiles = glob(__DIR__ . '/data/errata/E-*.json') ?: [];
$scenarioFiles = glob(__DIR__ . '/data/scenarios/*.json') ?: [];

Http::sendJson(200, [
    'ok' => true,
    'service' => 'cna',
    'name' => 'Campaign for North Africa (1940-43)',
    'schema' => Database::SCHEMA_VERSION,
    'expected_schema' => Database::SCHEMA_VERSION,
    'worker' => [
        'running' => $workerRunning,
        'pid' => $workerPid,
    ],
    'data' => [
        'tables' => count($tableFiles),
        'errata' => count($errataFiles),
        'scenarios' => count($scenarioFiles),
    ],
]);
