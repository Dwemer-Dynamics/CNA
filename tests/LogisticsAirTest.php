<?php

declare(strict_types=1);

require_once __DIR__ . '/../lib/autoload.php';

use CNA\Data\DataLoader;
use CNA\Engine\AirEngine;
use CNA\Engine\CommandDispatcher;
use CNA\Engine\GameState;
use CNA\Engine\LogisticsEngine;
use CNA\Engine\SequenceOfPlay;
use CNA\Engine\TurnDriver;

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
    $ok = ($expected === $actual) || (is_numeric($expected) && is_numeric($actual) && abs((float) $expected - (float) $actual) < 1e-6);
    assertTrue($ok, $msg . ($ok ? '' : ' (expected ' . var_export($expected, true) . ', got ' . var_export($actual, true) . ')'));
}

echo "=== CNA Logistics, Air, TurnDriver & CommandDispatcher Test Suite ===\n\n";

$data = new DataLoader(__DIR__ . '/../data', __DIR__ . '/..');
$map = $data->mapGraph();
$logistics = new LogisticsEngine();
$air = new AirEngine();
$turnDriver = new TurnDriver($logistics, $air);
$dispatcher = new CommandDispatcher(null, null, $logistics, $air, $turnDriver);

// -----------------------------------------------------------------------------
// 1. FUEL CAPACITY (R-043), CONSUMPTION (R-041) & EVAPORATION (§49.3, R-040, R-042)
// -----------------------------------------------------------------------------
echo "[1] Fuel Capacity, Consumption & Evaporation (§49, R-040..R-043)\n";
{
    $state = GameState::empty([
        'turn' => 10, // Nov 1940 -> CW leaky 9% tins!
        'opstage' => 1,
        'phase' => SequenceOfPlay::GT_FUEL_EVAPORATION,
        'seed' => 42,
    ]);
    $arr = $state->toArray();
    $arr['logistics']['dumps']['cw_dump'] = [
        'id' => 'cw_dump', 'side' => 'cw', 'hex' => 'D3015', 'type' => 'real', 'constructed' => true,
        'fuel' => 75.0, 'water' => 100.0, 'ammo' => 50.0, 'stores' => 50.0, 'max_capacity' => 5000.0, 'created_turn' => 1,
    ];
    $arr['logistics']['dumps']['axis_dump'] = [
        'id' => 'axis_dump', 'side' => 'axis', 'hex' => 'C4510', 'type' => 'real', 'constructed' => true,
        'fuel' => 100.0, 'water' => 100.0, 'ammo' => 50.0, 'stores' => 50.0, 'max_capacity' => 5000.0, 'created_turn' => 1,
    ];
    $arr['units']['cw_tank'] = [
        'id' => 'cw_tank', 'name' => '7th Hussars', 'abbreviation' => '7H', 'side' => 'cw', 'nation' => 'cw',
        'echelon' => 'battalion', 'unit_type' => 'tank', 'unit_class' => 'armor', 'motorized' => true,
        'hex' => 'D2814', 'status' => 'active',
        'toe' => [['weapon' => 'A9 Cruiser', 'max' => 4, 'current' => 4]],
        'strength_points' => 4, 'cpa_base' => 22, 'cpa_used' => 0.0, 'cohesion' => 0, 'basic_morale' => 1, 'bar' => '1R',
        'supplies' => ['fuel' => 100.0, 'water' => 50.0, 'ammo' => 40.0, 'stores' => 40.0],
        'supply_caps' => ['fuel' => 100.0, 'water' => 50.0, 'ammo' => 40.0, 'stores' => 40.0],
        'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
        'water_shortage_stages' => 0, 'pasta_fed' => true,
    ];
    LogisticsEngine::writeState($state, $arr);

    // R-043: CPA 22 = 5 blocks * 2 fuel_rate * 4 SP = 40 fuel capacity
    $cap = $logistics->calculateFuelCapacity($arr['units']['cw_tank'], $data);
    assertEquals(40.0, $cap, 'R-043 fuel capacity rounds part-block of CPA 22 up to 5 blocks (5 * 2 * 4 = 40)');

    // R-041: 13 CP move = 3 blocks * (2 * 4) = 24 fuel burned
    $burn = $logistics->calculateFuelConsumption($arr['units']['cw_tank'], 13.0, $data);
    assertEquals(24.0, $burn, 'R-041 fuel consumption rounds 13 CP up to 3 blocks (3 * 8 = 24)');

    // Standard Game-Turn evaporation at GT 10 (Nov 1940): CW 9% (floor(75*0.09)=6 -> 69), Axis 6% (100->94), unit tank 9% (100->91)
    $evapEvents = $logistics->applyFuelEvaporation($state, $data, false);
    $after = $state->toArray();
    assertTrue(count($evapEvents) === 1, 'Fuel evaporation emits structured event');
    assertEquals(69.0, $after['logistics']['dumps']['cw_dump']['fuel'], 'CW early-war 9% evaporation rounds down: 75 -> 69 (R-042)');
    assertEquals(94.0, $after['logistics']['dumps']['axis_dump']['fuel'], 'Axis standard 6% evaporation: 100 -> 94 (§49.3)');
    assertEquals(91.0, $after['units']['cw_tank']['supplies']['fuel'], 'Game-turn evaporation applies to unit own tanks: 100 -> 91 (R-040)');

    // Hot weather 5% evaporation: hits dumps (69 -> 69 - floor(3.45)=66), SPARES unit own tanks (stays 91)!
    $logistics->applyFuelEvaporation($state, $data, true);
    $afterHot = $state->toArray();
    assertEquals(66.0, $afterHot['logistics']['dumps']['cw_dump']['fuel'], 'Hot weather 5% evaporates dump: 69 -> 66 (§29.34/R-042)');
    assertEquals(91.0, $afterHot['units']['cw_tank']['supplies']['fuel'], 'Hot weather SPARES fuel in unit own tanks (R-040)');

    // Post-August 1941 (GT 55 = Nov 1941): CW drops from 9% to 6%
    $state->setTurn(55);
    $afterHot['logistics']['dumps']['cw_dump']['fuel'] = 100.0;
    LogisticsEngine::writeState($state, array_merge($afterHot, ['turn' => 55]));
    $logistics->applyFuelEvaporation($state, $data, false);
    assertEquals(94.0, $state->toArray()['logistics']['dumps']['cw_dump']['fuel'], 'CW jerrycan era (post-Aug 1941) drops to 6% evaporation');
}

