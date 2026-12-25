#!/usr/bin/env php
<?php
declare(strict_types=1);

/**
 * Campaign for North Africa (1940-43) — Autonomous Background Worker Daemon.
 *
 * Launched by scripts/service.sh. Polls PostgreSQL for campaigns where
 * `auto_run = TRUE AND status = 'running'`, advances one phase per due tick
 * respecting each campaign's `speed_ms`, handles SIGTERM/SIGINT gracefully,
 * and isolates exceptions per campaign so the daemon never crashes.
 *
 * CLI flags:
 *   --once   Execute a single poll cycle and exit (useful for diagnostics/testing)
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "worker.php must be run from CLI.\n");
    exit(1);
}

require_once dirname(__DIR__) . '/lib/autoload.php';

use CNA\AI\SimulationRunner;
use CNA\App\CampaignStore;
use CNA\App\Config;
use CNA\App\Database;
use CNA\Data\DataLoader;
use CNA\Engine\GameState;

$runOnce = in_array('--once', $argv ?? [], true);
$running = true;

$log = static function (string $level, string $message): void {
    $ts = gmdate('Y-m-d\TH:i:s\Z');
    fwrite(STDOUT, "[{$ts}] [cna-worker] [{$level}] {$message}\n");
    fflush(STDOUT);
};

// Register POSIX signal handlers for clean DwemerDistro service stop
if (function_exists('pcntl_async_signals') && function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    $shutdownHandler = static function (int $sig) use (&$running, $log): void {
        $sigName = $sig === SIGTERM ? 'SIGTERM' : ($sig === SIGINT ? 'SIGINT' : (string) $sig);
        $log('INFO', "Received {$sigName}; finishing active step and shutting down cleanly.");
        $running = false;
    };
    pcntl_signal(SIGTERM, $shutdownHandler);
    pcntl_signal(SIGINT, $shutdownHandler);
}

try {
    $config = Config::load();
} catch (\Throwable $e) {
    $log('ERROR', 'Failed to load configuration: ' . $e->getMessage());
    exit(1);
}

$pollMs = max(100, (int) ($config['worker']['poll_interval_ms'] ?? 500));
$maxPhasesPerTick = max(1, min(10, (int) ($config['worker']['max_phases_per_tick'] ?? 1)));
$dataLoader = new DataLoader(dirname(__DIR__) . '/data', dirname(__DIR__));

$log('INFO', sprintf('Worker starting (pid=%d, poll=%dms, max_phases=%d, once=%s).', getmypid() ?: 0, $pollMs, $maxPhasesPerTick, $runOnce ? 'true' : 'false'));

/** @var \PgSql\Connection|null $db */
$db = null;
/** @var CampaignStore|null $store */
$store = null;
/** @var array<string, int> Monotonic hrtime(true) ns of last step per campaign */
$lastStepNs = [];
/** @var array<string, SimulationRunner> Per-campaign runner cache to retain staff consultation state */
$runners = [];
/** @var array<string, int> Consecutive error counts per campaign */
$errorCounts = [];

$ensureDb = static function () use (&$db, &$store, &$runners, $config, $log): bool {
    if ($db !== null && @pg_connection_status($db) === PGSQL_CONNECTION_OK) {
        return true;
    }
    try {
        $db = Database::connect($config);
        $problem = Database::schemaProblem($db);
        if ($problem !== null) {
            $log('WARN', "Database schema not ready ({$problem[0]}): {$problem[1]}");
            @pg_close($db);
            $db = null;
            $store = null;
            $runners = [];
            return false;
        }
        $store = new CampaignStore($db);
        $runners = [];
        if (@pg_query($db, 'LISTEN cna_campaign_wake') === false) {
            $log('WARN', 'Failed to subscribe to LISTEN cna_campaign_wake: ' . trim((string) pg_last_error($db)));
        } else {
            $log('INFO', 'Subscribed to PostgreSQL LISTEN cna_campaign_wake.');
        }
        $log('INFO', 'Connected to PostgreSQL and verified schema ' . Database::SCHEMA_VERSION . '.');
        return true;
    } catch (\Throwable $e) {
        $log('WARN', 'PostgreSQL unavailable: ' . $e->getMessage());
        $db = null;
        $store = null;
        $runners = [];
        return false;
    }
};

