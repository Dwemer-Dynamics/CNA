<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/autoload.php';

use CNA\AI\CommandStaff;
use CNA\AI\LlmClient;
use CNA\AI\OperationalPlanner;
use CNA\AI\SimulationRunner;
use CNA\Data\DataLoader;
use CNA\Engine\FogOfWar;
use CNA\Engine\GameState;
use CNA\Engine\LogisticsEngine;
use CNA\Engine\SequenceOfPlay;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $msg): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  [PASS] {$msg}\n";
    } else {
        $failed++;
        echo "  [FAIL] {$msg}\n";
    }
}

function assertEquals(mixed $expected, mixed $actual, string $msg): void
{
    $ok = ($expected === $actual);
    assertTrue($ok, $msg . ($ok ? '' : ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')'));
}

echo "=== CNA Hybrid AI Command Staff, Operational Planner & SimulationRunner Test Suite ===\n\n";

$data = new DataLoader(__DIR__ . '/../data', __DIR__ . '/..');
$map = $data->mapGraph();

// -----------------------------------------------------------------------------
// 1. LLM CLIENT CONNECTOR MODES, JSON EXTRACTION & GRACEFUL FALLBACK
// -----------------------------------------------------------------------------
echo "[1] LlmClient Connector Modes, JSON Parsing & Graceful Fallback\n";
{
    assertEquals('', LlmClient::resolveEndpoint('mock'), 'mock mode has empty endpoint');
    assertEquals('http://127.0.0.1:1234/v1/chat/completions', LlmClient::resolveEndpoint('dwemerllm'), 'dwemerllm resolves to DwemerLLM Studio URL');
    assertEquals('https://openrouter.ai/api/v1/chat/completions', LlmClient::resolveEndpoint('openrouter'), 'openrouter resolves to OpenRouter URL');
    assertEquals('https://api.openai.com/v1/chat/completions', LlmClient::resolveEndpoint('openai'), 'openai resolves to OpenAI URL');
    assertEquals('http://localhost:8080/v1/chat/completions', LlmClient::resolveEndpoint('local', 'http://localhost:8080'), 'local custom base_url appends /v1/chat/completions');
    assertEquals('http://localhost:8080/v1/chat/completions', LlmClient::resolveEndpoint('local', 'http://localhost:8080/v1'), 'local /v1 base_url appends /chat/completions');

    $parsedFenced = LlmClient::extractJson("Here is my order:\n```json\n{\"posture\":\"offensive\",\"supply_priority\":\"water\"}\n```");
    assertTrue(is_array($parsedFenced) && ($parsedFenced['posture'] ?? '') === 'offensive', 'extractJson parses fenced markdown JSON');

    $parsedEmbedded = LlmClient::extractJson('HQ note: {"posture":"defensive","air_priority":"malta"} end.');
    assertTrue(is_array($parsedEmbedded) && ($parsedEmbedded['air_priority'] ?? '') === 'malta', 'extractJson extracts embedded JSON object');

    // Graceful fallback when an unreachable local port is configured
    $unreachableClient = new LlmClient([
        'mode' => 'local',
        'base_url' => 'http://127.0.0.1:19999/v1/chat/completions',
        'timeout_seconds' => 2,
    ]);
    $fb = $unreachableClient->completeForRole('logistics', [
        ['role' => 'user', 'content' => 'Sitrep check'],
    ], [
        'side' => 'axis',
        'sitrep' => [
            'side' => 'axis',
            'turn' => 1,
            'opstage' => 1,
            'date_label' => 'Sep III, 1940',
            'weather' => ['season' => 'autumn', 'condition' => 'hot'],
            'friendly' => ['active_units' => 10, 'combat_sp' => 40, 'pasta_short_units' => 2, 'low_fuel_units' => 1, 'dehydrated_units' => 0],
            'spotted_enemies' => [],
            'objective_hexes' => ['D1917'],
        ],
    ]);
    assertTrue($fb['ok'] === true && $fb['fallback'] === true, 'Unreachable provider falls back gracefully to deterministic mock');
    assertEquals('water', $fb['structured']['supply_priority'] ?? '', 'Fallback logistics directive prioritizes water during pasta shortage/hot weather');
    assertTrue(is_string($fb['structured']['disagreement'] ?? null) && str_contains($fb['structured']['disagreement'], 'pasta'), 'Axis logistics emits authentic pasta water disagreement warning');
}

