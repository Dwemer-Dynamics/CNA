<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/autoload.php';

use CNA\Api\AiApi;
use CNA\Api\CommandApi;
use CNA\Api\MapApi;
use CNA\Api\SettingsApi;
use CNA\Data\DataLoader;
use CNA\Engine\GameState;
use CNA\Engine\SequenceOfPlay;

$passed = 0;
$failed = 0;

function apiCheck(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
}

function apiCheckEquals(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        apiCheck(true, $label);
    } else {
        $expStr = json_encode($expected, JSON_UNESCAPED_SLASHES);
        $actStr = json_encode($actual, JSON_UNESCAPED_SLASHES);
        apiCheck(false, "{$label} (expected {$expStr}, got {$actStr})");
    }
}

$root = dirname(__DIR__);
$data = new DataLoader($root . '/data', $root);
$mapApi = new MapApi($data);

// =========================================================================
// 1. MapApi::scenarios()
// =========================================================================
$scenarios = $mapApi->scenarios();
apiCheckEquals(9, count($scenarios), 'MapApi::scenarios returns all 9 scenarios');
$firstSc = $scenarios[0] ?? [];
apiCheck(isset($firstSc['id'], $firstSc['name'], $firstSc['start']['turn'], $firstSc['end']['turn'], $firstSc['description']), 'Scenario record includes UI-compatible fields');
apiCheck(is_string($firstSc['start']['date'] ?? null) && $firstSc['start']['date'] !== '', 'Scenario start includes formatted calendar date');

// =========================================================================
// 2. MapApi::mapStatic() & ETag
// =========================================================================
$static = $mapApi->mapStatic();
apiCheckEquals(7073, count($static['hexes'] ?? []), 'MapApi::mapStatic exports all 7,073 hexes');
apiCheckEquals(4365, count($static['hexsides'] ?? []), 'MapApi::mapStatic exports all 4,365 hexsides');
apiCheckEquals(51, count($static['places'] ?? []), 'MapApi::mapStatic exports all 51 places');
apiCheckEquals(6, count($static['sheets'] ?? []), 'MapApi::mapStatic exports all 6 sheets (A-E + M)');
apiCheck(is_array($static['seams'] ?? null) && count($static['seams']) >= 4, 'MapApi::mapStatic exports A-E seams');
apiCheck(is_array($static['regions'] ?? null) && isset($static['regions']['whole_sheets']), 'MapApi::mapStatic exports regions');

$etag = $mapApi->mapStaticEtag();
apiCheck(preg_match('/^cna-map-[a-f0-9]{16}$/', $etag) === 1, 'MapApi::mapStaticEtag produces deterministic ETag');
apiCheckEquals($etag, $mapApi->mapStaticEtag(), 'MapApi::mapStaticEtag is stable across calls');

// =========================================================================
// 3. MapApi::rulesLookup()
// =========================================================================
// 3a. SPI 52.6 (Italian pasta rule)
$pasta = $mapApi->rulesLookup('52.6');
apiCheck($pasta['count'] >= 1, 'rulesLookup("52.6") finds at least 1 match');
$pastaTop = $pasta['results'][0] ?? [];
apiCheck(
    str_contains(strtolower((string) ($pastaTop['body'] ?? '')), 'pasta')
        || str_contains(strtolower((string) ($pastaTop['source'] ?? '')), '30-water.md'),
    'rulesLookup("52.6") returns Italian pasta rule from 30-water.md'
);
apiCheck(isset($pastaTop['ref'], $pastaTop['title'], $pastaTop['body'], $pastaTop['source']), 'RuleEntry fields match ui-src/src/types.ts');

// 3b. E-025 (Weather table errata)
$e025 = $mapApi->rulesLookup('E-025');
apiCheck($e025['count'] >= 1, 'rulesLookup("E-025") finds E-025 errata');
$e025Top = $e025['results'][0] ?? [];
apiCheckEquals('E-025', $e025Top['id'] ?? null, 'rulesLookup("E-025") top result is E-025');
apiCheckEquals('errata', $e025Top['source_type'] ?? null, 'rulesLookup("E-025") source_type is errata');
apiCheck(str_contains(strtolower((string) ($e025Top['body'] ?? '') . ' ' . (string) ($e025Top['title'] ?? '')), 'weather'), 'rulesLookup("E-025") mentions weather');

