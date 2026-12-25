<?php
declare(strict_types=1);

// Applies sql/*.sql migrations in declared order, each once. Safe to run repeatedly
// and concurrently (protected by a PostgreSQL session advisory lock).
//
// Usage: php scripts/migrate.php
// Exit codes:
//   0 = schema ready
//   1 = config missing/invalid or database connection failed
//   2 = a migration file failed (rolled back)
//   3 = refused (sql/ manifest mismatch, unknown newer migration, or migration gap)
//   4 = connected, but advisory lock or migration table unavailable

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/../lib/autoload.php';

use CNA\App\Config;
use CNA\App\Database;

const CNA_MIGRATE_CONFIG_OR_DB = 1;
const CNA_MIGRATE_FAILED = 2;
const CNA_MIGRATE_REFUSED = 3;
const CNA_MIGRATE_UNAVAILABLE = 4;

function cna_migrate_stop(int $code, string $message): never
{
    fwrite(STDERR, "migrate: {$message}\n");
    exit($code);
}

/**
 * @param array<int, mixed> $params
 */
function cna_migrate_sql(\PgSql\Connection $db, string $sql, array $params, int $code, string $what): \PgSql\Result
{
    $result = $params !== [] ? @pg_query_params($db, $sql, $params) : @pg_query($db, $sql);
    if ($result === false) {
        $error = trim((string) pg_last_error($db));
        @pg_query($db, 'ROLLBACK');
        cna_migrate_stop($code, "{$what}: {$error}");
    }
    return $result;
}

$sqlDir = dirname(__DIR__) . '/sql';
$manifestProblem = Database::schemaManifestProblem($sqlDir);
if ($manifestProblem !== null) {
    cna_migrate_stop(CNA_MIGRATE_REFUSED, $manifestProblem[1] . ' Nothing was changed.');
}

try {
    $config = Config::load();
} catch (\Throwable $e) {
    cna_migrate_stop(CNA_MIGRATE_CONFIG_OR_DB, $e->getMessage());
}

try {
    $db = Database::connect($config);
} catch (\Throwable $e) {
    cna_migrate_stop(CNA_MIGRATE_CONFIG_OR_DB, $e->getMessage());
}

$lockCheck = cna_migrate_sql(
    $db,
    "SELECT pg_try_advisory_lock(hashtext('cna_migrate'))",
    [],
    CNA_MIGRATE_UNAVAILABLE,
    'advisory lock'
);
if (pg_fetch_result($lockCheck, 0, 0) !== 't') {
    echo "waiting for another migration runner\n";
    cna_migrate_sql(
        $db,
        "SELECT pg_advisory_lock(hashtext('cna_migrate'))",
        [],
        CNA_MIGRATE_UNAVAILABLE,
        'advisory lock'
    );
}

cna_migrate_sql(
    $db,
    'CREATE TABLE IF NOT EXISTS cna_schema_migrations (
        version TEXT PRIMARY KEY,
        applied_at TIMESTAMPTZ NOT NULL DEFAULT now()
    )',
    [],
    CNA_MIGRATE_UNAVAILABLE,
    'migration table'
);

$appliedRes = cna_migrate_sql(
    $db,
    'SELECT version FROM cna_schema_migrations ORDER BY version',
    [],
    CNA_MIGRATE_UNAVAILABLE,
    'read applied migrations'
);
$appliedRows = pg_fetch_all($appliedRes);
$applied = is_array($appliedRows) ? array_column($appliedRows, 'version') : [];
$known = Database::SCHEMA_MIGRATIONS;

$unknown = array_values(array_diff($applied, $known));
if ($unknown !== []) {
    cna_migrate_stop(
        CNA_MIGRATE_REFUSED,
        'the database has migrations this code does not know (' . implode(', ', $unknown)
        . '). It is newer than this checkout; nothing was changed.'
    );
}

$seenMissing = null;
foreach ($known as $version) {
    $isApplied = in_array($version, $applied, true);
    if (!$isApplied && $seenMissing === null) {
        $seenMissing = $version;
    } elseif ($isApplied && $seenMissing !== null) {
        cna_migrate_stop(
            CNA_MIGRATE_REFUSED,
            "{$version} is applied but earlier {$seenMissing} is not. Restore a backup or fix manually; nothing was changed."
        );
    }
}

foreach ($known as $version) {
    if (in_array($version, $applied, true)) {
        echo "already applied: {$version}\n";
        continue;
    }
    $file = $sqlDir . '/' . $version . '.sql';
    $sql = @file_get_contents($file);
    if ($sql === false) {
        cna_migrate_stop(CNA_MIGRATE_FAILED, "cannot read {$file}");
    }

    cna_migrate_sql($db, 'BEGIN', [], CNA_MIGRATE_FAILED, "begin {$version}");
    cna_migrate_sql($db, $sql, [], CNA_MIGRATE_FAILED, "failed {$version} (rolled back)");
    cna_migrate_sql(
        $db,
        'INSERT INTO cna_schema_migrations (version) VALUES ($1) ON CONFLICT (version) DO NOTHING',
        [$version],
        CNA_MIGRATE_FAILED,
        "record {$version}"
    );
    cna_migrate_sql($db, 'COMMIT', [], CNA_MIGRATE_FAILED, "commit {$version}");
    echo "applied: {$version}\n";
}

cna_migrate_sql(
    $db,
    "SELECT pg_advisory_unlock(hashtext('cna_migrate'))",
    [],
    CNA_MIGRATE_UNAVAILABLE,
    'advisory unlock'
);

echo 'schema ready: ' . Database::SCHEMA_VERSION . "\n";
