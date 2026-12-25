<?php
declare(strict_types=1);

/**
 * End-to-End Verification Suite for:
 *  1. PostgreSQL 17 Migration 001 + 002 (cna_ai_councils, cna_ai_decisions, cna_ai_memory + tsvector GIN)
 *  2. True Parallel `curl_multi` Multi-Agent War Council (Round 1 Parallel -> Round 2 Rebuttal -> Round 3 C-in-C)
 *  3. Stage-Level Fast Decision Models (JEV OpenRouter Decisions API + Fast OpenAI-Compatible LLM + Safety Guards)
 *  4. Strict Fog-of-War Isolation across cna_ai_memory, buildOperationalDigest(), and AiApi (player mode)
 *  5. PostgreSQL LISTEN/NOTIFY (`cna_campaign_wake`) & Campaign Branching Preservation
 *  6. Full Autonomous Game-Turn Simulation backed by Real PostgreSQL + Live Local HTTP LLM & JEV Servers
 */

require_once dirname(__DIR__) . '/lib/autoload.php';

use CNA\AI\CommandStaff;
use CNA\AI\DecisionClient;
use CNA\AI\LlmClient;
use CNA\AI\OperationalPlanner;
use CNA\AI\SimulationRunner;
use CNA\AI\TacticalDecisionMaker;
use CNA\Api\AiApi;
use CNA\Api\SettingsApi;
use CNA\App\CampaignStore;
use CNA\App\Config;
use CNA\App\Database;
use CNA\Data\DataLoader;
use CNA\Engine\GameState;

$passed = 0;
$failed = 0;

$check = static function (bool $cond, string $label, string $detail = '') use (&$passed, &$failed): void {
    if ($cond) {
        $passed++;
        echo "  [PASS] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    } else {
        $failed++;
        echo "  [FAIL] {$label}" . ($detail !== '' ? " ({$detail})" : '') . "\n";
    }
};

echo "=== CNA Multi-Agent War Council, Fast Decision Models & PostgreSQL 17 Integration Suite ===\n\n";

$rootDir = dirname(__DIR__);
$data = new DataLoader($rootDir . '/data', $rootDir);

// Find an ephemeral local TCP port for the mock LLM + JEV HTTP server
$sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($sock === false) {
    fwrite(STDERR, "Unable to allocate local TCP port: {$errstr}\n");
    exit(1);
}
$sockName = (string) stream_socket_get_name($sock, false);
fclose($sock);
$port = (int) substr($sockName, strrpos($sockName, ':') + 1);
$baseUrl = "http://127.0.0.1:{$port}";

$tmpDir = sys_get_temp_dir() . '/cna_council_test_' . getmypid();
@mkdir($tmpDir, 0777, true);
$routerPath = $tmpDir . '/mock_ai_router.php';
$logPath = $tmpDir . '/requests.jsonl';

$routerCode = <<<'PHP'
<?php
declare(strict_types=1);

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$raw = (string) file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) {
    $body = [];
}

$logFile = getenv('CNA_MOCK_LOG') ?: '';
if ($logFile !== '') {
    @file_put_contents(
        $logFile,
        json_encode(['uri' => $uri, 'ts' => microtime(true), 'model' => $body['model'] ?? null]) . "\n",
        FILE_APPEND | LOCK_EX
    );
}

// 1. Redirect trap (must be blocked by CURLOPT_FOLLOWLOCATION => false)
if ($uri === '/redirect') {
    header('Location: /api/alpha/decisions', true, 302);
    exit;
}