// -----------------------------------------------------------------------------
// 2. ITALIAN PASTA WATER RULE (§52.6, R-060) & DEHYDRATION (§52.51-52.53)
// -----------------------------------------------------------------------------
echo "\n[2] Water Consumption, Italian Pasta Rule (§52.6) & Dehydration\n";
{
    $state = GameState::empty([
        'turn' => 5,
        'opstage' => 1,
        'phase' => SequenceOfPlay::OP_WATER_AND_STORES,
    ]);
    $arr = $state->toArray();
    // Italian battalion with ONLY 1 water point (enough for regular infantry 1 WP, NOT enough for extra 1 Pasta Point!) at cohesion -10
    $arr['units']['it_pasta_bn'] = [
        'id' => 'it_pasta_bn', 'name' => '1st Bersaglieri Bn', 'abbreviation' => '1B', 'side' => 'axis', 'nation' => 'it',
        'echelon' => 'battalion', 'unit_type' => 'infantry', 'unit_class' => 'infantry', 'motorized' => false,
        'hex' => 'C3515', 'status' => 'active',
        'toe' => [['weapon' => 'infantry', 'max' => 6, 'current' => 6]],
        'strength_points' => 6, 'cpa_base' => 10, 'cpa_used' => 0.0, 'cohesion' => -10, 'basic_morale' => 0, 'bar' => '0',
        'supplies' => ['fuel' => 0.0, 'water' => 1.0, 'ammo' => 10.0, 'stores' => 24.0],
        'supply_caps' => ['fuel' => 0.0, 'water' => 10.0, 'ammo' => 10.0, 'stores' => 24.0],
        'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
        'water_shortage_stages' => 0, 'pasta_fed' => true,
    ];
    // Dry British infantry company with 0 water
    $arr['units']['cw_dry_inf'] = [
        'id' => 'cw_dry_inf', 'name' => 'Dry Rifle Co', 'abbreviation' => 'DRC', 'side' => 'cw', 'nation' => 'cw',
        'echelon' => 'company', 'unit_type' => 'infantry', 'unit_class' => 'infantry', 'motorized' => false,
        'hex' => 'D2515', 'status' => 'active',
        'toe' => [['weapon' => 'infantry', 'max' => 4, 'current' => 4]],
        'strength_points' => 4, 'cpa_base' => 10, 'cpa_used' => 0.0, 'cohesion' => 0, 'basic_morale' => 1, 'bar' => '0',
        'supplies' => ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 10.0, 'stores' => 20.0],
        'supply_caps' => ['fuel' => 0.0, 'water' => 10.0, 'ammo' => 10.0, 'stores' => 20.0],
        'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
        'water_shortage_stages' => 0, 'pasta_fed' => true,
    ];
    LogisticsEngine::writeState($state, $arr);

    // Stage 1: Italian bn drinks its 1 WP, misses its Pasta Point at cohesion -10 -> collapses immediately to -26!
    $events = $logistics->processWaterAndPasta($state, $data, $map, true);
    $uIt = $state->unit('it_pasta_bn');
    $uCw = $state->unit('cw_dry_inf');
    assertEquals(false, $uIt['pasta_fed'], 'Italian battalion marked pasta_fed=false after missing extra Pasta Water Point (§52.6)');
    assertEquals(-26, $uIt['cohesion'], 'Italian battalion at -10 cohesion collapses to -26 when missing Pasta Point (§52.6.3)');
    assertEquals(1, $uCw['water_shortage_stages'], 'Dry infantry enters water shortage stage 1');
    assertEquals(4, $uCw['strength_points'], 'Dry infantry loses 0 SP on first dry stage (§52.53)');

    // Stage 2: Deliver water to Italian bn -> restores cohesion back to -10! Meanwhile dry CW inf loses 1 SP on 2nd dry stage!
    $arr2 = $state->toArray();
    $arr2['opstage'] = 2;
    $arr2['units']['it_pasta_bn']['supplies']['water'] = 5.0;
    LogisticsEngine::writeState($state, $arr2);

    $logistics->processWaterAndPasta($state, $data, $map, false);
    $uIt2 = $state->unit('it_pasta_bn');
    $uCw2 = $state->unit('cw_dry_inf');
    assertEquals(true, $uIt2['pasta_fed'], 'Italian battalion receives delayed Pasta Point');
    assertEquals(-10, $uIt2['cohesion'], 'Italian battalion cohesion restored from -26 back to -10 on Pasta delivery (§52.6.4/R-060)');
    assertEquals(3, $uCw2['strength_points'], 'Dry infantry loses 1 TOE SP on 2nd consecutive dry stage (§52.53)');
}