// 3c. R-027 (Tobruk blockship / port efficiency ruling)
$r027 = $mapApi->rulesLookup('R-027');
apiCheck($r027['count'] >= 1, 'rulesLookup("R-027") finds R-027 ruling');
$r027Top = $r027['results'][0] ?? [];
apiCheckEquals('R-027', $r027Top['id'] ?? null, 'rulesLookup("R-027") top result is R-027');
apiCheck(str_contains(strtolower((string) ($r027Top['title'] ?? '') . ' ' . (string) ($r027Top['body'] ?? '')), 'tobruk'), 'rulesLookup("R-027") describes Tobruk port efficiency');

// 3d. SPI 15.79 (Errata E-008 via INDEX.md + combat rules)
$c1579 = $mapApi->rulesLookup('15.79');
apiCheck($c1579['count'] >= 1, 'rulesLookup("15.79") finds matches');
$foundE008 = false;
foreach ($c1579['results'] as $r) {
    if (($r['id'] ?? '') === 'E-008' || str_contains((string) ($r['body'] ?? ''), '34–45') || str_contains((string) ($r['body'] ?? ''), '15.79')) {
        $foundE008 = true;
        break;
    }
}
apiCheck($foundE008, 'rulesLookup("15.79") surfaces E-008 / 15.79 close assault errata');

// 3e. Prose-only errata from data/errata/INDEX.md (E-002)
$e002 = $mapApi->rulesLookup('E-002');
apiCheck($e002['count'] >= 1 && ($e002['results'][0]['id'] ?? '') === 'E-002', 'rulesLookup("E-002") finds prose-only errata from INDEX.md');

// 3f. Keyword lookup
$kw = $mapApi->rulesLookup('pasta');
apiCheck($kw['count'] >= 1, 'rulesLookup("pasta") keyword search returns results');

// =========================================================================
// 4. SettingsApi secret masking & whitelisted ConfigWriter save
// =========================================================================
$settingsApi = new SettingsApi();
$fakeConfig = [
    'token' => 'SUPER_SECRET_BEARER_TOKEN_999999',
    'database' => [
        'host' => 'localhost',
        'port' => 5432,
        'name' => 'cna_ai_mod',
        'user' => 'dwemer',
        'password' => 'SUPER_SECRET_DB_PASSWORD',
    ],
    'llm' => [
        'mode' => 'openrouter',
        'base_url' => 'https://openrouter.ai/api/v1',
        'model' => 'anthropic/claude-3.5-sonnet',
        'api_key' => 'sk-or-v1-SECRET-TOP-KEY',
        'timeout_seconds' => 45,
        'max_tokens' => 1024,
        'temperature' => 0.3,
        'roles' => [
            'cinc' => ['mode' => 'openai', 'base_url' => 'https://api.openai.com/v1', 'model' => 'gpt-4o', 'api_key' => 'sk-CINC-SECRET'],
            'logistics' => ['mode' => '', 'base_url' => '', 'model' => '', 'api_key' => ''],
            'air' => ['mode' => '', 'base_url' => '', 'model' => '', 'api_key' => ''],
            'frontline' => ['mode' => '', 'base_url' => '', 'model' => '', 'api_key' => ''],
            'rear' => ['mode' => '', 'base_url' => '', 'model' => '', 'api_key' => ''],
        ],
    ],
    'worker' => [
        'poll_interval_ms' => 500,
        'default_speed_ms' => 1500,
        'max_phases_per_tick' => 1,
        'pid_file' => '/tmp/cna_worker.pid',
        'log_file' => '/tmp/cna_worker.log',
    ],
    'app' => [
        'event_log_limit' => 50000,
        'auto_checkpoint_every_turn' => true,
    ],
];

$masked = $settingsApi->get($fakeConfig);
$maskedJson = json_encode($masked, JSON_THROW_ON_ERROR);
apiCheck(!str_contains($maskedJson, 'SUPER_SECRET_BEARER_TOKEN_999999'), 'SettingsApi::get never leaks bearer token');
apiCheck(!str_contains($maskedJson, 'SUPER_SECRET_DB_PASSWORD'), 'SettingsApi::get never leaks DB password');
apiCheck(!str_contains($maskedJson, 'sk-or-v1-SECRET-TOP-KEY'), 'SettingsApi::get never leaks top-level LLM api_key');
apiCheck(!str_contains($maskedJson, 'sk-CINC-SECRET'), 'SettingsApi::get never leaks per-role LLM api_key');
apiCheckEquals(true, $masked['api_key_saved'] ?? null, 'SettingsApi::get sets top-level api_key_saved=true');
apiCheckEquals(true, $masked['llm']['api_key_saved'] ?? null, 'SettingsApi::get sets llm.api_key_saved=true');
apiCheckEquals(true, $masked['roles']['cinc']['api_key_saved'] ?? null, 'SettingsApi::get sets roles.cinc.api_key_saved=true');
apiCheckEquals(false, $masked['roles']['logistics']['api_key_saved'] ?? null, 'SettingsApi::get sets roles.logistics.api_key_saved=false');
apiCheckEquals('openrouter', $masked['provider'] ?? null, 'SettingsApi::get exposes UI provider alias');