// 2. OpenRouter JEV Decisions API mock
if ($uri === '/api/alpha/decisions' || str_starts_with($uri, '/jev/')) {
    header('Content-Type: application/json');
    $model = (string) ($body['model'] ?? 'typesafe/jev-1.13');
    $criteria = $body['questions']['decision']['criteria'] ?? [];
    $keys = array_values(array_filter(array_keys($criteria), static fn (string $k): bool => $k !== 'abstain'));

    if ($uri === '/jev/low-confidence') {
        echo json_encode(['answers' => ['decision' => ['type' => 'choice', 'choice' => $keys[0] ?? 'move_first', 'confidence' => 0.21]]]);
        exit;
    }
    if ($uri === '/jev/unoffered') {
        echo json_encode(['answers' => ['decision' => ['type' => 'choice', 'choice' => 'nuke_cairo', 'confidence' => 0.99]]]);
        exit;
    }
    if ($uri === '/jev/abstain') {
        echo json_encode(['answers' => ['decision' => ['type' => 'choice', 'choice' => 'abstain', 'confidence' => 0.85]]]);
        exit;
    }
    if ($uri === '/jev/malformed') {
        echo '{not-valid-json';
        exit;
    }

    // Prefer flank_encircle / air_superiority / emergency_water_pasta / move_first when offered
    $pick = $keys[0] ?? 'move_first';
    foreach (['flank_encircle', 'air_superiority', 'emergency_water_pasta', 'move_first'] as $pref) {
        if (in_array($pref, $keys, true)) {
            $pick = $pref;
            break;
        }
    }
    echo json_encode([
        'model' => $model,
        'answers' => [
            'decision' => [
                'type' => 'choice',
                'choice' => $pick,
                'confidence' => 0.92,
                'rationale' => "JEV selected {$pick} based on theater telemetry.",
            ],
        ],
    ]);
    exit;
}

// 3. Fast OpenAI-compatible Decision LLM endpoint
if ($uri === '/decision-llm/v1/chat/completions') {
    header('Content-Type: application/json');
    echo json_encode([
        'model' => (string) ($body['model'] ?? 'fast-decision-7b'),
        'choices' => [[
            'message' => [
                'content' => json_encode([
                    'choice' => 'armored_fuel_push',
                    'confidence' => 0.88,
                    'rationale' => 'Fuel reserves needed for armored flank sweep.',
                ]),
            ],
        ]],
    ]);
    exit;
}