// -----------------------------------------------------------------------------
// 3. CONVOYS, LEAPFROGGING BAN (§53.25), DUMP DEMOLITION (E-032) & AXIS RAIL (E-033)
// -----------------------------------------------------------------------------
echo "\n[3] Truck Convoys, §53.25 Leapfrogging Ban, Dump Demolition (E-032) & Production (E-014)\n";
{
    $state = GameState::empty([
        'turn' => 12,
        'opstage' => 1,
        'phase' => SequenceOfPlay::OP_TRUCK_CONVOY,
        'seed' => 101,
    ]);
    $arr = $state->toArray();
    $arr['logistics']['dumps']['d_fwd'] = [
        'id' => 'd_fwd', 'side' => 'axis', 'hex' => 'C4510', 'type' => 'real', 'constructed' => true,
        'fuel' => 500.0, 'water' => 200.0, 'ammo' => 100.0, 'stores' => 200.0, 'max_capacity' => 9500.0, 'created_turn' => 1,
    ];
    $arr['logistics']['convoys']['conv_a'] = [
        'id' => 'conv_a', 'side' => 'axis', 'nation' => 'de', 'hex' => 'C4510',
        'trucks' => ['light' => 0, 'medium' => 5, 'heavy' => 0],
        'cpa_base' => 30, 'cpa_used' => 27.0, // Already drove 27 CP!
        'cargo' => ['fuel' => 200.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0],
        'leapfrog_locked' => false, 'route' => ['C4807', 'C4510'],
    ];
    $arr['logistics']['convoys']['conv_b'] = [
        'id' => 'conv_b', 'side' => 'axis', 'nation' => 'de', 'hex' => 'C4510',
        'trucks' => ['light' => 0, 'medium' => 5, 'heavy' => 0],
        'cpa_base' => 30, 'cpa_used' => 0.0, // Completely fresh convoy!
        'cargo' => ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0],
        'leapfrog_locked' => false, 'route' => [],
    ];
    LogisticsEngine::writeState($state, $arr);

    // Convoy A unloads at 27 + 2 = 29 CP used (legal <= 30)
    $unloadRes = $logistics->unloadConvoy($state, $data, $map, 'conv_a', 'd_fwd', ['fuel' => 100.0], false);
    assertTrue($unloadRes['ok'], 'Convoy A unloads 100 fuel at 29/30 extended CPA');

    // Convoy B (fresh 0 CP!) tries to load from d_fwd in the same OpStage (29 + 2 = 31 > 30) -> BLOCKED by §53.25 Leapfrogging Ban!
    $leapRes = $logistics->loadConvoy($state, $data, 'conv_b', 'd_fwd', ['fuel' => 100.0], false);
    assertTrue(!$leapRes['ok'] && str_contains((string) $leapRes['error'], '53.25'), '§53.25 Leapfrogging Ban rejects fresh Convoy B picking up already-travelled cargo past 30 CPA');

    // E-032 Dump Demolition Errata verification
    $demTable = $data->table('supply-dump-demolition', true);
    $minus1 = null;
    $plus7 = null;
    foreach ($demTable['rows'] as $r) {
        if ($r['die'] === -1) { $minus1 = $r['percent']; }
        if ($r['die'] === 7) { $plus7 = $r['percent']; }
    }
    assertEquals(0, $minus1, 'E-032 errata: supply-dump-demolition die -1 is 0% (not printed 33%)');
    assertEquals(100, $plus7, 'E-032 errata: supply-dump-demolition die 7 is 100% (not printed 33%)');

    // E-014 Axis Replacement Pool verification (m-11-39 prohibited!)
    $e14Res = $logistics->planStrategicProduction($state, $data, 'axis', ['m-11-39' => 2]);
    assertTrue(!$e14Res['ok'] && str_contains((string) $e14Res['error'], 'E-014'), 'E-014 rejects Axis replacement order for m-11-39');

    // Axis Railroad (§54.4 / E-033): fails with <5 hexes, succeeds with >=5 hexes + rolling stock
    $railFail = $logistics->runRailTransport($state, $data, $map, 'axis', 'D3714', 'D4014', 'fuel', 800.0);
    assertTrue(!$railFail['ok'], 'Axis railroad rejected without 5 contiguous controlled rail hexes (§54.41/E-033)');

    $arr3 = $state->toArray();
    $arr3['logistics']['railroad']['axis_controlled_hexes'] = ['D3714', 'D3814', 'D3914', 'D4014', 'D4114'];
    $arr3['logistics']['railroad']['axis_rolling_stock_lots'] = 2; // 600 tons
    $arr3['logistics']['dumps']['d_rail_src'] = [
        'id' => 'd_rail_src', 'side' => 'axis', 'hex' => 'D3714', 'type' => 'real', 'constructed' => true,
        'fuel' => 2000.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0, 'max_capacity' => 5000.0, 'created_turn' => 1,
    ];
    LogisticsEngine::writeState($state, $arr3);
    $railOk = $logistics->runRailTransport($state, $data, $map, 'axis', 'D3714', 'D4114', 'fuel', 2000.0); // 2000 * 1/8 = 250t <= 600t
    assertTrue($railOk['ok'], 'Axis railroad succeeds with 5 contiguous hexes + rolling stock (250t <= 600t, §54.4/E-033)');
}