// -----------------------------------------------------------------------------
// 2. STRICT FOG-OF-WAR ISOLATION & HUMAN STAFF DIRECTIVES
// -----------------------------------------------------------------------------
echo "\n[2] CommandStaff Strict Fog-of-War Isolation & Human Directives\n";
{
    $state = GameState::fromScenario($data, 'grazianis-offensive', [
        'campaign_id' => 'test-fow-isolation',
        'seed' => 19400913,
    ]);
    $arr = $state->toArray();

    // Inject deeply hidden units, dumps, convoys, and squadrons far behind enemy lines
    $arr['units']['unit:cw:secret-phantom-bty'] = [
        'id' => 'unit:cw:secret-phantom-bty', 'name' => 'Secret Cairo Reserve Battery', 'abbreviation' => 'SCR',
        'side' => 'cw', 'nation' => 'cw', 'echelon' => 'battalion', 'unit_type' => 'artillery', 'unit_class' => 'gun',
        'motorized' => true, 'hex' => 'E1830', 'status' => 'active',
        'toe' => [['weapon' => '25pdr', 'max' => 4, 'current' => 4]], 'strength_points' => 4,
        'cpa_base' => 15, 'cpa_used' => 0.0, 'cohesion' => 0, 'basic_morale' => 1, 'bar' => '0',
        'supplies' => ['fuel' => 20.0, 'water' => 20.0, 'ammo' => 20.0, 'stores' => 20.0],
        'supply_caps' => ['fuel' => 30.0, 'water' => 30.0, 'ammo' => 30.0, 'stores' => 30.0],
        'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
        'spotted_by' => ['cw' => true, 'axis' => false],
    ];
    $arr['units']['unit:it:secret-benghazi-col'] = [
        'id' => 'unit:it:secret-benghazi-col', 'name' => 'Secret Benghazi Column', 'abbreviation' => 'SBC',
        'side' => 'axis', 'nation' => 'it', 'echelon' => 'battalion', 'unit_type' => 'tank', 'unit_class' => 'armor',
        'motorized' => true, 'hex' => 'A4827', 'status' => 'active',
        'toe' => [['weapon' => 'M11/39', 'max' => 4, 'current' => 4]], 'strength_points' => 4,
        'cpa_base' => 20, 'cpa_used' => 0.0, 'cohesion' => 0, 'basic_morale' => -1, 'bar' => '1R',
        'supplies' => ['fuel' => 20.0, 'water' => 20.0, 'ammo' => 20.0, 'stores' => 20.0],
        'supply_caps' => ['fuel' => 30.0, 'water' => 30.0, 'ammo' => 30.0, 'stores' => 30.0],
        'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
        'spotted_by' => ['axis' => true, 'cw' => false],
    ];
    $arr['logistics']['dumps']['dump:cw:secret-cairo'] = [
        'id' => 'dump:cw:secret-cairo', 'side' => 'cw', 'hex' => 'E1830', 'type' => 'real',
        'constructed' => true, 'fuel' => 999.0, 'water' => 999.0, 'ammo' => 999.0, 'stores' => 999.0,
        'max_capacity' => 5000.0, 'created_turn' => 1, 'revealed' => false,
    ];
    $arr['logistics']['convoys']['convoy:axis:secret-rear'] = [
        'id' => 'convoy:axis:secret-rear', 'side' => 'axis', 'nation' => 'it', 'hex' => 'A4827',
        'trucks' => ['light' => 5, 'medium' => 10, 'heavy' => 0], 'cpa_base' => 30, 'cpa_used' => 0.0,
        'cargo' => ['fuel' => 100.0, 'water' => 50.0, 'ammo' => 0.0, 'stores' => 0.0],
        'leapfrog_locked' => false, 'route' => [],
    ];
    LogisticsEngine::writeState($state, $arr);
    FogOfWar::refreshSpotting($state, $map);

    $staff = new CommandStaff(new LlmClient(['mode' => 'mock']));
    $axisSitrep = $staff->buildSitrep($state, $data, 'axis');
    $cwSitrep = $staff->buildSitrep($state, $data, 'cw');

    $axisJson = (string) json_encode($axisSitrep);
    $cwJson = (string) json_encode($cwSitrep);

    assertTrue(!str_contains($axisJson, 'unit:cw:secret-phantom-bty'), 'Axis sitrep NEVER sees hidden CW unit in Cairo');
    assertTrue(!str_contains($axisJson, 'dump:cw:secret-cairo'), 'Axis sitrep NEVER sees hidden CW dump in Cairo');
    assertTrue(!str_contains($cwJson, 'unit:it:secret-benghazi-col'), 'CW sitrep NEVER sees hidden Axis unit in Benghazi');
    assertTrue(!str_contains($cwJson, 'convoy:axis:secret-rear'), 'CW sitrep NEVER sees hidden Axis rear convoy');

    // Test human staff messaging & verify GameState is NOT mutated directly by LLM response
    $hashBefore = SimulationRunner::stateHash($state);
    $runner = new SimulationRunner($data, null, ['llm' => ['mode' => 'mock']]);
    $reply = $runner->handleHumanStaffMessage($state, 'cw', 'frontline', 'Hold the frontier and prioritize water supply to forward units.');
    $hashAfter = SimulationRunner::stateHash($state);

    assertTrue($reply['ok'] === true && ($reply['directive']['directive']['posture'] ?? '') === 'defensive', 'Human directive to hold updates frontline directive posture to defensive');
    assertEquals('water', $reply['directive']['directive']['supply_priority'] ?? '', 'Human directive to prioritize water updates supply_priority');
    assertEquals($hashBefore, $hashAfter, 'CommandStaff human directive response NEVER mutates GameState directly');
}