// Test SettingsApi::save against a temporary config file
$tmpDir = sys_get_temp_dir() . '/cna_api_smoke_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0700, true);
$tmpCfg = $tmpDir . '/config.php';
file_put_contents($tmpCfg, "<?php\ndeclare(strict_types=1);\nreturn " . var_export($fakeConfig, true) . ";\n");

try {
    // Reject forbidden token/database edits
    $rejectedForbidden = false;
    try {
        $settingsApi->save(['token' => 'hacked_token_1234567890'], $tmpCfg);
    } catch (InvalidArgumentException) {
        $rejectedForbidden = true;
    }
    apiCheck($rejectedForbidden, 'SettingsApi::save rejects attempt to modify token');

    // Save whitelisted llm + worker fields while preserving existing api_key
    $savedSettings = $settingsApi->save([
        'llm' => [
            'mode' => 'mock',
            'temperature' => 0.55,
            'roles' => [
                'logistics' => ['model' => 'llama-3.3-70b', 'api_key' => 'sk-LOG-KEY'],
            ],
        ],
        'worker' => ['default_speed_ms' => 2200],
    ], $tmpCfg);

    apiCheckEquals('mock', $savedSettings['llm']['mode'] ?? null, 'SettingsApi::save updates llm.mode');
    apiCheckEquals(0.55, $savedSettings['llm']['temperature'] ?? null, 'SettingsApi::save updates llm.temperature');
    apiCheckEquals(true, $savedSettings['llm']['api_key_saved'] ?? null, 'SettingsApi::save preserves existing api_key when omitted');
    apiCheckEquals(true, $savedSettings['roles']['logistics']['api_key_saved'] ?? null, 'SettingsApi::save stores new role api_key and masks it');
    apiCheckEquals(2200, $savedSettings['worker']['default_speed_ms'] ?? null, 'SettingsApi::save updates worker.default_speed_ms');

    $reloaded = require $tmpCfg;
    apiCheckEquals('SUPER_SECRET_BEARER_TOKEN_999999', $reloaded['token'] ?? null, 'SettingsApi::save preserves immutable bearer token on disk');
    apiCheckEquals('sk-or-v1-SECRET-TOP-KEY', $reloaded['llm']['api_key'] ?? null, 'SettingsApi::save preserves existing secret api_key on disk');
    apiCheckEquals('sk-LOG-KEY', $reloaded['llm']['roles']['logistics']['api_key'] ?? null, 'SettingsApi::save writes new role api_key on disk');
} finally {
    @unlink($tmpCfg);
    @unlink($tmpCfg . '.lock');
    @rmdir($tmpDir);
}

// =========================================================================
// 5. CommandApi::legalActionsForState() — Movement, Combat, Logistics, Air
// =========================================================================
$commandApi = new CommandApi($data);
$state = GameState::fromScenario($data, 'scenario:operation-crusader', ['seed' => 19411118]);
$state->setPhase(SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST);
$state->setActiveSide('cw');

// Pick an active motorized on-map CW combat unit that has an open clear/gravel/desert neighbor (no escarpment)
$map = $data->mapGraph();
$selectedUnitId = null;
$selectedUnit = null;
$adjHex = null;
foreach ($state->units() as $uid => $u) {
    if (($u['side'] ?? '') !== 'cw' || ($u['status'] ?? '') !== 'active' || empty($u['hex']) || empty($u['motorized']) || !$state->isCombatUnit($u)) {
        continue;
    }
    $uHex = (string) $u['hex'];
    foreach ($map->neighbors($uHex) as $nb) {
        $cand = (string) ($nb['hex'] ?? '');
        $hInfo = $map->hex($cand);
        $feats = $nb['features'] ?? [];
        if (
            $hInfo !== null
            && in_array($hInfo['terrain'] ?? '', ['clear', 'gravel', 'desert'], true)
            && !in_array('escarpment', $feats, true)
            && $state->unitsInHex($cand, 'cw') === []
        ) {
            $selectedUnitId = $uid;
            $selectedUnit = $u;
            $adjHex = $cand;
            break 2;
        }
    }
}
apiCheck($selectedUnitId !== null && $adjHex !== null, 'Found active motorized CW unit with open adjacent hex in Operation Crusader');