// -----------------------------------------------------------------------------
// 4. AXIS NAVAL CONVOYS, MALTA INTERDICTION & TOBRUK SAN GIORGIO BLOCKSHIP (R-027)
// -----------------------------------------------------------------------------
echo "\n[4] Axis Convoys (§56), Malta Interdiction & Tobruk San Giorgio Port Limit (R-027)\n";
{
    $state = GameState::empty([
        'turn' => 10,
        'opstage' => 1,
        'phase' => SequenceOfPlay::GT_NAVAL_CONVOY_PLANNING,
        'seed' => 777,
    ]);
    $logistics->initPorts($state, $data, $map);
    $tobruk = $state->toArray()['logistics']['ports']['tobruk'];
    assertEquals(5, $tobruk['max_level'], 'Tobruk max efficiency level is 5 (R-027)');
    assertEquals(3, $tobruk['blockship_penalty'], 'Tobruk starts with San Giorgio 3-level blockship penalty (§55.25/R-027)');
    assertEquals(2, $tobruk['efficiency'], 'Tobruk starts at efficiency level 2 (R-027)');
    assertEquals(680.0, $logistics->effectivePortTonnage($tobruk, $data), 'Tobruk effective tonnage = ceil(1700 * 2/5) = 680t');

    // Send 3000t Axis convoy on Lane 6 to Tobruk with active Malta recon/bombing -> capped at <= 680t unloaded!
    $convEvents = $logistics->resolveAxisNavalConvoys($state, $data, $map, [
        ['lane' => 6, 'tons' => 3000.0, 'cw_recon_planes' => 8, 'cw_bomb_points' => 60, 'torpedo_majority' => true],
    ]);
    $after = $state->toArray();
    assertTrue(count($convEvents) >= 1, 'Axis convoy resolution emits arrival event');
    assertTrue($after['logistics']['ports']['tobruk']['tonnage_used_this_turn'] <= 680.0, 'Tobruk San Giorgio blockship strictly caps unloaded tonnage <= 680t');
    assertTrue($after['logistics']['shipping']['axis_sunk_tons'] >= 0.0, 'Malta interdiction resolves convoy bombing losses cleanly');
}