// -----------------------------------------------------------------------------
// 3. MULTI-OPSTAGE / FULL GAME-TURN SIMULATION: GRAZIANI'S OFFENSIVE
// -----------------------------------------------------------------------------
echo "\n[3] Autonomous AI vs AI Simulation: Graziani's Offensive (Full GT 1 + GT 2 OpStage 1)\n";
{
    $state = GameState::fromScenario($data, 'grazianis-offensive', [
        'campaign_id' => 'test-graziani-sim',
        'mode' => 'spectator',
        'seed' => 19400913,
    ]);

    // Seed a starting Axis truck convoy at Tobruk and CW convoy at Mersa Matruh to verify convoy logistics in live play
    $arr = $state->toArray();
    $arr['logistics']['convoys']['convoy:axis:10th-army'] = [
        'id' => 'convoy:axis:10th-army', 'side' => 'axis', 'nation' => 'it', 'hex' => 'C4807',
        'trucks' => ['light' => 5, 'medium' => 15, 'heavy' => 5], 'cpa_base' => 30, 'cpa_used' => 0.0,
        'cargo' => ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0],
        'leapfrog_locked' => false, 'route' => [],
    ];
    $arr['logistics']['convoys']['convoy:cw:wdf-supply'] = [
        'id' => 'convoy:cw:wdf-supply', 'side' => 'cw', 'nation' => 'cw', 'hex' => 'D3714',
        'trucks' => ['light' => 5, 'medium' => 15, 'heavy' => 5], 'cpa_base' => 30, 'cpa_used' => 0.0,
        'cargo' => ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0],
        'leapfrog_locked' => false, 'route' => [],
    ];
    LogisticsEngine::writeState($state, $arr);

    $runner = new SimulationRunner($data, null, ['llm' => ['mode' => 'mock']]);
    // Run from GT 1 OpStage 1 through GT 2 OpStage 2 (full GT 1 = 44 phases + GT 2 start + OpStage 1 = ~62 phases)
    $simRes = $runner->runUntilTurn($state, 2, 2, null, 80, ['checkpoint_every_stage' => true]);

    assertTrue($simRes['ok'] === true, 'Graziani simulation completed without errors');
    assertEquals(0, $simRes['illegal_attempts'], 'Zero illegal commands emitted across full Game-Turn+ (' . implode('; ', $simRes['errors']) . ')');
    assertTrue($state->turn() >= 2 && $state->opstage() >= 2, "Advanced cleanly to GT {$state->turn()} OpStage {$state->opstage()}");
    assertTrue($simRes['commands_executed'] >= 40, "Substantial command volume executed ({$simRes['commands_executed']} commands)");

    $categories = [];
    $causes = [];
    foreach ($simRes['events'] as $ev) {
        $cat = (string) ($ev['category'] ?? 'unknown');
        $categories[$cat] = ($categories[$cat] ?? 0) + 1;
        $cause = (string) ($ev['cause'] ?? '');
        if ($cause !== '') {
            $causes[$cause] = ($causes[$cause] ?? 0) + 1;
        }
    }

    assertTrue(($categories['movement'] ?? 0) > 0, 'Real land movement events occurred (' . ($categories['movement'] ?? 0) . ')');
    assertTrue(($categories['logistics'] ?? 0) > 0, 'Real logistics events occurred (' . ($categories['logistics'] ?? 0) . ')');
    assertTrue(($categories['air'] ?? 0) > 0, 'Real air/fleet events occurred (' . ($categories['air'] ?? 0) . ')');
    assertTrue(isset($causes['turn_fuel_evaporation']), 'Fuel evaporation phase executed cleanly');
    assertTrue(isset($causes['rail_supply_transport']), 'Commonwealth rail transport executed cleanly');
    assertTrue(isset($causes['convoy_load']) || isset($causes['convoy_move']), 'Truck convoy operations executed cleanly');
    assertTrue(count($runner->allMessages()) >= 10, 'AI Command Staff emitted in-character dispatches (' . count($runner->allMessages()) . ' messages)');
    assertTrue(count($runner->inMemoryCheckpoints()) >= 3, 'Automatic stage/turn checkpoints created (' . count($runner->inMemoryCheckpoints()) . ')');

    $hasDisagreement = false;
    foreach ($runner->allMessages() as $m) {
        if (($m['kind'] ?? '') === 'disagreement') {
            $hasDisagreement = true;
            break;
        }
    }
    assertTrue($hasDisagreement, 'Command Staff generated authentic inter-staff disagreement messages');
}