// 4. OpenAI-compatible Chat Completions endpoint for Multi-Agent War Council
if ($uri === '/v1/chat/completions' || $uri === '/slow/v1/chat/completions') {
    if ($uri === '/slow/v1/chat/completions') {
        usleep(250_000); // 250ms per request to prove curl_multi concurrency!
    }
    header('Content-Type: application/json');

    $sys = (string) ($body['messages'][0]['content'] ?? '');
    $usr = (string) ($body['messages'][1]['content'] ?? '');
    $userObj = json_decode($usr, true);
    if (!is_array($userObj)) {
        $userObj = [];
    }

    // Identify role & round from system/user payload
    $role = 'cinc';
    foreach (['logistics', 'frontline', 'air', 'rear', 'cinc'] as $candRole) {
        if (str_contains(strtolower($sys), "serving as the {$candRole} officer")
            || str_contains(strtolower($sys), "as {$candRole}")
            || strtolower((string) ($userObj['role'] ?? '')) === $candRole) {
            $role = $candRole;
            break;
        }
    }

    $hasSubordinates = !empty($userObj['subordinate_briefs']) || !empty($userObj['round1_briefs']) || !empty($userObj['staff_briefs']);
    $isRebuttal = !$hasSubordinates && (isset($userObj['challenge']) || isset($userObj['challenger_role']) || str_contains(strtolower($sys), 'rebuttal'));

    if ($isRebuttal) {
        $payload = [
            'objective' => 'Hold motorized tempo briefly until forward water dumps reach Sollum, then resume flank push.',
            'posture' => 'offensive',
            'priority_hexes' => ['C4021', 'C4807'],
            'supply_priority' => 'water',
            'air_priority' => 'tactical',
            'risk_tolerance' => 'medium',
            'dispatch' => '[HTTP REBUTTAL] Frontline acknowledges Logistics water warning; shifting to medium risk while securing Sollum wells.',
            'disagreement' => 'We accept water priority, but halting completely hands initiative to the enemy.',
            'recommendations' => ['Escort water convoys to Sollum while keeping armor poised.'],
        ];
    } elseif ($role === 'logistics') {
        $payload = [
            'objective' => 'Stabilize water and fuel dumps before extending motorized spearheads.',
            'posture' => 'consolidate',
            'priority_hexes' => ['C4321', 'C4021'],
            'supply_priority' => 'water',
            'air_priority' => 'recon',
            'risk_tolerance' => 'low',
            'dispatch' => '[HTTP LOGISTICS] Forward water and pasta §52.6 reserves are tight; recommend consolidating dumps before deep drives.',
            'disagreement' => 'LOGISTICS OBJECTION: Pushing offensive columns without forward water dumps risks mass dehydration!',
            'recommendations' => ['Prioritize water convoys and build a forward dump at Bardia/Sollum.'],
        ];
    } elseif ($role === 'frontline') {
        $payload = [
            'objective' => 'Press armored flanking spearhead toward Sollum and Tobruk approaches.',
            'posture' => 'offensive',
            'priority_hexes' => ['C4021', 'C4807'],
            'supply_priority' => 'fuel',
            'air_priority' => 'tactical',
            'risk_tolerance' => 'high',
            'dispatch' => '[HTTP FRONTLINE] Mobile spearheads are ready to strike coastal strongpoints immediately.',
            'disagreement' => null,
            'recommendations' => ['Commit artillery barrage followed by close assault on coastal strongpoints.'],
        ];
    } elseif ($role === 'air') {
        $payload = [
            'objective' => 'Maintain CAP over threatened battle hexes and strike enemy convoys/Malta.',
            'posture' => 'offensive',
            'priority_hexes' => ['C4021'],
            'supply_priority' => 'fuel',
            'air_priority' => 'malta',
            'risk_tolerance' => 'medium',
            'dispatch' => '[HTTP AIR] Fighters positioned for defensive CAP; recommending maritime/Malta pressure.',
            'disagreement' => null,
            'recommendations' => ['Pair fighter escorts with ground-support bombers.'],
        ];
    } elseif ($role === 'rear') {
        $payload = [
            'objective' => 'Secure port garrisons, pipeline, and replacement intake.',
            'posture' => 'consolidate',
            'priority_hexes' => ['C4807'],
            'supply_priority' => 'stores',
            'air_priority' => 'recon',
            'risk_tolerance' => 'low',
            'dispatch' => '[HTTP REAR] Rear ports secured; keeping one garrison battalion per major port.',
            'disagreement' => null,
            'recommendations' => ['Absorb available infantry replacements at rear hubs.'],
        ];
    } else {
        $subNote = $hasSubordinates ? 'Synthesized all 4 specialist briefs and Logistics/Frontline debate.' : 'Issued theater order.';
        $payload = [
            'objective' => 'Execute balanced offensive toward Sollum/Bardia with emergency water convoy priority.',
            'posture' => 'offensive',
            'priority_hexes' => ['C4021', 'C4321'],
            'supply_priority' => 'water',
            'air_priority' => 'tactical',
            'risk_tolerance' => 'medium',
            'dispatch' => "[HTTP C-IN-C ORDER] {$subNote} Advancing at medium risk while Logistics prioritizes water dumps.",
            'disagreement' => null,
            'recommendations' => ['Coordinate barrage before close assault.', 'Keep water convoys shuttling forward.'],
            'memory_notes' => [
                [
                    'kind' => 'aar_lesson',
                    'sector_hex' => 'C4021',
                    'importance' => 82,
                    'summary' => 'Logistics warned against overextending past Sollum without forward water dump; adopted medium-risk tempo.',
                    'tags' => ['water', 'sollum', 'council'],
                ],
            ],
        ];
    }

    echo json_encode([
        'model' => (string) ($body['model'] ?? 'mock-http-council-v1'),
        'choices' => [[
            'message' => [
                'content' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            ],
        ]],
    ]);
    exit;
}

http_response_code(404);
echo json_encode(['error' => "Unknown mock path: {$uri}"]);
PHP;

file_put_contents($routerPath, $routerCode);

// Start local multi-worker PHP HTTP server
$serverProc = null;
$serverPipes = [];
$adminConn = null;
$dbConn = null;
$listenConn = null;
$testDbName = 'cna_council_db_test_' . getmypid();