if ($selectedUnitId !== null && $selectedUnit !== null && $adjHex !== null) {
    // Place a test Axis infantry unit in adjacent hex & ensure attacker has combat ratings/ammo
    $state->setUnit('test:axis:target', [
        'id' => 'test:axis:target',
        'name' => 'Test Axis Target',
        'abbreviation' => 'TAT',
        'side' => 'axis',
        'nation' => 'de',
        'formation_id' => null,
        'parent_id' => null,
        'echelon' => 'battalion',
        'unit_type' => 'infantry',
        'unit_class' => 'infantry',
        'motorized' => false,
        'hex' => $adjHex,
        'off_map_box' => null,
        'status' => 'active',
        'arrives' => null,
        'toe' => [['weapon' => 'infantry', 'max' => 4, 'current' => 4]],
        'strength_points' => 4,
        'cpa_base' => 8,
        'cpa_used' => 0.0,
        'cpa_excess' => 0,
        'cohesion' => 0,
        'basic_morale' => 0,
        'bar' => '0',
        'ratings' => ['barrage' => 1, 'anti_armour' => 1, 'close_assault_offence' => 2, 'close_assault_defence' => 2],
        'supplies' => ['fuel' => 10.0, 'water' => 10.0, 'ammo' => 10.0, 'stores' => 10.0],
        'supply_caps' => ['fuel' => 20.0, 'water' => 20.0, 'ammo' => 20.0, 'stores' => 20.0],
        'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
        'water_shortage_stages' => 0,
        'pasta_fed' => true,
        'entrenchment' => 0,
        'moved_this_stage' => false,
        'fought_this_stage' => false,
        'spotted_by' => ['axis' => true, 'cw' => true],
    ]);
    $attacker = $state->unit($selectedUnitId);
    if ($attacker !== null) {
        $attacker['ratings'] = array_merge($attacker['ratings'] ?? [], [
            'barrage' => max(2, (int) ($attacker['ratings']['barrage'] ?? 0)),
            'anti_armour' => max(2, (int) ($attacker['ratings']['anti_armour'] ?? 0)),
            'close_assault_offence' => max(3, (int) ($attacker['ratings']['close_assault_offence'] ?? 0)),
        ]);
        $attacker['supplies']['ammo'] = max(10.0, (float) ($attacker['supplies']['ammo'] ?? 0.0));
        $state->setUnit($selectedUnitId, $attacker);
    }

    $legal = $commandApi->legalActionsForState($state, $selectedUnitId, null, 'cw');
    apiCheckEquals($selectedUnitId, $legal['unit_id'] ?? null, 'legalActions returns requested unit_id');
    apiCheck(is_array($legal['destinations']) && count($legal['destinations']) > 0, 'legalActions computes reachable move destinations');
    $sampleDest = $legal['destinations'][0] ?? [];
    apiCheck(isset($sampleDest['hex'], $sampleDest['cost'], $sampleDest['cp_cost'], $sampleDest['path'], $sampleDest['warnings']), 'Move destination includes hex, cost, cp_cost, path, and warnings');
    apiCheck(is_array($legal['targets']) && count($legal['targets']) > 0, 'legalActions computes legal combat targets for adjacent enemy');
    apiCheck(in_array('move_unit', $legal['commands'], true), 'legalActions includes move_unit in executable commands');
    apiCheck(in_array('attack_barrage', $legal['commands'], true), 'legalActions includes attack_barrage for barrage-capable unit');
    apiCheck(in_array('attack_anti_armor', $legal['commands'], true), 'legalActions includes attack_anti_armor for anti-armor-capable unit');
    apiCheck(in_array('attack_close_assault', $legal['commands'], true), 'legalActions includes attack_close_assault');
    apiCheck(is_array($legal['logistics_actions']) && count($legal['logistics_actions']) >= 1, 'legalActions includes logistics actions (e.g. create_dump)');
}