// -----------------------------------------------------------------------------
// 4. CAMPAIGN GAME TURN 1 SIMULATION (FULL THEATER LOGISTICS + AIR + MALTA)
// -----------------------------------------------------------------------------
echo "\n[4] Autonomous AI vs AI Simulation: Campaign Game Turn 1\n";
{
    $cgState = GameState::fromScenario($data, 'campaign-game', [
        'campaign_id' => 'test-campaign-game-t1',
        'mode' => 'spectator',
        'seed' => 19400913,
    ]);
    $cgRunner = new SimulationRunner($data, null, ['llm' => ['mode' => 'mock']]);
    $cgRes = $cgRunner->runUntilTurn($cgState, 2, 1, null, 60);

    assertTrue($cgRes['ok'] === true, 'Campaign Game Turn 1 completed cleanly');
    assertEquals(0, $cgRes['illegal_attempts'], 'Zero illegal commands in Campaign Game Turn 1 (' . implode('; ', $cgRes['errors']) . ')');
    assertEquals(2, $cgState->turn(), 'Campaign Game reached Game-Turn 2');
    assertTrue(count($cgRes['events']) > 20, 'Campaign Game Turn 1 generated rich causal event audit trail (' . count($cgRes['events']) . ' events)');
    assertTrue(count($cgState->air()['squadrons'] ?? []) > 0, 'Campaign Game populated active air squadrons (' . count($cgState->air()['squadrons'] ?? []) . ')');
}

// -----------------------------------------------------------------------------
// 5. DETERMINISTIC REPLAY VERIFICATION (SAME SEED -> IDENTICAL STATE HASH)
// -----------------------------------------------------------------------------
echo "\n[5] Deterministic Replay Verification\n";
{
    $runSeed = 20261940;
    $s1 = GameState::fromScenario($data, 'grazianis-offensive', ['campaign_id' => 'det-replay', 'seed' => $runSeed]);
    $r1 = new SimulationRunner($data, null, ['llm' => ['mode' => 'mock']]);
    $res1 = $r1->stepPhases($s1, 22);
    $hash1 = SimulationRunner::stateHash($s1);

    $s2 = GameState::fromScenario($data, 'grazianis-offensive', ['campaign_id' => 'det-replay', 'seed' => $runSeed]);
    $r2 = new SimulationRunner($data, null, ['llm' => ['mode' => 'mock']]);
    $res2 = $r2->stepPhases($s2, 22);
    $hash2 = SimulationRunner::stateHash($s2);

    assertEquals(0, $res1['illegal_attempts'], 'Replay Run 1 had zero illegal commands');
    assertEquals(0, $res2['illegal_attempts'], 'Replay Run 2 had zero illegal commands');
    assertEquals($hash1, $hash2, "Same seed produced byte-for-byte identical GameState hash ({$hash1})");
}

// -----------------------------------------------------------------------------
// 6. DYNAMIC TAKEOVER MODE PAUSE & FOW-TAINT TRACKING
// -----------------------------------------------------------------------------
echo "\n[6] Dynamic Takeover Mode Pause & FoW-Tainted Branching Flag\n";
{
    $tkState = GameState::fromScenario($data, 'grazianis-offensive', [
        'campaign_id' => 'test-takeover',
        'mode' => 'spectator',
        'seed' => 19400913,
    ]);
    $tkRunner = new SimulationRunner($data, null, ['llm' => ['mode' => 'mock']]);

    // Spectate initial 5 GT-start automatic phases
    $tkRunner->stepPhases($tkState, 5);
    assertEquals(false, (bool) ($tkState->toArray()['fow_tainted'] ?? false), 'Pure spectator state starts untainted');

    // Human takes over CW Frontline Commander mid-campaign
    $tkRes = $tkRunner->takeover($tkState, 'takeover', 'cw', ['frontline']);
    assertTrue($tkRes['ok'] === true, 'Takeover call succeeded');
    assertEquals('takeover', $tkRes['mode'], 'Mode switched to takeover');
    assertEquals(true, $tkRes['fow_tainted'], 'Taking over after omniscient spectator mode flags fow_tainted=true');
    assertEquals(true, (bool) ($tkState->toArray()['fow_tainted'] ?? false), 'GameState reflects fow_tainted=true');

    // Step phases: AI should run initiative, air, org, cw_fleet, reserve (pauses! wait: reserve is frontline!)
    // Actually reserve is owned by frontline, so let's verify it pauses at a frontline-owned phase!
    $step1 = $tkRunner->stepPhases($tkState, 15);
    assertTrue($step1['paused_for_human'] === true, 'SimulationRunner paused cleanly when reaching human-owned phase');
    assertEquals('frontline', $step1['waiting_role'], 'Paused specifically for human frontline role');
    assertEquals('cw', $step1['waiting_side'], 'Paused specifically for CW human side');

    // Human ends that phase via applyHumanCommand and continues until CW movement/combat phase
    $endRes = $tkRunner->applyHumanCommand($tkState, ['type' => 'end_phase']);
    assertTrue($endRes['ok'] === true, 'Human end_phase command accepted by CommandDispatcher');

    $step2 = $tkRunner->stepPhases($tkState, 15);
    assertTrue($step2['paused_for_human'] === true, 'SimulationRunner paused cleanly at CW movement/combat phase');
    assertTrue(
        SequenceOfPlay::isMovementCombatPhase($tkState->phase()) && $tkState->activeSide() === 'cw',
        "Paused precisely on CW active movement/combat phase ({$tkState->phase()}, active={$tkState->activeSide()})"
    );
}