try {
    $env = array_merge($_ENV, [
        'PHP_CLI_SERVER_WORKERS' => '6',
        'CNA_MOCK_LOG' => $logPath,
    ]);
    $serverProc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", $routerPath],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $serverPipes,
        $tmpDir,
        $env
    );
    $check(is_resource($serverProc), 'Local multi-worker HTTP mock LLM/JEV server started', "port {$port}");

    // Wait up to 3s for HTTP server readiness
    $serverReady = false;
    for ($i = 0; $i < 30; $i++) {
        $fp = @fsockopen('127.0.0.1', $port, $e, $s, 0.2);
        if ($fp !== false) {
            fclose($fp);
            $serverReady = true;
            break;
        }
        usleep(100_000);
    }
    $check($serverReady, 'Local HTTP mock server accepts connections');

    // =========================================================================
    // [1] Parallel curl_multi Concurrency Proof
    // =========================================================================
    echo "\n[1] True Parallel curl_multi Staff Briefings\n";
    $slowClient = new LlmClient([
        'mode' => 'local',
        'base_url' => "{$baseUrl}/slow/v1",
        'model' => 'parallel-test-model',
        'timeout_seconds' => 10,
    ]);
    $t0 = hrtime(true);
    $batchRes = $slowClient->completeBatch([
        'logistics' => ['role' => 'logistics', 'messages' => [['role' => 'system', 'content' => 'serving as the logistics officer'], ['role' => 'user', 'content' => '{}']], 'context' => ['side' => 'axis', 'role' => 'logistics']],
        'frontline' => ['role' => 'frontline', 'messages' => [['role' => 'system', 'content' => 'serving as the frontline officer'], ['role' => 'user', 'content' => '{}']], 'context' => ['side' => 'axis', 'role' => 'frontline']],
        'air'       => ['role' => 'air',       'messages' => [['role' => 'system', 'content' => 'serving as the air officer'], ['role' => 'user', 'content' => '{}']], 'context' => ['side' => 'axis', 'role' => 'air']],
        'rear'      => ['role' => 'rear',      'messages' => [['role' => 'system', 'content' => 'serving as the rear officer'], ['role' => 'user', 'content' => '{}']], 'context' => ['side' => 'axis', 'role' => 'rear']],
    ]);
    $batchMs = (int) round((hrtime(true) - $t0) / 1_000_000);
    $check(count($batchRes) === 4, 'completeBatch returned all 4 role results');
    $check(
        ($batchRes['logistics']['provider'] ?? '') === 'local'
        && ($batchRes['frontline']['provider'] ?? '') === 'local'
        && ($batchRes['air']['provider'] ?? '') === 'local'
        && ($batchRes['rear']['provider'] ?? '') === 'local',
        'All 4 specialist calls succeeded against real HTTP server (not fallback)'
    );
    $check($batchMs < 850, "4 × 250ms HTTP requests completed concurrently via curl_multi", "{$batchMs}ms < 850ms");

    // =========================================================================
    // [2] Fast DecisionClient (JEV + Fast LLM + Safety Guards)
    // =========================================================================
    echo "\n[2] Fast Stage-Level DecisionClient (JEV, Fast LLM & Security Guards)\n";
    $cands = [
        ['id' => 'storm_fortress', 'label' => 'Storm Fortress', 'cues' => 'Direct assault on Tobruk', 'score' => 5],
        ['id' => 'flank_encircle', 'label' => 'Flank & Encircle', 'cues' => 'Desert armored sweep', 'score' => 4],
        ['id' => 'consolidate_front', 'label' => 'Consolidate', 'cues' => 'Rest and water', 'score' => 2],
    ];

    $jevClient = new DecisionClient([
        'enabled' => true,
        'provider' => 'jev',
        'url' => "{$baseUrl}/api/alpha/decisions",
        'model' => 'typesafe/jev-1.13',
        'api_key' => 'test-key-1234',
        'timeout_ms' => 2000,
        'min_confidence' => 0.5,
    ]);
    $d1 = $jevClient->decide('operational_axis', 'GT 10 Axis offensive', 'Pick best axis', 'storm_fortress', $cands);
    $check($d1['source'] === 'provider' && $d1['chosen_id'] === 'flank_encircle' && $d1['confidence'] >= 0.9, 'JEV live HTTP chose flank_encircle with 0.92 confidence', "chosen={$d1['chosen_id']}, conf={$d1['confidence']}");

    $dLow = $jevClient->decide('operational_axis', 'test', 'pick', 'storm_fortress', $cands, ['url' => "{$baseUrl}/jev/low-confidence"]);
    $check($dLow['source'] === 'baseline' && $dLow['chosen_id'] === 'storm_fortress' && $dLow['reason'] === 'low_confidence', 'JEV low confidence (0.21) falls back to baseline', $dLow['reason']);

    $dUnoff = $jevClient->decide('operational_axis', 'test', 'pick', 'storm_fortress', $cands, ['url' => "{$baseUrl}/jev/unoffered"]);
    $check($dUnoff['source'] === 'baseline' && $dUnoff['chosen_id'] === 'storm_fortress' && $dUnoff['reason'] === 'not_offered', 'JEV unoffered ID rejected & falls back to baseline', $dUnoff['reason']);

    $dAbs = $jevClient->decide('operational_axis', 'test', 'pick', 'storm_fortress', $cands, ['url' => "{$baseUrl}/jev/abstain"]);
    $check($dAbs['source'] === 'baseline' && $dAbs['chosen_id'] === 'storm_fortress' && $dAbs['reason'] === 'abstained', 'JEV abstain falls back to baseline', $dAbs['reason']);

    $dRedir = $jevClient->decide('operational_axis', 'test', 'pick', 'storm_fortress', $cands, ['url' => "{$baseUrl}/redirect"]);
    $check($dRedir['source'] === 'baseline' && $dRedir['chosen_id'] === 'storm_fortress', 'HTTP 302 redirect blocked (no redirect following) & falls back', $dRedir['reason']);

    $dMal = $jevClient->decide('operational_axis', 'test', 'pick', 'storm_fortress', $cands, ['url' => "{$baseUrl}/jev/malformed"]);
    $check($dMal['source'] === 'baseline' && $dMal['chosen_id'] === 'storm_fortress', 'Malformed JSON response falls back safely', $dMal['reason']);

    $fastLlmDecision = new DecisionClient([
        'enabled' => true,
        'provider' => 'llm',
        'mode' => 'local',
        'url' => "{$baseUrl}/decision-llm/v1",
        'model' => 'fast-decision-7b',
        'timeout_ms' => 2000,
    ]);
    $dLlm = $fastLlmDecision->decide('logistics_focus', 'Armor low fuel', 'Pick convoy cargo', 'balanced_sustainment', [
        ['id' => 'emergency_water_pasta', 'label' => 'Water', 'cues' => 'Water', 'score' => 2],
        ['id' => 'armored_fuel_push', 'label' => 'Fuel', 'cues' => 'Fuel for armor', 'score' => 4],
        ['id' => 'balanced_sustainment', 'label' => 'Balanced', 'cues' => 'Balanced', 'score' => 5],
    ]);
    $check($dLlm['source'] === 'provider' && $dLlm['chosen_id'] === 'armored_fuel_push', 'Fast OpenAI-compatible Decision LLM chose armored_fuel_push over baseline');

    // =========================================================================
    // [3] Real PostgreSQL 17 Migrations (001 + 002), Memory, Digest, FoW & LISTEN/NOTIFY
    // =========================================================================
    echo "\n[3] Real PostgreSQL 17 Schema 001+002, Memory Search, FoW Isolation & LISTEN/NOTIFY\n";
    $adminConn = @pg_connect("host=localhost port=5432 dbname=postgres user=dwemer password=dwemer connect_timeout=5");
    $check($adminConn !== false, 'Connected to local PostgreSQL 17 as dwemer');
    if ($adminConn === false) {
        throw new RuntimeException('Cannot connect to PostgreSQL 17 for DB integration tests.');
    }

    @pg_query($adminConn, "DROP DATABASE IF EXISTS {$testDbName}");
    $created = @pg_query($adminConn, "CREATE DATABASE {$testDbName}");
    $check($created !== false, "Created scratch database {$testDbName}");

    $dbConfig = Config::defaults();
    $dbConfig['token'] = 'test-bearer-token-0123456789abcdef';
    $dbConfig['database']['name'] = $testDbName;
    $dbConfig['llm'] = array_replace_recursive($dbConfig['llm'], [
        'mode' => 'local',
        'base_url' => "{$baseUrl}/v1",
        'model' => 'council-live-http-v1',
        'timeout_seconds' => 10,
        'decision' => [
            'enabled' => true,
            'provider' => 'jev',
            'url' => "{$baseUrl}/api/alpha/decisions",
            'model' => 'typesafe/jev-1.13',
            'api_key' => 'test-jev-key',
            'timeout_ms' => 2000,
            'min_confidence' => 0.5,
        ],
        'council' => [
            'enabled' => true,
            'mode' => 'council',
            'max_rounds' => 3,
            'rebuttal_enabled' => true,
            'memory_limit' => 8,
            'digest_turns' => 3,
        ],
    ]);

    $dbConn = Database::connect($dbConfig);
    $sqlDir = $rootDir . '/sql';
    foreach (Database::SCHEMA_MIGRATIONS as $ver) {
        $sql = (string) file_get_contents("{$sqlDir}/{$ver}.sql");
        Database::query($dbConn, $sql);
        Database::query($dbConn, 'INSERT INTO cna_schema_migrations (version) VALUES ($1) ON CONFLICT DO NOTHING', [$ver]);
    }
    // Re-run migration 002 to prove idempotency
    Database::query($dbConn, (string) file_get_contents("{$sqlDir}/002_ai_council_and_memory.sql"));
    $problem = Database::schemaProblem($dbConn, $sqlDir);
    $check($problem === null, 'Migrations 001 + 002 applied cleanly and idempotently', Database::SCHEMA_VERSION);

    $store = new CampaignStore($dbConn);
    $state = GameState::fromScenario($data, 'scenario:grazianis-offensive', ['seed' => 19400913, 'mode' => 'spectator']);
    $cmp = $store->createCampaign([
        'name' => 'Council Integration Test',
        'scenario_id' => 'scenario:grazianis-offensive',
        'mode' => 'spectator',
        'seed' => 19400913,
        'state' => $state->toArray(),
    ]);
    $cid = (string) $cmp['id'];
    $check($cid !== '', 'Created PostgreSQL campaign row', $cid);

    // Test PostgreSQL LISTEN / NOTIFY wakeup
    $listenConn = Database::connect($dbConfig);
    Database::query($listenConn, 'LISTEN cna_campaign_wake');
    $store->notifyCampaignWake($cid, 'human_directive_test');
    $gotNotify = null;
    for ($w = 0; $w < 10; $w++) {
        $n = @pg_get_notify($listenConn, PGSQL_ASSOC);
        if (is_array($n)) {
            $gotNotify = $n;
            break;
        }
        usleep(20_000);
    }
    $check(is_array($gotNotify) && ($gotNotify['message'] ?? '') === 'cna_campaign_wake', 'PostgreSQL LISTEN/NOTIFY cna_campaign_wake delivered immediately', (string) ($gotNotify['payload'] ?? ''));

    // Test strict FoW isolation on cna_ai_memory + full-text search
    $store->addAiMemory($cid, [
        'seq' => 0, 'side' => 'axis', 'role' => 'logistics', 'turn' => 1, 'opstage' => 1,
        'kind' => 'logistics_alert', 'sector_hex' => 'C4321', 'importance' => 90,
        'summary' => 'AXIS SECRET: Bardia water well nearly dry; pasta §52.6 supply critical for 10th Army.',
        'tags' => ['water', 'bardia'],
    ]);
    $store->addAiMemory($cid, [
        'seq' => 0, 'side' => 'cw', 'role' => 'frontline', 'turn' => 1, 'opstage' => 1,
        'kind' => 'aar_lesson', 'sector_hex' => 'D3714', 'importance' => 85,
        'summary' => 'CW SECRET: 7th Armoured hidden ambush staged behind Mersa Matruh railhead.',
        'tags' => ['armor', 'matruh'],
    ]);
    $axisSearch = $store->queryAiMemory($cid, 'axis', 'pasta Bardia', 8);
    $cwSearch = $store->queryAiMemory($cid, 'cw', 'pasta Bardia', 8);
    $cwAll = $store->queryAiMemory($cid, 'cw', null, 8);
    $check(count($axisSearch) === 1 && str_contains($axisSearch[0]['summary'], 'AXIS SECRET'), 'PostgreSQL tsvector full-text search retrieves Axis memory');
    $check($cwSearch === [], 'CW memory query NEVER sees Axis secret memory (strict FoW)');
    $check(count($cwAll) === 1 && str_contains($cwAll[0]['summary'], 'CW SECRET'), 'CW memory query returns only CW memories');

    // Test strict FoW isolation in buildOperationalDigest()
    $store->appendEvents($cid, [
        ['turn' => 1, 'opstage' => 1, 'phase' => 'op_truck_convoy', 'category' => 'logistics', 'actor' => 'convoy:axis:1', 'summary' => 'AXIS SECRET REAR CONVOY moved to Tripoli dump', 'cause' => 'convoy_move'],
        ['turn' => 1, 'opstage' => 1, 'phase' => 'op_movement_combat_first', 'category' => 'combat', 'actor' => 'axis', 'summary' => 'Close assault at Sollum C4021', 'cause' => 'close_assault'],
        ['turn' => 1, 'opstage' => 1, 'phase' => 'op_truck_convoy', 'category' => 'logistics', 'actor' => 'convoy:cw:1', 'summary' => 'CW convoy delivered water to Matruh', 'cause' => 'convoy_move'],
    ]);
    $cwDigest = $store->buildOperationalDigest($cid, 'cw', 1, 3);
    $cwDigestJson = json_encode($cwDigest);
    $check(!str_contains((string) $cwDigestJson, 'AXIS SECRET REAR CONVOY'), 'SQL operational digest NEVER leaks hidden enemy rear convoy events');
    $check((int) ($cwDigest['combats'] ?? 0) >= 1 && (int) ($cwDigest['own_convoy_moves'] ?? 0) >= 1, 'SQL operational digest aggregates public combats + own convoy moves');

    // =========================================================================
    // [4] Full Autonomous Game-Turn Simulation (Real DB + Real HTTP Council + Real HTTP JEV)
    // =========================================================================
    echo "\n[4] Full Autonomous Game-Turn with Live 3-Round HTTP Council + Live HTTP JEV + PostgreSQL Persistence\n";
    $runner = new SimulationRunner($data, $store, $dbConfig);
    $simRes = $runner->runUntilTurn($state, 2, 1, $cid, 80, ['checkpoint_every_stage' => true]);
    $check($simRes['ok'] === true && $simRes['illegal_attempts'] === 0, 'Full GT 1 completed with 0 illegal commands under live HTTP Council + JEV', "steps={$simRes['steps_completed']}, cmds={$simRes['commands_executed']}");

    $councils = $store->listCouncilSessions($cid, null, 20);
    $decisions = $store->listAiDecisions($cid, null, 200);
    $messages = $store->listAiMessages($cid, null, 200);
    $axisMemAfter = $store->queryAiMemory($cid, 'axis', null, 20);
    $cwMemAfter = $store->queryAiMemory($cid, 'cw', null, 20);

    $check(count($councils) >= 2, 'PostgreSQL cna_ai_councils persisted Axis & CW War Council sessions', count($councils) . ' councils');
    $maxRounds = 0;
    $totalDisputes = 0;
    foreach ($councils as $c) {
        $maxRounds = max($maxRounds, (int) ($c['rounds_count'] ?? 0));
        $totalDisputes += (int) ($c['disputes_count'] ?? 0);
    }
    $check($maxRounds >= 3, 'War Council executed full 3 rounds (Parallel Briefs -> Rebuttal -> C-in-C Synthesis)', "max_rounds={$maxRounds}");
    $check($totalDisputes >= 1, 'War Council recorded real inter-staff disputes/rebuttals', "disputes={$totalDisputes}");

    $roundsSeen = [];
    foreach ($messages as $m) {
        if (isset($m['structured']['council_round'])) {
            $roundsSeen[(int) $m['structured']['council_round']] = true;
        }
    }
    $check(isset($roundsSeen[1], $roundsSeen[2], $roundsSeen[3]), 'cna_ai_messages tagged with council_round 1, 2, and 3', implode(',', array_keys($roundsSeen)));

    $decisionKeys = [];
    $providerDecisions = 0;
    foreach ($decisions as $dec) {
        $decisionKeys[(string) $dec['decision_key']] = true;
        if (($dec['source'] ?? '') === 'provider') {
            $providerDecisions++;
        }
    }
    $check(count($decisions) >= 4, 'PostgreSQL cna_ai_decisions recorded stage-level decisions', count($decisions) . ' decisions');
    $check($providerDecisions >= 2, 'Live HTTP JEV Decision Model drove stage choices (source=provider)', "{$providerDecisions} provider picks");
    $check(
        isset($decisionKeys['operational_axis']) && isset($decisionKeys['air_focus']) && isset($decisionKeys['logistics_focus']),
        'All major tactical decision keys recorded',
        implode(', ', array_keys($decisionKeys))
    );
    $check(count($axisMemAfter) >= 2 && count($cwMemAfter) >= 2, 'C-in-C synthesis persisted new AAR memory lessons into cna_ai_memory', "axis=" . count($axisMemAfter) . ", cw=" . count($cwMemAfter));

    // =========================================================================
    // [5] AiApi Player-Mode FoW Gate + Campaign Branching Preservation + Settings Round-Trip
    // =========================================================================
    echo "\n[5] AiApi Player-Mode FoW Gate, Branching Preservation & SettingsApi\n";
    $store->updateControl($cid, ['mode' => 'player', 'human_side' => 'cw', 'human_roles' => ['cinc', 'frontline']]);
    $aiApi = new AiApi($store, $data, $dbConfig);

    $apiDec = $aiApi->decisions($cid, 'axis', 50); // Player is CW asking for Axis -> MUST clamp to CW!
    $apiMem = $aiApi->memory($cid, 'all', null, 50);
    $apiCcl = $aiApi->councils($cid, 'axis', 20);
    $check($apiDec['side'] === 'cw', 'AiApi::decisions clamps side to human_side in player mode');
    $check($apiMem['side'] === 'cw', 'AiApi::memory clamps side to human_side in player mode');
    $check($apiCcl['side'] === 'cw', 'AiApi::councils clamps side to human_side in player mode');

    $allCwMem = true;
    foreach ($apiMem['memories'] as $mRow) {
        if (($mRow['side'] ?? '') !== 'cw') {
            $allCwMem = false;
        }
    }
    $check($allCwMem, 'AiApi::memory never returns Axis memories to CW player');

    // Branch campaign from current checkpoint and verify councils, decisions & memories copy over
    $branched = $store->branchCurrent($cid, 'Council Branch Verification');
    $branchId = (string) $branched['id'];
    $brCouncils = $store->listCouncilSessions($branchId, null, 20);
    $brDecisions = $store->listAiDecisions($branchId, null, 200);
    $brAxisMem = $store->queryAiMemory($branchId, 'axis', null, 20);
    $check(count($brCouncils) >= 1, 'branchCurrent copied cna_ai_councils into forked campaign', count($brCouncils) . ' rows');
    $check(count($brDecisions) >= 1, 'branchCurrent copied cna_ai_decisions into forked campaign', count($brDecisions) . ' rows');
    $check(count($brAxisMem) >= 1, 'branchCurrent copied cna_ai_memory into forked campaign', count($brAxisMem) . ' rows');

    // SettingsApi masking check for decision.api_key & council block
    $settingsApi = new SettingsApi();
    $masked = $settingsApi->get($dbConfig);
    $check(
        isset($masked['decision']) && ($masked['decision']['provider'] ?? '') === 'jev' && ($masked['decision']['api_key_saved'] ?? false) === true && !isset($masked['decision']['api_key']),
        'SettingsApi exposes decision block and masks decision.api_key'
    );
    $check(
        isset($masked['council']) && ($masked['council']['mode'] ?? '') === 'council' && (int) ($masked['council']['max_rounds'] ?? 0) === 3,
        'SettingsApi exposes council configuration block'
    );
} finally {
    if ($listenConn !== null) {
        @pg_close($listenConn);
    }
    if ($dbConn !== null) {
        @pg_close($dbConn);
    }
    if ($adminConn !== null) {
        @pg_query($adminConn, "SELECT pg_terminate_backend(pid) FROM pg_stat_activity WHERE datname = '{$testDbName}' AND pid <> pg_backend_pid()");
        @pg_query($adminConn, "DROP DATABASE IF EXISTS {$testDbName}");
        @pg_close($adminConn);
    }
    if (is_resource($serverProc)) {
        @proc_terminate($serverProc);
        foreach ($serverPipes as $p) {
            if (is_resource($p)) {
                @fclose($p);
            }
        }
        @proc_close($serverProc);
    }
    @unlink($routerPath);
    @unlink($logPath);
    @rmdir($tmpDir);
}

echo "\n==================================================\n";
echo "CouncilDecisionDbTest: {$passed} passed, {$failed} failed.\n";
echo "==================================================\n";

exit($failed > 0 ? 1 : 0);