// Test air actions during op_air_allocation
$state->setPhase(SequenceOfPlay::OP_AIR_ALLOCATION);
$state->setActiveSide(null);
$air = $state->air();
$air['squadrons']['sq:cw:test-1'] = [
    'id' => 'sq:cw:test-1',
    'name' => 'No. 33 Squadron RAF',
    'side' => 'cw',
    'nation' => 'cw',
    'facility_id' => 'af:cw:1',
    'aircraft_type' => 'Hurricane Mk. I',
    'ready' => 9,
    'damaged' => 0,
    'refitting' => 0,
    'not_ready' => 0,
    'pilots' => 9,
    'mission' => null,
    'target_hex' => null,
    'fuel_needed' => 0.0,
    'ammo_needed' => 0.0,
];
$state->setAir($air);
$airLegal = $commandApi->legalActionsForState($state, null, 'D3714', 'cw');
apiCheck(count($airLegal['air_actions']) >= 1, 'legalActions exposes ready squadron air missions during op_air_allocation');
apiCheckEquals('assign_air_mission', $airLegal['air_actions'][0]['command'] ?? null, 'Air action command is assign_air_mission');

// =========================================================================
// 6. AiApi::llmTest() in mock mode
// =========================================================================
$aiApi = new AiApi(null, $data, ['llm' => ['mode' => 'mock']]);
$llmRes = $aiApi->llmTest();
apiCheckEquals(true, $llmRes['ok'] ?? null, 'AiApi::llmTest succeeds in mock mode');
apiCheckEquals('mock', $llmRes['provider'] ?? null, 'AiApi::llmTest reports provider=mock');

// =========================================================================
// 7. api.php router end-to-end CLI smoke check (envelope + graceful fallback)
// =========================================================================
$routerCheckCode = static function (string $action, array $query = []): array {
    $qs = array_merge(['action' => $action], $query);
    $phpCode = '$_GET = ' . var_export($qs, true) . '; require ' . var_export(dirname(__DIR__) . '/api.php', true) . ';';
    $cmd = [PHP_BINARY, '-r', $phpCode];
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($proc);
    return ['exit' => $exit, 'stdout' => (string) $stdout, 'stderr' => (string) $stderr, 'json' => json_decode((string) $stdout, true)];
};

$scResp = $routerCheckCode('scenarios');
apiCheckEquals(0, $scResp['exit'], 'api.php?action=scenarios exits 0');
apiCheckEquals(true, $scResp['json']['ok'] ?? null, 'api.php?action=scenarios returns ok:true envelope');
apiCheckEquals(9, count($scResp['json']['data'] ?? []), 'api.php?action=scenarios returns 9 scenarios');

$ruleResp = $routerCheckCode('rules_lookup', ['ref' => 'R-027']);
apiCheckEquals(0, $ruleResp['exit'], 'api.php?action=rules_lookup&ref=R-027 exits 0');
apiCheckEquals(true, $ruleResp['json']['ok'] ?? null, 'api.php?action=rules_lookup returns ok:true envelope');
apiCheckEquals('R-027', $ruleResp['json']['data']['results'][0]['id'] ?? null, 'api.php rules_lookup resolves R-027');

$badResp = $routerCheckCode('nonexistent_action');
apiCheckEquals(1, $badResp['exit'], 'api.php unknown action returns non-zero in CLI');
apiCheckEquals(false, $badResp['json']['ok'] ?? null, 'api.php unknown action returns ok:false envelope');
apiCheckEquals('unknown_action', $badResp['json']['error']['code'] ?? null, 'api.php unknown action returns error.code=unknown_action');

// =========================================================================
// 8. Regression checks: Initiative winner-only, FoW events, Roles, Tables, New Commands
// =========================================================================
$tblListResp = $routerCheckCode('tables_list');
apiCheckEquals(0, $tblListResp['exit'], 'api.php?action=tables_list exits 0');
apiCheckEquals(78, $tblListResp['json']['data']['count'] ?? null, 'api.php?action=tables_list lists all 78 tables');

$tblDataResp = $routerCheckCode('table_data', ['name' => 'weather']);
apiCheckEquals(0, $tblDataResp['exit'], 'api.php?action=table_data&name=weather exits 0');
apiCheckEquals(true, $tblDataResp['json']['data']['errata_applied'] ?? null, 'table_data applies errata by default');
apiCheckEquals('autumn', $tblDataResp['json']['data']['table']['rows'][2]['season'] ?? null, 'table_data(weather) reflects E-025 autumn turns 1-12');