// -----------------------------------------------------------------------------
// 7. AI UPGRADES: PROPORTIONAL THRESHOLDS, ERA PERSONAS, NO 1940 ANACHRONISMS,
//    OBJECTIVE PRIORITIZATION, RESERVE CAP, NO SUICIDE ASSAULTS, CAP & ROMMEL
// -----------------------------------------------------------------------------
echo "\n[7] AI Upgrades: Thresholds, Personas, Objectives, Reserves, Combat, Air CAP & Rommel\n";
{
    $llm = new LlmClient(['mode' => 'mock']);

    // 7a. Proportional supply crisis threshold: 2 thirsty units in a 100-unit army MUST NOT freeze posture to consolidate
    $largeArmyRes = $llm->completeForRole('cinc', [], [
        'side' => 'cw',
        'sitrep' => [
            'side' => 'cw',
            'scenario_id' => 'scenario:the-long-retreat',
            'scenario_name' => 'El Alamein: The Long Retreat',
            'turn' => 102,
            'opstage' => 1,
            'date_label' => 'Oct IV, 1942',
            'weather' => ['season' => 'autumn', 'condition' => 'normal'],
            'friendly' => [
                'active_units' => 100,
                'combat_sp' => 450,
                'avg_cohesion' => -1.5,
                'low_fuel_units' => 3,
                'dehydrated_units' => 2,
                'pasta_short_units' => 0,
                'evaporation_pct' => 6,
                'railhead' => 'E2912',
                'railhead_label' => 'El Alamein railhead (E2912)',
                'named_formations' => ['7th Armoured Division', '9th Australian Division'],
                'ports' => ['count' => 1, 'total_effective_tons' => 5000.0],
                'air' => ['ready_aircraft' => 120],
            ],
            'spotted_enemies' => [['hex' => 'D3033']],
            'objective_hexes' => ['D3714', 'C4321', 'C4807'],
        ],
    ]);
    assertEquals('offensive', $largeArmyRes['structured']['posture'] ?? '', '100-unit CW El Alamein army with 2 thirsty units stays offensive (no hair-trigger consolidate lockout)');
    assertTrue(str_contains((string) ($largeArmyRes['structured']['persona'] ?? ''), 'Montgomery'), 'Oct 1942 CW C-in-C persona is Gen. Bernard Montgomery');
    assertTrue(str_contains((string) ($largeArmyRes['content'] ?? ''), '7th Armoured Division'), 'Dispatch cites real named formation from sitrep');

    // Whereas 25 dehydrated units out of 100 (25% >= 22%) DOES trigger consolidate
    $crisisArmyRes = $llm->completeForRole('cinc', [], [
        'side' => 'cw',
        'sitrep' => [
            'side' => 'cw',
            'scenario_id' => 'scenario:the-long-retreat',
            'turn' => 102,
            'opstage' => 1,
            'date_label' => 'Oct IV, 1942',
            'weather' => ['season' => 'autumn', 'condition' => 'normal'],
            'friendly' => [
                'active_units' => 100,
                'combat_sp' => 450,
                'avg_cohesion' => -2.0,
                'low_fuel_units' => 5,
                'dehydrated_units' => 25,
                'pasta_short_units' => 0,
            ],
            'spotted_enemies' => [],
            'objective_hexes' => ['D3714'],
        ],
    ]);
    assertEquals('consolidate', $crisisArmyRes['structured']['posture'] ?? '', '25% dehydrated army (>= 22% threshold) properly shifts to consolidate');

    // 7b. Zero 1940 anachronisms in Oct 1942 logistics dispatches & disagreements
    $axis1942Log = $llm->completeForRole('logistics', [], [
        'side' => 'axis',
        'sitrep' => [
            'side' => 'axis',
            'scenario_id' => 'scenario:the-last-chance',
            'turn' => 102,
            'opstage' => 1,
            'date_label' => 'Oct IV, 1942',
            'weather' => ['season' => 'autumn', 'condition' => 'hot'],
            'friendly' => [
                'active_units' => 80,
                'combat_sp' => 300,
                'avg_cohesion' => -1.0,
                'low_fuel_units' => 4,
                'dehydrated_units' => 0,
                'pasta_short_units' => 0,
                'evaporation_pct' => 6,
                'tobruk' => ['side' => 'axis', 'efficiency' => 5, 'blockship_penalty' => 0],
                'ports' => ['count' => 2, 'total_effective_tons' => 4500.0],
            ],
            'spotted_enemies' => [],
            'objective_hexes' => ['D3714'],
        ],
    ]);
    $axis1942Text = (string) ($axis1942Log['content'] ?? '') . ' ' . (string) ($axis1942Log['structured']['disagreement'] ?? '');
    assertTrue(!str_contains($axis1942Text, 'San Giorgio'), 'Oct 1942 Axis logistics dispatch NEVER mentions 1940 San Giorgio wreck');

    $cw1942Log = $llm->completeForRole('logistics', [], [
        'side' => 'cw',
        'sitrep' => [
            'side' => 'cw',
            'scenario_id' => 'scenario:the-long-retreat',
            'turn' => 102,
            'opstage' => 1,
            'date_label' => 'Oct IV, 1942',
            'weather' => ['season' => 'autumn', 'condition' => 'normal'],
            'friendly' => [
                'active_units' => 100,
                'combat_sp' => 450,
                'avg_cohesion' => 0.0,
                'low_fuel_units' => 1,
                'dehydrated_units' => 0,
                'pasta_short_units' => 0,
                'evaporation_pct' => 6,
                'railhead' => 'E2912',
                'railhead_label' => 'El Alamein railhead (E2912)',
                'ports' => ['count' => 1, 'total_effective_tons' => 5000.0],
            ],
            'spotted_enemies' => [],
            'objective_hexes' => ['D3714'],
        ],
    ]);
    $cw1942Text = (string) ($cw1942Log['content'] ?? '') . ' ' . (string) ($cw1942Log['structured']['disagreement'] ?? '');
    assertTrue(!str_contains($cw1942Text, 'flimsy'), 'Oct 1942 CW logistics dispatch NEVER cites 1940-41 flimsy tin 9% evaporation');
    assertTrue(!str_contains($cw1942Text, 'Mersa Matruh railhead'), 'Oct 1942 CW logistics dispatch uses actual sitrep railhead, not hardcoded Mersa Matruh');
    assertTrue(str_contains($cw1942Text, 'El Alamein railhead'), 'Oct 1942 CW logistics dispatch references actual sitrep railhead label');

    // 7c. Objective hex prioritization across scenarios
    $grazAxisObj = CommandStaff::scenarioObjectiveHexes($data, 'scenario:grazianis-offensive', 'axis');
    $sidiBarraniHex = (string) ($map->place('sidi-barrani')['hex'] ?? '');
    $giarabubHex = (string) ($map->place('giarabub')['hex'] ?? '');
    assertTrue(in_array($sidiBarraniHex, $grazAxisObj, true), 'Graziani Axis objectives include Sidi Barrani (not truncated by Cairo/Alex)');
    assertTrue(in_array($giarabubHex, $grazAxisObj, true), 'Graziani Axis objectives include Giarabub');

    $dfAxisObj = CommandStaff::scenarioObjectiveHexes($data, 'scenario:desert-fox-campaign', 'axis');
    $benghaziHex = (string) ($map->place('benghazi')['hex'] ?? '');
    $dernaHex = (string) ($map->place('derna')['hex'] ?? '');
    assertTrue(in_array($benghaziHex, $dfAxisObj, true), 'Desert Fox Axis objectives include Benghazi');
    assertTrue(in_array($dernaHex, $dfAxisObj, true), 'Desert Fox Axis objectives include Derna');

    $lrCwObj = CommandStaff::scenarioObjectiveHexes($data, 'scenario:the-long-retreat', 'cw');
    $tobrukHex = (string) ($map->place('tobruk')['hex'] ?? '');
    $matruhHex = (string) ($map->place('mersa-matruh')['hex'] ?? '');
    assertTrue(in_array($matruhHex, $lrCwObj, true) && in_array($tobrukHex, $lrCwObj, true), 'Long Retreat CW targets Axis-scoring VP hexes (Mersa Matruh, Tobruk) to deny Axis VP');

    // 7d. Reserve cap (<= 4 reserves per side across repeated reserve phases)
    $resState = GameState::fromScenario($data, 'operation-crusader', ['campaign_id' => 'test-res-cap', 'seed' => 19411118]);
    $resState->setPhase(SequenceOfPlay::OP_RESERVE_DESIGNATION);
    $resPlanner = new OperationalPlanner();
    $resDispatcher = new \CNA\Engine\CommandDispatcher();
    for ($i = 0; $i < 5; $i++) {
        $resState->setPhase(SequenceOfPlay::OP_RESERVE_DESIGNATION);
        $resPlanner->executePhase($resState, $data, $resDispatcher, [
            'axis' => ['posture' => 'defensive'],
            'cw' => ['posture' => 'defensive'],
        ], ['end_phase' => false]);
    }
    $axisReserved = 0;
    $cwReserved = 0;
    foreach ($resState->units() as $u) {
        if (($u['status'] ?? '') === 'reserve') {
            if (($u['side'] ?? '') === 'axis') {
                $axisReserved++;
            } else {
                $cwReserved++;
            }
        }
    }
    assertTrue($axisReserved <= 4 && $cwReserved <= 4, "Reserve cap enforced (axis={$axisReserved}<=4, cw={$cwReserved}<=4)");

    // 7e. No suicide close assaults against pinned strong defenders (< 0.6x odds)
    $caState = GameState::fromScenario($data, 'grazianis-offensive', ['campaign_id' => 'test-no-suicide', 'seed' => 7777]);
    $caArr = $caState->toArray();
    $caArr['units'] = [
        'unit:axis:weak-atk' => [
            'id' => 'unit:axis:weak-atk', 'name' => 'Weak Probe Coy', 'abbreviation' => 'WPC',
            'side' => 'axis', 'nation' => 'it', 'echelon' => 'company', 'unit_type' => 'infantry', 'unit_class' => 'infantry',
            'motorized' => false, 'hex' => 'C4120', 'status' => 'active',
            'toe' => [['weapon' => 'infantry', 'max' => 1, 'current' => 1]], 'strength_points' => 1,
            'cpa_base' => 10, 'cpa_used' => 0.0, 'cohesion' => 0, 'basic_morale' => 0, 'bar' => '0',
            'ratings' => ['barrage' => 0, 'anti_armour' => 0, 'close_assault_offence' => 1, 'close_assault_defence' => 1],
            'supplies' => ['fuel' => 10.0, 'water' => 10.0, 'ammo' => 10.0, 'stores' => 10.0],
            'supply_caps' => ['fuel' => 20.0, 'water' => 20.0, 'ammo' => 20.0, 'stores' => 20.0],
            'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
            'spotted_by' => ['axis' => true, 'cw' => true],
        ],
        'unit:cw:fortress-def' => [
            'id' => 'unit:cw:fortress-def', 'name' => 'Heavy Fortress Brigade', 'abbreviation' => 'HFB',
            'side' => 'cw', 'nation' => 'cw', 'echelon' => 'brigade', 'unit_type' => 'infantry', 'unit_class' => 'infantry',
            'motorized' => false, 'hex' => 'C4020', 'status' => 'pinned',
            'toe' => [['weapon' => 'infantry', 'max' => 12, 'current' => 12]], 'strength_points' => 12,
            'cpa_base' => 10, 'cpa_used' => 0.0, 'cohesion' => 0, 'basic_morale' => 1, 'bar' => '0',
            'ratings' => ['barrage' => 0, 'anti_armour' => 0, 'close_assault_offence' => 3, 'close_assault_defence' => 4],
            'supplies' => ['fuel' => 10.0, 'water' => 10.0, 'ammo' => 10.0, 'stores' => 10.0],
            'supply_caps' => ['fuel' => 20.0, 'water' => 20.0, 'ammo' => 20.0, 'stores' => 20.0],
            'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
            'spotted_by' => ['axis' => true, 'cw' => true],
        ],
    ];
    LogisticsEngine::writeState($caState, $caArr);
    $caState->setPhase(SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST);
    $caState->setActiveSide('axis');
    $caRes = $resPlanner->executePhase($caState, $data, $resDispatcher, [
        'axis' => ['posture' => 'offensive', 'risk_tolerance' => 'medium', 'priority_hexes' => ['C4020']],
    ], ['end_phase' => false]);
    $assaultCmds = array_filter($caRes['commands'], static fn (array $c): bool => ($c['type'] ?? '') === 'attack_close_assault');
    assertEquals(0, count($assaultCmds), 'Pinned strong defender is NOT suicidally close-assaulted at 1:48 odds');

    // 7f. Default checkpoint_every_stage=true in SimulationRunner::runUntilTurn()
    $cpState = GameState::fromScenario($data, 'grazianis-offensive', ['campaign_id' => 'test-default-cp', 'seed' => 19400913]);
    $cpRunner = new SimulationRunner($data, null, ['llm' => ['mode' => 'mock']]);
    $cpRunner->runUntilTurn($cpState, 1, 3, null, 40);
    assertTrue(count($cpRunner->inMemoryCheckpoints()) >= 2, 'SimulationRunner defaults checkpoint_every_stage=true without explicit option (' . count($cpRunner->inMemoryCheckpoints()) . ' checkpoints)');

    // 7g. Defensive CAP allocation (~30% of ready fighters) + Rommel escort
    $airState = GameState::fromScenario($data, 'campaign-game', ['campaign_id' => 'test-air-cap', 'seed' => 19410401]);
    $airState->setPhase(SequenceOfPlay::OP_AIR_ALLOCATION);
    $airRes = $resPlanner->executePhase($airState, $data, $resDispatcher, [
        'axis' => ['air_priority' => 'tactical'],
        'cw' => ['air_priority' => 'tactical'],
    ], ['end_phase' => false]);
    $capCmds = array_filter($airRes['commands'], static fn (array $c): bool => ($c['type'] ?? '') === 'assign_air_mission' && in_array((string) ($c['mission_id'] ?? ''), ['cap', 'cw-malta-cap'], true));
    assertTrue(count($capCmds) >= 1, 'Air allocation assigns defensive CAP / Malta CAP squadrons for real air-to-air dogfights (' . count($capCmds) . ' CAP mission(s))');
    assertEquals(0, $airRes['illegal_attempts'], 'Air allocation with CAP emitted zero illegal commands');

    // Rommel escort test: place Rommel 1 hex away from a German panzer HQ and verify escortRommel moves him onto it
    $romState = GameState::fromScenario($data, 'rommels-arrival', ['campaign_id' => 'test-rommel-escort', 'seed' => 19410331]);
    $romArr = $romState->toArray();
    $romArr['units']['unit:de:test-pz-hq'] = [
        'id' => 'unit:de:test-pz-hq', 'name' => '15th Panzer Div HQ', 'abbreviation' => '15PZ',
        'side' => 'axis', 'nation' => 'de', 'echelon' => 'division', 'unit_type' => 'hq', 'unit_class' => 'armor',
        'motorized' => true, 'hex' => 'C4607', 'status' => 'active',
        'toe' => [['weapon' => 'Pz III', 'max' => 6, 'current' => 6]], 'strength_points' => 6,
        'cpa_base' => 0, 'cpa_used' => 0.0, 'cohesion' => 0, 'basic_morale' => 1, 'bar' => '1R',
        'supplies' => ['fuel' => 20.0, 'water' => 20.0, 'ammo' => 20.0, 'stores' => 20.0],
        'supply_caps' => ['fuel' => 30.0, 'water' => 30.0, 'ammo' => 30.0, 'stores' => 30.0],
        'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
        'spotted_by' => ['axis' => true, 'cw' => false],
    ];
    $romArr['units']['unit:de:rommel'] = [
        'id' => 'unit:de:rommel', 'name' => 'Gen. Erwin Rommel', 'abbreviation' => 'ROMMEL',
        'side' => 'axis', 'nation' => 'de', 'echelon' => 'hq', 'unit_type' => 'commander', 'unit_class' => 'infantry',
        'motorized' => true, 'hex' => 'C4707', 'status' => 'active',
        'toe' => [], 'strength_points' => 0,
        'cpa_base' => 30, 'cpa_used' => 0.0, 'cohesion' => 0, 'basic_morale' => 2, 'bar' => '0',
        'supplies' => ['fuel' => 20.0, 'water' => 20.0, 'ammo' => 0.0, 'stores' => 10.0],
        'supply_caps' => ['fuel' => 20.0, 'water' => 20.0, 'ammo' => 0.0, 'stores' => 10.0],
        'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
        'spotted_by' => ['axis' => true, 'cw' => false],
    ];
    LogisticsEngine::writeState($romState, $romArr);
    $romState->setPhase(SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST);
    $romState->setActiveSide('axis');
    $romRes = $resPlanner->executePhase($romState, $data, $resDispatcher, [
        'axis' => ['posture' => 'offensive', 'priority_hexes' => ['C4807']],
    ], ['end_phase' => false]);
    $rommelAfter = $romState->findRommel();
    assertEquals('C4607', $rommelAfter['hex'] ?? '', 'Rommel escort moves unit:de:rommel onto leading German Panzer HQ hex');
    assertEquals(0, $romRes['illegal_attempts'], 'Rommel escort phase emitted zero illegal commands');
}

echo "\n==================================================\n";
echo "AI Campaign Test Results: {$passed} passed, {$failed} failed.\n";
echo "==================================================\n";

exit($failed === 0 ? 0 : 1);