// -----------------------------------------------------------------------------
// 5. AIR GAME (§§33-47) & COMMONWEALTH FLEET (§30, E-030, R-019)
// -----------------------------------------------------------------------------
echo "\n[5] Air Game (Composition §35.28, Air Combat, Flak, Recon, Bombing, Malta) & CW Fleet (§30)\n";
{
    // §35.28 Squadron composition
    assertTrue($air->validateSquadronComposition('it', 'de', []), '§35.28: Italian squadron MAY hold German aircraft');
    assertTrue(!$air->validateSquadronComposition('de', 'it', []), '§35.28: German squadron CANNOT hold Italian aircraft');
    assertTrue(!$air->validateSquadronComposition('it', 'de', ['it']), '§35.28: German and Italian aircraft NEVER mix in same squadron');

    $state = GameState::empty([
        'scenario_id' => 'scenario:campaign-game',
        'turn' => 20,
        'opstage' => 1,
        'phase' => SequenceOfPlay::OP_AIR_ALLOCATION,
        'seed' => 1941,
    ]);
    $air->initFixedAirFacilities($state, $data);
    $logistics->initPorts($state, $data, $map);
    $arr = $state->toArray();

    // Create an on-map CW airfield, CW fighter + bomber + recon squadrons, Axis fighter + AA + dump target
    $arr['air']['facilities']['cw_af'] = [
        'id' => 'cw_af', 'name' => 'Matruh AF', 'side' => 'cw', 'hex' => 'D3714', 'area' => 'on_map',
        'kind' => 'airfield', 'max_capacity' => 6, 'damage' => 0, 'sgsus' => 3,
    ];
    $arr['air']['facilities']['ax_af'] = [
        'id' => 'ax_af', 'name' => 'Tobruk AF', 'side' => 'axis', 'hex' => 'C4807', 'area' => 'on_map',
        'kind' => 'airfield', 'max_capacity' => 6, 'damage' => 0, 'sgsus' => 2,
    ];
    $arr['air']['squadrons']['cw_f1'] = [
        'id' => 'cw_f1', 'name' => '73 Sqn', 'side' => 'cw', 'nation' => 'cw', 'facility_id' => 'cw_af',
        'aircraft_type' => 'aircraft:cw:hurricane-mk-i', 'ready' => 10, 'damaged' => 0, 'refitting' => 0, 'not_ready' => 0, 'pilots' => 10,
    ];
    $arr['air']['squadrons']['cw_b1'] = [
        'id' => 'cw_b1', 'name' => '55 Sqn', 'side' => 'cw', 'nation' => 'cw', 'facility_id' => 'cw_af',
        'aircraft_type' => 'aircraft:cw:blenheim-mk-iv', 'ready' => 12, 'damaged' => 0, 'refitting' => 0, 'not_ready' => 0, 'pilots' => 0,
    ];
    $arr['air']['squadrons']['cw_r1'] = [
        'id' => 'cw_r1', 'name' => '39 Sqn', 'side' => 'cw', 'nation' => 'cw', 'facility_id' => 'cw_af',
        'aircraft_type' => 'aircraft:cw:167-maryland', 'ready' => 8, 'damaged' => 0, 'refitting' => 0, 'not_ready' => 0, 'pilots' => 0,
    ];
    $arr['air']['squadrons']['ax_f1'] = [
        'id' => 'ax_f1', 'name' => 'I/JG 27', 'side' => 'axis', 'nation' => 'de', 'facility_id' => 'ax_af',
        'aircraft_type' => 'aircraft:de:bf-109e', 'ready' => 8, 'damaged' => 0, 'refitting' => 0, 'not_ready' => 0, 'pilots' => 8,
    ];
    $arr['air']['squadrons']['ax_med'] = [
        'id' => 'ax_med', 'name' => 'KG 26', 'side' => 'axis', 'nation' => 'de', 'facility_id' => 'sicily',
        'aircraft_type' => 'aircraft:de:he-111', 'ready' => 12, 'damaged' => 0, 'refitting' => 0, 'not_ready' => 0, 'pilots' => 0,
    ];
    $arr['units']['ax_aa'] = [
        'id' => 'ax_aa', 'name' => '88mm Flak Bn', 'abbreviation' => '88AA', 'side' => 'axis', 'nation' => 'de',
        'echelon' => 'battalion', 'unit_type' => 'anti-aircraft', 'unit_class' => 'gun', 'motorized' => true,
        'hex' => 'C4321', 'status' => 'active', 'anti_air' => 4, 'heavy_aa' => true,
        'strength_points' => 4, 'cpa_base' => 15, 'cpa_used' => 0.0, 'cohesion' => 0,
        'spotted_by' => ['axis' => true, 'cw' => false],
    ];
    $arr['logistics']['dumps']['ax_bardia_dump'] = [
        'id' => 'ax_bardia_dump', 'side' => 'axis', 'hex' => 'C4321', 'type' => 'real', 'constructed' => true,
        'fuel' => 1000.0, 'water' => 500.0, 'ammo' => 500.0, 'stores' => 500.0, 'max_capacity' => 9000.0, 'created_turn' => 1,
    ];
    LogisticsEngine::writeState($state, $arr);

    // Verify non-recon Blenheim IV is rejected for land-recon (§39.15)
    $badRecon = $air->assignAirMission($state, $data, $map, ['squadron_id' => 'cw_b1', 'mission_id' => 'land-recon', 'target_hex' => 'C4321', 'planes' => 4]);
    assertTrue(!$badRecon['ok'], 'Non-recon Blenheim Mk.IV correctly rejected for land-recon (§39.15)');

    // Assign CW escort CAP + Bomb Supply Dump + Land Recon (Maryland) vs Axis CAP over Bardia (C4321)
    $r1 = $air->assignAirMission($state, $data, $map, ['squadron_id' => 'cw_f1', 'mission_id' => 'cap', 'target_hex' => 'C4321', 'planes' => 8, 'pilot_rating' => 2]);
    $r2 = $air->assignAirMission($state, $data, $map, ['squadron_id' => 'ax_f1', 'mission_id' => 'cap', 'target_hex' => 'C4321', 'planes' => 6, 'pilot_rating' => 3, 'cap_mode' => 'O']);
    $r3 = $air->assignAirMission($state, $data, $map, ['squadron_id' => 'cw_b1', 'mission_id' => 'bomb-supply-dumps', 'target_hex' => 'C4321', 'planes' => 12]);
    $r4 = $air->assignAirMission($state, $data, $map, ['squadron_id' => 'cw_r1', 'mission_id' => 'land-recon', 'target_hex' => 'C4321', 'planes' => 8]);
    assertTrue($r1['ok'] && $r2['ok'] && $r3['ok'] && $r4['ok'], 'All 4 air missions validated and assigned');

    $airEvents = $air->executeAirMissions($state, $data, $map, 'land_support');
    $evCauses = array_column($airEvents, 'cause');
    assertTrue(in_array('air_to_air_combat', $evCauses, true), 'Air-to-air dogfight resolved (§45)');
    assertTrue(in_array('flak_fire', $evCauses, true), 'Anti-aircraft flak fired at mission groups (§46)');
    assertTrue(in_array('air_bombardment', $evCauses, true), 'Air bombardment resolved against supply dump (§41.35)');
    assertTrue(in_array('air_reconnaissance', $evCauses, true), 'Air reconnaissance resolved and updated FoW (§42.2)');
    assertEquals(true, $state->unit('ax_aa')['spotted_by']['cw'], 'Air recon updated spotted_by[cw]=true on enemy unit in target hex');

    // Malta raid & construction (§44)
    $maltaRes = $air->resolveMaltaRaids($state, $data, 2);
    assertTrue($maltaRes['ok'], 'Axis Malta Raid (Commitment Level 2) resolved cleanly (§44.2)');
    $air->processMaltaConstruction($state, $data);
    assertTrue(isset($state->toArray()['air']['malta']['status']), 'Malta construction updates island status (§44.13)');

    // CW Fleet (§30, R-019): Bombardment in range succeeds; west of B xx29 (Benghazi A4827) rejected!
    $fleetOk = $air->executeCwFleetAction($state, $data, $map, ['mode' => 'bombard', 'ships' => ['valiant'], 'target_hex' => 'C4321']);
    assertTrue($fleetOk['ok'], 'HMS Valiant coastal bombardment on Bardia (C4321) succeeds (§30.21)');
    $fleetOor = $air->executeCwFleetAction($state, $data, $map, ['mode' => 'bombard', 'ships' => ['arethusa'], 'target_hex' => 'A4827']);
    assertTrue(!$fleetOor['ok'] && str_contains((string) $fleetOor['error'], 'R-019'), 'CW Fleet rejects bombardment west of B xx29 (Benghazi A4827, R-019)');
}