// Initiative winner-only & no re-roll
$initState = GameState::fromScenario($data, 'operation-crusader', ['campaign_id' => 'init-reg', 'seed' => 4242]);
$initState->setPhase(SequenceOfPlay::OP_INITIATIVE);
$dispatcher = new \CNA\Engine\CommandDispatcher();
$td = new \CNA\Engine\TurnDriver();
$td->resolveInitiative($initState, $data, null, null);
$rolledDeclared = $initState->initiative()['declared'] ?? [];
$rolledWinner = (string) ($initState->initiative()['winner'] ?? '');
$rolledLoser = GameState::enemySide($rolledWinner);
apiCheck(in_array($rolledWinner, ['axis', 'cw'], true), 'Initiative rolls a valid winner once');

$loserAttempt = $dispatcher->dispatch($initState, $data, [
    'type' => 'declare_initiative',
    'side' => $rolledLoser,
    'first_side' => $rolledLoser,
]);
apiCheckEquals(false, $loserAttempt['ok'], 'Loser cannot choose first_side in declare_initiative');
apiCheckEquals($rolledDeclared, $initState->initiative()['declared'] ?? [], 'Rejected loser declaration does not re-roll dice');

$winnerChoice = $dispatcher->dispatch($initState, $data, [
    'type' => 'declare_initiative',
    'side' => $rolledWinner,
    'first_side' => $rolledLoser,
]);
apiCheckEquals(true, $winnerChoice['ok'], 'Initiative winner can choose who moves first');
apiCheckEquals($rolledDeclared, $initState->initiative()['declared'] ?? [], 'Winner choice does not re-roll dice');
apiCheckEquals($rolledLoser, $initState->initiative()['first_side'] ?? null, 'Winner choice sets first_side cleanly');

// set_directive allowed in any phase
$dirRes = $dispatcher->dispatch($initState, $data, [
    'type' => 'set_directive',
    'side' => 'cw',
    'role' => 'cinc',
    'objective' => 'Relieve Tobruk garrison',
    'posture' => 'offensive',
]);
apiCheckEquals(true, $dirRes['ok'], 'CommandDispatcher accepts set_directive command');

// FogOfWar::filterEvents hides enemy logistics and AI events in player mode
$fow = new \CNA\Engine\FogOfWar();
$sampleEvents = [
    ['seq' => 1, 'category' => 'system', 'actor' => 'engine', 'summary' => 'Weather: normal'],
    ['seq' => 2, 'category' => 'logistics', 'actor' => 'convoy:axis:1', 'summary' => 'Axis convoy loaded 100 fuel at Tripoli'],
    ['seq' => 3, 'category' => 'ai', 'actor' => 'axis:cinc', 'summary' => 'Rommel secret flanking directive'],
    ['seq' => 4, 'category' => 'logistics', 'actor' => 'convoy:cw:1', 'summary' => 'CW convoy loaded 80 fuel at Mersa Matruh'],
];
$cwVisible = $fow->filterEvents($sampleEvents, $initState, 'cw');
$cwSeqs = array_column($cwVisible, 'seq');
apiCheckEquals([1, 4], $cwSeqs, 'FogOfWar::filterEvents hides enemy logistics and AI events from CW player');

// Role authorization map & SimulationRunner parity check
apiCheckEquals(['air'], CommandApi::rolesForCommand('assign_air_mission'), 'assign_air_mission requires air role (or cinc)');
apiCheckEquals(['logistics'], CommandApi::rolesForCommand('convoy_transfer'), 'convoy_transfer requires logistics role (or cinc)');
apiCheckEquals(['logistics'], CommandApi::rolesForCommand('create_convoy'), 'create_convoy requires logistics role (or cinc)');
apiCheckEquals(['frontline'], CommandApi::rolesForCommand('attack_close_assault'), 'attack_close_assault requires frontline role (or cinc)');
apiCheckEquals('rear', \CNA\AI\SimulationRunner::phaseRole(SequenceOfPlay::OP_CW_FLEET), 'OP_CW_FLEET phaseRole aligns with CommandApi cw_fleet_action (rear)');
apiCheck(count($initState->logistics()['convoys'] ?? []) >= 2, 'Scenarios automatically seed starting theater convoys for both sides');

// ReplayApi::exportFullLog signature & api.php?action=replay_export route check
apiCheck(method_exists(\CNA\Api\ReplayApi::class, 'exportFullLog'), 'ReplayApi::exportFullLog method exists');
$exportRouteResp = $routerCheckCode('replay_export');
apiCheck(
    ($exportRouteResp['json']['error']['code'] ?? '') !== 'unknown_action',
    'api.php?action=replay_export is routed (does not return unknown_action)'
);

echo sprintf("ApiSmokeTest: %d passed, %d failed\n", $passed, $failed);
exit($failed > 0 ? 1 : 0);