while ($running) {
    if (!$ensureDb() || $store === null) {
        if ($runOnce) {
            exit(1);
        }
        usleep(min(5_000_000, $pollMs * 4000));
        continue;
    }

    try {
        $campaigns = $store->listAutoRunCampaigns();
    } catch (\Throwable $e) {
        $log('ERROR', 'Failed to poll auto-run campaigns: ' . $e->getMessage());
        if ($db !== null) {
            @pg_close($db);
        }
        $db = null;
        $store = null;
        if ($runOnce) {
            exit(1);
        }
        usleep(2_000_000);
        continue;
    }

    $nowNs = hrtime(true);
    $activeIds = [];

    foreach ($campaigns as $summary) {
        if (!$running) {
            break;
        }

        $cid = (string) ($summary['id'] ?? '');
        if ($cid === '') {
            continue;
        }
        $activeIds[$cid] = true;

        $speedMs = max(100, (int) ($summary['speed_ms'] ?? ($config['worker']['default_speed_ms'] ?? 1500)));
        $lastNs = $lastStepNs[$cid] ?? 0;
        $elapsedMs = $lastNs > 0 ? (int) (($nowNs - $lastNs) / 1_000_000) : $speedMs;
        if ($elapsedMs < $speedMs) {
            continue;
        }

        try {
            $full = $store->getCampaign($cid, true);
            if ($full === null || !$full['auto_run'] || $full['status'] !== 'running') {
                continue;
            }
            if (!isset($full['state']) || !is_array($full['state'])) {
                throw new \RuntimeException("Campaign {$cid} has missing or invalid state_json.");
            }

            $state = GameState::fromArray($full['state']);
            $aiConfig = is_array($full['ai_config'] ?? null) ? $full['ai_config'] : [];

            if (!isset($runners[$cid])) {
                $runners[$cid] = new SimulationRunner($dataLoader, $store, $config);
            }
            $runner = $runners[$cid];

            $res = $runner->stepPhases($state, $maxPhasesPerTick, $cid, [
                'ai_config' => $aiConfig,
            ]);

            $lastStepNs[$cid] = hrtime(true);
            $errorCounts[$cid] = 0;

            if (!empty($res['paused_for_human'])) {
                $store->updateControl($cid, [
                    'auto_run' => false,
                    'status' => 'paused',
                ]);
                $log('INFO', sprintf(
                    'Campaign %s paused for human (%s/%s) at GT %d.%d [%s].',
                    $cid,
                    (string) ($res['waiting_side'] ?? 'unknown'),
                    (string) ($res['waiting_role'] ?? 'unknown'),
                    (int) $res['turn'],
                    (int) $res['opstage'],
                    (string) $res['phase']
                ));
            } elseif (!empty($res['finished'])) {
                $log('INFO', sprintf(
                    'Campaign %s finished: %s (%s) at GT %d.%d.',
                    $cid,
                    (string) ($res['victory']['status'] ?? 'finished'),
                    (string) ($res['victory']['level'] ?? 'none'),
                    (int) $res['turn'],
                    (int) $res['opstage']
                ));
                unset($runners[$cid], $lastStepNs[$cid]);
            } else {
                $log('INFO', sprintf(
                    'Campaign %s stepped %d phase(s) -> GT %d.%d [%s] (cmds=%d, events=%d, msgs=%d).',
                    $cid,
                    (int) ($res['steps_completed'] ?? 0),
                    (int) $res['turn'],
                    (int) $res['opstage'],
                    (string) $res['phase'],
                    (int) ($res['commands_executed'] ?? 0),
                    count($res['events'] ?? []),
                    count($res['messages'] ?? [])
                ));
            }
        } catch (\Throwable $e) {
            $errCount = ($errorCounts[$cid] ?? 0) + 1;
            $errorCounts[$cid] = $errCount;
            $lastStepNs[$cid] = hrtime(true);
            $log('ERROR', sprintf(
                'Campaign %s error #%d (%s): %s',
                $cid,
                $errCount,
                get_class($e),
                $e->getMessage()
            ));

            // Pause failing campaign after 3 consecutive errors so it does not spin
            if ($errCount >= 3) {
                try {
                    $store->updateControl($cid, ['auto_run' => false, 'status' => 'paused']);
                    $log('WARN', "Paused campaign {$cid} after {$errCount} consecutive errors.");
                } catch (\Throwable $inner) {
                    $log('ERROR', "Failed to pause errored campaign {$cid}: " . $inner->getMessage());
                }
                unset($runners[$cid]);
            }
        }
    }

    // Evict cached runners for campaigns no longer auto-running
    foreach (array_keys($runners) as $cachedId) {
        if (!isset($activeIds[$cachedId])) {
            unset($runners[$cachedId], $lastStepNs[$cachedId]);
        }
    }

    if ($runOnce) {
        break;
    }

    // Sleep in short slices (100ms) so SIGTERM exits promptly and LISTEN wakeups break early
    $remainingUs = $pollMs * 1000;
    while ($running && $remainingUs > 0) {
        if ($db !== null && function_exists('pg_get_notify') && @pg_connection_status($db) === PGSQL_CONNECTION_OK) {
            $notify = @pg_get_notify($db, PGSQL_ASSOC);
            if (is_array($notify)) {
                while (is_array(@pg_get_notify($db, PGSQL_ASSOC))) {
                    // Drain any queued notifications so the next cycle starts cleanly
                }
                $log('INFO', 'Woken by cna_campaign_wake: ' . (string) ($notify['payload'] ?? ''));
                break;
            }
        }
        $slice = min(100_000, $remainingUs);
        usleep($slice);
        $remainingUs -= $slice;
    }
}

// Graceful shutdown: checkpoint any remaining cached running campaigns and close DB
if ($store !== null && $runners !== []) {
    foreach (array_keys($runners) as $cid) {
        try {
            $store->createCheckpoint($cid, 'shutdown', 'Worker graceful shutdown checkpoint');
            $log('INFO', "Saved shutdown checkpoint for campaign {$cid}.");
        } catch (\Throwable $e) {
            $log('WARN', "Shutdown checkpoint skipped for {$cid}: " . $e->getMessage());
        }
    }
}

if ($db !== null) {
    @pg_close($db);
}

$log('INFO', 'Worker exited cleanly.');
exit(0);