// -----------------------------------------------------------------------------
// 6. COMMAND DISPATCHER PHASE GATING, TURN DRIVER & CAMPAIGN VICTORY (§64.7)
// -----------------------------------------------------------------------------
echo "\n[6] CommandDispatcher Phase Gating, TurnDriver & Campaign Game Victory (§64.7)\n";
{
    $state = GameState::empty([
        'scenario_id' => 'scenario:campaign-game',
        'turn' => 35,
        'opstage' => 1,
        'phase' => SequenceOfPlay::OP_TRUCK_CONVOY,
        'active_side' => 'axis',
        'seed' => 2026,
    ]);

    // Phase gating: move_unit ILLEGAL during op_truck_convoy!
    $badMove = $dispatcher->dispatch($state, $data, ['type' => 'move_unit', 'unit_id' => 'any', 'path' => ['C4807']]);
    assertTrue(!$badMove['ok'] && str_contains((string) $badMove['error'], 'illegal during phase'), 'CommandDispatcher rejects move_unit during op_truck_convoy');

    // Phase gating: convoy_move ILLEGAL during op_movement_combat_first!
    $state->setPhase(SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST);
    $badConvoy = $dispatcher->dispatch($state, $data, ['type' => 'convoy_move', 'convoy_id' => 'c1', 'path' => ['C4807']]);
    assertTrue(!$badConvoy['ok'] && str_contains((string) $badConvoy['error'], 'illegal during phase'), 'CommandDispatcher rejects convoy_move during op_movement_combat_first');

    // Active-side gating: CW cannot submit command during Axis active phase!
    $wrongSide = $dispatcher->dispatch($state, $data, ['type' => 'attack_barrage', 'side' => 'cw', 'unit_ids' => ['u1'], 'target_hex' => 'C4807']);
    assertTrue(!$wrongSide['ok'] && str_contains((string) $wrongSide['error'], 'active side'), 'CommandDispatcher rejects command from inactive side');

    // Campaign Game §64.72 CW automatic victory at GT 35 when no Axis unit on map has supply within 60 MP!
    $vicCheck = $turnDriver->evaluateVictory($state, $data);
    assertEquals('cw_victory', $vicCheck['victory']['status'], 'Campaign §64.72 triggers CW automatic victory at GT 35 when Axis has no supplied combat unit');
    assertEquals('strategic', $vicCheck['victory']['level'], 'Campaign §64.72 automatic victory level is strategic');

    // Test traceSupplyRoute & Campaign §64.71 Axis Automatic Victory (Alexandria + Cairo held 3 stages <=90 MP to dump)
    $state2 = GameState::empty([
        'scenario_id' => 'scenario:campaign-game',
        'turn' => 40,
        'opstage' => 1,
        'phase' => SequenceOfPlay::OP_VICTORY_CHECK,
    ]);
    $arr2 = $state2->toArray();
    $egyptHexes = ['E3613', 'E3714', 'E1730', 'E1829', 'E1830', 'E1930', 'E1931'];
    foreach ($egyptHexes as $idx => $eh) {
        $arr2['units']["ax_eg_{$idx}"] = [
            'id' => "ax_eg_{$idx}", 'name' => "Panzer {$idx}", 'abbreviation' => "P{$idx}", 'side' => 'axis', 'nation' => 'de',
            'echelon' => 'battalion', 'unit_type' => 'tank', 'unit_class' => 'armor', 'motorized' => true,
            'hex' => $eh, 'status' => 'active', 'strength_points' => 6, 'cpa_base' => 20, 'cpa_used' => 0.0, 'cohesion' => 0,
        ];
    }
    $arr2['logistics']['dumps']['ax_alex_dump'] = [
        'id' => 'ax_alex_dump', 'side' => 'axis', 'hex' => 'E3513', 'type' => 'real', 'constructed' => true,
        'fuel' => 500.0, 'water' => 500.0, 'ammo' => 500.0, 'stores' => 500.0, 'max_capacity' => 5000.0, 'created_turn' => 39,
    ];
    LogisticsEngine::writeState($state2, $arr2);

    $route = $logistics->traceSupplyRoute($state2, $map, 'E3613', 'axis', 90);
    assertTrue($route !== null && $route['cost'] <= 90.0, 'traceSupplyRoute finds valid Axis truck convoy supply route <= 90 MP');

    // Hold for 3 consecutive OpStages (1 full Game-Turn) -> triggers §64.71 Axis automatic victory!
    $turnDriver->evaluateVictory($state2, $data);
    assertEquals('ongoing', $state2->victory()['status'], 'Axis holding Egypt 1 OpStage is not yet full Game-Turn');
    $turnDriver->evaluateVictory($state2, $data);
    assertEquals('ongoing', $state2->victory()['status'], 'Axis holding Egypt 2 OpStages is not yet full Game-Turn');
    $v3 = $turnDriver->evaluateVictory($state2, $data);
    assertEquals('axis_victory', $v3['victory']['status'], 'Axis holding Alexandria & Cairo for full Game-Turn (3 OpStages) in supply wins §64.71 automatic victory');

    // End-phase progression through SequenceOfPlay
    $state3 = GameState::empty(['turn' => 1, 'opstage' => 1, 'phase' => SequenceOfPlay::GT_STORES_AND_PRODUCTION]);
    $endRes = $dispatcher->dispatch($state3, $data, ['type' => 'end_phase']);
    assertTrue($endRes['ok'], 'CommandDispatcher end_phase succeeds');
    assertEquals(SequenceOfPlay::GT_NAVAL_CONVOY_PLANNING, $state3->phase(), 'TurnDriver advances GT_STORES_AND_PRODUCTION -> GT_NAVAL_CONVOY_PLANNING');
}

echo "\n=== SUMMARY: {$passed} passed, {$failed} failed ===\n";
exit($failed > 0 ? 1 : 0);
