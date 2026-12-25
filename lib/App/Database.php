<?php
declare(strict_types=1);

namespace CNA\App;

use RuntimeException;

final class Database
{
    public const SCHEMA_MIGRATIONS = ['001_initial_schema', '002_ai_council_and_memory', '003_commander_learning_and_rosters'];
    public const SCHEMA_VERSION = '003_commander_learning_and_rosters';

    /**
     * @param array<string, mixed> $config
     */
    public static function connect(array $config): \PgSql\Connection
    {
        if (!function_exists('pg_connect')) {
            throw new RuntimeException('PHP pgsql extension is not loaded.');
        }

        $db = $config['database'] ?? [];
        $quote = static fn(mixed $v): string => "'" . addcslashes((string) $v, "'\\") . "'";

        $dsn = 'host=' . $quote($db['host'] ?? 'localhost')
            . ' port=' . $quote($db['port'] ?? 5432)
            . ' dbname=' . $quote($db['name'] ?? '')
            . ' user=' . $quote($db['user'] ?? 'dwemer')
            . ' password=' . $quote($db['password'] ?? '')
            . ' connect_timeout=5';

        $conn = @pg_connect($dsn, PGSQL_CONNECT_FORCE_NEW);
        if ($conn === false) {
            throw new RuntimeException('PostgreSQL connection failed.');
        }
        return $conn;
    }

    /**
     * Executes a parameterized PostgreSQL query. Never interpolate user data into $sql.
     *
     * @param array<int, mixed> $params
     */
    public static function query(\PgSql\Connection $conn, string $sql, array $params = []): \PgSql\Result
    {
        $result = $params === []
            ? @pg_query($conn, $sql)
            : @pg_query_params($conn, $sql, self::normalizeParams($params));

        if ($result === false) {
            $err = trim((string) pg_last_error($conn));
            error_log('cna db query failed: ' . $err);
            throw new RuntimeException('Database query failed: ' . $err);
        }
        return $result;
    }

    /**
     * @param array<int, mixed> $params
     * @return array<string, mixed>|null
     */
    public static function fetchOne(\PgSql\Connection $conn, string $sql, array $params = []): ?array
    {
        $res = self::query($conn, $sql, $params);
        $row = pg_fetch_assoc($res);
        return is_array($row) ? $row : null;
    }

    /**
     * @param array<int, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public static function fetchAll(\PgSql\Connection $conn, string $sql, array $params = []): array
    {
        $res = self::query($conn, $sql, $params);
        $rows = pg_fetch_all($res);
        return is_array($rows) ? $rows : [];
    }

    /**
     * @param array<int, mixed> $params
     */
    public static function fetchScalar(\PgSql\Connection $conn, string $sql, array $params = []): mixed
    {
        $res = self::query($conn, $sql, $params);
        if (pg_num_rows($res) === 0) {
            return null;
        }
        return pg_fetch_result($res, 0, 0);
    }

    /**
     * Runs a callback inside a PostgreSQL transaction, rolling back on any Throwable.
     *
     * @template T
     * @param callable(\PgSql\Connection): T $fn
     * @return T
     */
    public static function transaction(\PgSql\Connection $conn, callable $fn): mixed
    {
        self::query($conn, 'BEGIN');
        try {
            $result = $fn($conn);
            self::query($conn, 'COMMIT');
            return $result;
        } catch (\Throwable $e) {
            @pg_query($conn, 'ROLLBACK');
            throw $e;
        }
    }

    /**
     * Takes a per-campaign transaction-scoped advisory lock. Must be called inside a transaction.
     */
    public static function lockCampaign(\PgSql\Connection $conn, string $campaignId): void
    {
        self::query(
            $conn,
            "SELECT pg_advisory_xact_lock(hashtext('cna_campaign'), hashtext($1))",
            [$campaignId]
        );
    }

    /**
     * Verifies sql/*.sql matches SCHEMA_MIGRATIONS exactly and in order.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function schemaManifestProblem(?string $sqlDir = null): ?array
    {
        $dir = $sqlDir ?? (dirname(__DIR__, 2) . '/sql');
        $files = array_map(
            static fn(string $file): string => basename($file, '.sql'),
            glob($dir . '/*.sql') ?: []
        );
        sort($files, SORT_STRING);
        if ($files !== self::SCHEMA_MIGRATIONS) {
            return [
                'schema_mismatch',
                'sql/ files (' . implode(', ', $files) . ') do not match Database::SCHEMA_MIGRATIONS ('
                . implode(', ', self::SCHEMA_MIGRATIONS) . ').',
            ];
        }
        return null;
    }

    /**
     * Checks that all declared migrations have been applied and none are unknown.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function schemaProblem(\PgSql\Connection $conn, ?string $sqlDir = null): ?array
    {
        $manifest = self::schemaManifestProblem($sqlDir);
        if ($manifest !== null) {
            return $manifest;
        }

        $res = @pg_query($conn, 'SELECT version FROM cna_schema_migrations ORDER BY version');
        if ($res === false) {
            return [
                'not_migrated',
                'Database schema is not migrated. Run "php scripts/migrate.php".',
            ];
        }

        $rows = pg_fetch_all($res);
        $applied = is_array($rows) ? array_column($rows, 'version') : [];

        $missing = array_values(array_diff(self::SCHEMA_MIGRATIONS, $applied));
        if ($missing !== []) {
            return [
                'not_migrated',
                'Database needs migration ' . $missing[0] . '. Run "php scripts/migrate.php".',
            ];
        }

        $unknown = array_values(array_diff($applied, self::SCHEMA_MIGRATIONS));
        if ($unknown !== []) {
            return [
                'schema_too_new',
                'Database has migrations newer than this checkout: ' . implode(', ', $unknown) . '.',
            ];
        }

        return null;
    }

    /**
     * Normalizes PHP booleans for pg_query_params ('t'/'f' strings avoid empty-string false issues).
     *
     * @param array<int, mixed> $params
     * @return array<int, mixed>
     */
    private static function normalizeParams(array $params): array
    {
        $out = [];
        foreach ($params as $p) {
            if (is_bool($p)) {
                $out[] = $p ? 't' : 'f';
            } elseif (is_string($p)) {
                $out[] = str_replace("\0", '', $p);
            } else {
                $out[] = $p;
            }
        }
        return $out;
    }
}
