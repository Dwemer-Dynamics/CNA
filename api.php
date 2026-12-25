<?php
declare(strict_types=1);

/**
 * Campaign for North Africa (1940-43) — Unified REST JSON API Router.
 * Implements every endpoint in docs/ARCHITECTURE.md §6 with consistent envelopes,
 * CSRF / Bearer authentication on all POST routes, ETag caching on map_static,
 * and graceful JSON errors when config/PostgreSQL is unavailable.
 */

require_once __DIR__ . '/lib/autoload.php';

use CNA\Api\AiApi;
use CNA\Api\CampaignApi;
use CNA\Api\CommandApi;
use CNA\Api\MapApi;
use CNA\Api\ReplayApi;
use CNA\Api\SettingsApi;
use CNA\App\CampaignStore;
use CNA\App\Config;
use CNA\App\Database;
use CNA\App\Http;
use CNA\Data\DataLoader;

ini_set('display_errors', '0');

$action = strtolower(trim((string) ($_GET['action'] ?? '')));
if ($action === '') {
    Http::fail(400, 'missing_action', 'Query parameter "action" is required.');
}

$data = new DataLoader(__DIR__ . '/data', __DIR__);

/**
 * Loads config/config.php cleanly or responds with a structured JSON error.
 *
 * @return array<string, mixed>
 */
$requireConfig = static function (): array {
    try {
        return Config::load();
    } catch (\Throwable $e) {
        error_log('cna api config error: ' . $e->getMessage());
        Http::fail(503, 'server_not_configured', 'Server configuration (config/config.php) is missing or invalid.');
    }
};

/**
 * Connects to PostgreSQL and verifies schema migrations, or responds cleanly with 503.
 *
 * @param array<string, mixed> $config
 */
$requireStore = static function (array $config): CampaignStore {
    try {
        $conn = Database::connect($config);
    } catch (\Throwable $e) {
        error_log('cna api db connect error: ' . $e->getMessage());
        Http::fail(503, 'database_unavailable', 'PostgreSQL database is currently unavailable.');
    }

    $problem = Database::schemaProblem($conn, __DIR__ . '/sql');
    if ($problem !== null) {
        Http::fail(503, $problem[0], $problem[1]);
    }

    return new CampaignStore($conn);
};

try {
    switch ($action) {
        // ── Health & Diagnostics ──────────────────────────────────────────
        case 'health':
            Http::requireMethod('GET');
            $entries = [];

            $config = Config::tryLoad();
            $configOk = $config !== null;
            $entries[] = [
                'key' => 'config',
                'ok' => $configOk,
                'detail' => $configOk ? 'config/config.php loaded' : 'config/config.php missing or unconfigured',
            ];

            $dbOk = false;
            $schemaOk = false;
            $schemaDetail = 'skipped (no database)';
            $workerRunning = false;
            $workerPid = null;

            if ($configOk) {
                try {
                    $conn = Database::connect($config);
                    $dbOk = true;
                    $entries[] = ['key' => 'database', 'ok' => true, 'detail' => 'PostgreSQL connected'];

                    $problem = Database::schemaProblem($conn, __DIR__ . '/sql');
                    $schemaOk = $problem === null;
                    $schemaDetail = $schemaOk ? Database::SCHEMA_VERSION : $problem[1];
                    $entries[] = ['key' => 'schema', 'ok' => $schemaOk, 'detail' => $schemaDetail];
                } catch (\Throwable $e) {
                    $entries[] = ['key' => 'database', 'ok' => false, 'detail' => 'PostgreSQL connection failed'];
                    $entries[] = ['key' => 'schema', 'ok' => false, 'detail' => $schemaDetail];
                }

                $pidFile = (string) ($config['worker']['pid_file'] ?? '/tmp/cna_worker.pid');
                if (is_file($pidFile) && is_readable($pidFile)) {
                    $rawPid = trim((string) @file_get_contents($pidFile));
                    if (ctype_digit($rawPid) && (int) $rawPid > 0) {
                        $pid = (int) $rawPid;
                        $alive = is_dir("/proc/{$pid}")
                            || (function_exists('posix_kill') && (@posix_kill($pid, 0) || (function_exists('posix_get_last_error') && posix_get_last_error() === 1)));
                        if ($alive) {
                            $cmdline = is_readable("/proc/{$pid}/cmdline")
                                ? (string) @file_get_contents("/proc/{$pid}/cmdline")
                                : 'worker.php';
                            if ($cmdline === '' || str_contains($cmdline, 'worker.php')) {
                                $workerRunning = true;
                                $workerPid = $pid;
                            }
                        }
                    }
                }
            } else {
                $entries[] = ['key' => 'database', 'ok' => false, 'detail' => 'config not loaded'];
                $entries[] = ['key' => 'schema', 'ok' => false, 'detail' => 'config not loaded'];
            }

            $entries[] = [
                'key' => 'worker',
                'ok' => $workerRunning ? true : null,
                'detail' => $workerRunning ? "running (pid {$workerPid})" : 'stopped',
            ];

            $tableCount = count(glob(__DIR__ . '/data/tables/*.json') ?: []);
            $errataCount = count(glob(__DIR__ . '/data/errata/E-*.json') ?: []);
            $scenarioCount = count(glob(__DIR__ . '/data/scenarios/*.json') ?: []);
            $entries[] = [
                'key' => 'data',
                'ok' => $tableCount >= 78 && $scenarioCount >= 9,
                'detail' => "{$tableCount} tables, {$errataCount} errata, {$scenarioCount} scenarios",
            ];

            $overallOk = $configOk && $dbOk && $schemaOk;
            $healthPayload = [
                'ok' => $overallOk,
                'service' => 'cna',
                'name' => 'Campaign for North Africa (1940-43)',
                'schema' => $schemaOk ? Database::SCHEMA_VERSION : null,
                'expected_schema' => Database::SCHEMA_VERSION,
                'worker' => [
                    'running' => $workerRunning,
                    'pid' => $workerPid,
                ],
                'data' => [
                    'tables' => $tableCount,
                    'errata' => $errataCount,
                    'scenarios' => $scenarioCount,
                ],
                'entries' => $entries,
            ];

            if (!$overallOk) {
                $errCode = !$configOk ? 'server_not_configured' : (!$dbOk ? 'database_unavailable' : 'not_migrated');
                Http::sendJson(503, [
                    'ok' => false,
                    'error' => ['code' => $errCode, 'message' => $schemaDetail],
                    'data' => $healthPayload,
                ]);
            }
            Http::ok($healthPayload);

        // ── Stateless Map, Scenarios & Rules ──────────────────────────────
        case 'scenarios':
            Http::requireMethod('GET');
            $mapApi = new MapApi($data);
            Http::ok($mapApi->scenarios());

        case 'map_static':
            Http::requireMethod('GET');
            $mapApi = new MapApi($data);
            $etag = $mapApi->mapStaticEtag();
            $ifNoneMatch = trim((string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''));
            $quoted = '"' . $etag . '"';
            if (PHP_SAPI !== 'cli' && $ifNoneMatch !== '' && ($ifNoneMatch === $quoted || $ifNoneMatch === 'W/' . $quoted)) {
                http_response_code(304);
                header('ETag: ' . $quoted);
                header('Cache-Control: public, max-age=86400');
                exit(0);
            }
            Http::sendEtagJson(['ok' => true, 'data' => $mapApi->mapStatic()], $etag, 86400);

        case 'rules_lookup':
            Http::requireMethod('GET');
            $ref = trim((string) ($_GET['ref'] ?? ($_GET['q'] ?? '')));
            if ($ref === '') {
                Http::fail(400, 'bad_request', 'Query parameter "ref" is required.');
            }
            $limit = isset($_GET['limit']) ? max(1, min(50, (int) $_GET['limit'])) : 10;
            $mapApi = new MapApi($data);
            Http::ok($mapApi->rulesLookup($ref, $limit));

        case 'tables_list':
            Http::requireMethod('GET');
            $mapApi = new MapApi($data);
            Http::ok($mapApi->tablesList());

        case 'table_data':
            Http::requireMethod('GET');
            $tableName = Http::requireId($_GET['name'] ?? null, 'name', 1, 80);
            $applyErrata = !isset($_GET['raw']) || $_GET['raw'] !== '1';
            $mapApi = new MapApi($data);
            Http::ok($mapApi->tableData($tableName, $applyErrata));

        // ── Campaigns ─────────────────────────────────────────────────────
        case 'campaigns':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $limit = isset($_GET['limit']) ? max(1, min(500, (int) $_GET['limit'])) : 100;
            Http::ok((new CampaignApi($store, $data, $config))->list($limit));

        case 'campaign_create':
            Http::requireMethod('POST');
            $config = $requireConfig();
            Http::requireAuth($config);
            $store = $requireStore($config);
            $body = Http::readJsonBody();
            Http::ok((new CampaignApi($store, $data, $config))->create($body), 201);

        case 'campaign_state':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $id = Http::requireId($_GET['id'] ?? null, 'id');
            $perspective = (string) ($_GET['perspective'] ?? 'auto');
            $eventsLimit = isset($_GET['events_limit']) ? max(1, min(200, (int) $_GET['events_limit'])) : 50;
            Http::ok((new CampaignApi($store, $data, $config))->state($id, $perspective, $eventsLimit));

        case 'campaign_step':
            Http::requireMethod('POST');
            $config = $requireConfig();
            Http::requireAuth($config);
            $store = $requireStore($config);
            $body = Http::readJsonBody();
            $cid = Http::requireId($body['campaign_id'] ?? ($body['id'] ?? null), 'campaign_id');
            $count = isset($body['count']) ? max(1, min(20, (int) $body['count'])) : 1;
            Http::ok((new CampaignApi($store, $data, $config))->step($cid, $count));

        case 'campaign_control':
            Http::requireMethod('POST');
            $config = $requireConfig();
            Http::requireAuth($config);
            $store = $requireStore($config);
            $body = Http::readJsonBody();
            $cid = Http::requireId($body['campaign_id'] ?? ($body['id'] ?? null), 'campaign_id');
            Http::ok((new CampaignApi($store, $data, $config))->control($cid, $body));

        case 'campaign_takeover':
            Http::requireMethod('POST');
            $config = $requireConfig();
            Http::requireAuth($config);
            $store = $requireStore($config);
            $body = Http::readJsonBody();
            $cid = Http::requireId($body['campaign_id'] ?? ($body['id'] ?? null), 'campaign_id');
            Http::ok((new CampaignApi($store, $data, $config))->takeover($cid, $body));

        // ── Commands & Legal Actions ──────────────────────────────────────
        case 'command_submit':
            Http::requireMethod('POST');
            $config = $requireConfig();
            Http::requireAuth($config);
            $store = $requireStore($config);
            $body = Http::readJsonBody();
            $cid = Http::requireId($body['campaign_id'] ?? ($body['id'] ?? null), 'campaign_id');
            $command = is_array($body['command'] ?? null) ? $body['command'] : null;
            if ($command === null) {
                Http::fail(400, 'bad_request', 'Field "command" must be a JSON object.');
            }
            $res = (new CommandApi($data, $store))->submit($cid, $command);
            if (!($res['accepted'] ?? false)) {
                Http::sendJson(422, [
                    'ok' => false,
                    'error' => [
                        'code' => 'illegal_command',
                        'message' => (string) ($res['error'] ?? 'Command rejected.'),
                    ],
                    'data' => $res,
                ]);
            }
            Http::ok($res);

        case 'legal_actions':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            $unitId = isset($_GET['unit_id']) && is_string($_GET['unit_id']) && $_GET['unit_id'] !== ''
                ? Http::requireId($_GET['unit_id'], 'unit_id', 1, 128)
                : null;
            $hex = isset($_GET['hex']) && is_string($_GET['hex']) && $_GET['hex'] !== ''
                ? Http::requireId($_GET['hex'], 'hex', 4, 8)
                : null;
            $perspective = (string) ($_GET['perspective'] ?? 'auto');
            Http::ok((new CommandApi($data, $store))->legalActions($cid, $unitId, $hex, $perspective));

        // ── Events, Replay & Checkpoints ──────────────────────────────────
        case 'events':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            $afterSeq = isset($_GET['after_seq']) ? max(0, (int) $_GET['after_seq']) : 0;
            $limit = isset($_GET['limit']) ? max(1, min(500, (int) $_GET['limit'])) : 100;
            $category = isset($_GET['category']) ? (string) $_GET['category'] : null;
            $perspective = (string) ($_GET['perspective'] ?? 'auto');
            Http::ok((new ReplayApi($store, $data))->events($cid, $afterSeq, $limit, $category, $perspective));

        case 'replay_timeline':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            Http::ok((new ReplayApi($store, $data))->timeline($cid));

        case 'replay_snapshot':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            $seq = isset($_GET['seq']) ? max(0, (int) $_GET['seq']) : 0;
            $perspective = (string) ($_GET['perspective'] ?? 'auto');
            Http::ok((new ReplayApi($store, $data))->snapshot($cid, $seq, $perspective));

        case 'replay_export':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            $perspective = (string) ($_GET['perspective'] ?? 'auto');
            Http::ok((new ReplayApi($store, $data))->exportFullLog($cid, $perspective));

        case 'checkpoint_create':
            Http::requireMethod('POST');
            $config = $requireConfig();
            Http::requireAuth($config);
            $store = $requireStore($config);
            $body = Http::readJsonBody();
            $cid = Http::requireId($body['campaign_id'] ?? ($body['id'] ?? null), 'campaign_id');
            $label = isset($body['label']) && is_string($body['label']) ? trim($body['label']) : null;
            Http::ok((new ReplayApi($store, $data))->createCheckpoint($cid, $label), 201);

        case 'checkpoint_branch':
            Http::requireMethod('POST');
            $config = $requireConfig();
            Http::requireAuth($config);
            $store = $requireStore($config);
            $body = Http::readJsonBody();
            $cid = Http::requireId($body['campaign_id'] ?? ($body['id'] ?? null), 'campaign_id');
            $cpId = isset($body['checkpoint_id']) && is_numeric($body['checkpoint_id']) ? (int) $body['checkpoint_id'] : 0;
            if ($cpId <= 0) {
                Http::fail(400, 'bad_request', 'Field "checkpoint_id" must be a positive integer.');
            }
            $name = isset($body['name']) && is_string($body['name']) ? trim($body['name']) : '';
            Http::ok((new ReplayApi($store, $data))->branchFromCheckpoint($cid, $cpId, $name), 201);

        // ── AI Command Staff & LLM Connector ──────────────────────────────
        case 'staff_messages':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            $side = isset($_GET['side']) ? (string) $_GET['side'] : null;
            $limit = isset($_GET['limit']) ? max(1, min(500, (int) $_GET['limit'])) : 60;
            $afterId = isset($_GET['after_id']) && is_numeric($_GET['after_id']) ? (int) $_GET['after_id'] : null;
            Http::ok((new AiApi($store, $data, $config))->staffMessages($cid, $side, $limit, $afterId));

        case 'ai_decisions':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            $side = isset($_GET['side']) ? (string) $_GET['side'] : null;
            $limit = isset($_GET['limit']) ? max(1, min(500, (int) $_GET['limit'])) : 80;
            $afterId = isset($_GET['after_id']) && is_numeric($_GET['after_id']) ? (int) $_GET['after_id'] : null;
            Http::ok((new AiApi($store, $data, $config))->decisions($cid, $side, $limit, $afterId));

        case 'ai_memory':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            $side = isset($_GET['side']) ? (string) $_GET['side'] : null;
            $query = isset($_GET['query']) ? (string) $_GET['query'] : (isset($_GET['q']) ? (string) $_GET['q'] : null);
            $limit = isset($_GET['limit']) ? max(1, min(100, (int) $_GET['limit'])) : 20;
            Http::ok((new AiApi($store, $data, $config))->memory($cid, $side, $query, $limit));

        case 'campaign_aar':
            Http::requireMethod('GET');
            $store = $requireStore($requireConfig());
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            Http::ok((new ReplayApi($store, $data))->aarBooklet($cid, (string) ($_GET['perspective'] ?? 'auto')));

        case 'ai_telemetry':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            Http::ok((new AiApi($store, $data, $config))->telemetry($cid, (string) ($_GET['side'] ?? 'all')));

        case 'ai_learning':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            Http::ok((new AiApi($store, $data, $config))->learning($cid, (string) ($_GET['side'] ?? 'all')));

        case 'ai_councils':
            Http::requireMethod('GET');
            $config = $requireConfig();
            $store = $requireStore($config);
            $cid = Http::requireId($_GET['id'] ?? null, 'id');
            $side = isset($_GET['side']) ? (string) $_GET['side'] : null;
            $limit = isset($_GET['limit']) ? max(1, min(200, (int) $_GET['limit'])) : 30;
            Http::ok((new AiApi($store, $data, $config))->councils($cid, $side, $limit));

        case 'staff_directive':
            Http::requireMethod('POST');
            $config = $requireConfig();
            Http::requireAuth($config);
            $store = $requireStore($config);
            $body = Http::readJsonBody();
            $cid = Http::requireId($body['campaign_id'] ?? ($body['id'] ?? null), 'campaign_id');
            Http::ok((new AiApi($store, $data, $config))->staffDirective($cid, $body));

        case 'llm_test':
            Http::requireMethod('POST');
            $config = $requireConfig();
            Http::requireAuth($config);
            $body = Http::readJsonBody();
            Http::ok((new AiApi(null, $data, $config))->llmTest($body));

        // ── Settings ──────────────────────────────────────────────────────
        case 'settings_get':
            Http::requireMethod('GET');
            $config = $requireConfig();
            Http::ok((new SettingsApi())->get($config));

        case 'settings_save':
            Http::requireMethod('POST');
            $config = $requireConfig();
            Http::requireAuth($config);
            $body = Http::readJsonBody();
            Http::ok((new SettingsApi())->save($body));

        default:
            Http::fail(404, 'unknown_action', "Unknown API action: '{$action}'.");
    }
} catch (InvalidArgumentException $e) {
    Http::fail(400, 'bad_request', $e->getMessage());
} catch (OutOfBoundsException $e) {
    Http::fail(404, 'not_found', $e->getMessage());
} catch (\DomainException $e) {
    Http::fail(409, 'conflict', $e->getMessage());
} catch (\Throwable $e) {
    error_log('cna api unhandled error [' . $action . ']: ' . $e->getMessage());
    Http::fail(500, 'internal_error', 'An internal server error occurred.');
}
