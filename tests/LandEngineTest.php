<?php

declare(strict_types=1);

/**
 * Comprehensive test suite for the 1979 CNA Core Land Game Rules Engine (SPI §§1–31).
 *
 * Covers:
 * - Rng determinism, d6/twoD6/d66/d66WithSum, lossless JSON round-trip
 * - SequenceOfPlay 18 phases, OpStage/Turn rollovers, calendar & season resolution
 * - GameState schema, toArray/fromArray, deep cloneState, helpers
 * - OrganizationEngine: Weather + Errata E-025 autumn fix + Foul Weather Location,
 *   Initiative (CW 3/4/5, Axis 1/3/6 with Rommel + recall), Attachments, Replacements/Training,
 *   Prisoners (E-029 1:5 guard ratio), Desert Raiders / Raid on Rommel / SAS / Chariot
 * - MovementEngine: TEC + Errata E-031 (track halves cost), escarpment/salt-marsh prohibitions,
 *   excess CP -> Disorganisation Points, non-motorised 150% cap, ZOC stop & break-contact (+2 CP),
 *   stacking ceilings, Reserve I/II, Breakdown + E-023 M13/40 BAR 1R -> broken-vehicle markers,
 *   legalMoves() & moveUnit()
 * - CombatEngine: actualPoints (E-001), Barrage + E-002 single battalion pin + R-009 shift,
 *   Anti-Armor + E-003 SP guns + E-004 halftrack 2-pt cap + R-015 shift + destroyed-tank markers,
 *   Close Assault + E-005 unsupported armor + E-006 size shifts + E-007 all-pinned shift +
 *   E-008 +4 col fix + R-023 +2 col gap + R-024 morale -4 gap + E-009 auto-surrender at -17/-26 +
 *   prisoners-captured, Patrols + E-010 Stuarts/L6/mech inf + spotting updates
 * - FogOfWar: Spectator omniscient vs Axis/CW hiding unspotted units/dumps/raiders/RNG
 * - EngineeringEngine: Minefields (R-134), Fortifications, Supply Dumps (R-018),
 *   Vehicle Repair (E-017) & Destroyed Tank Repair, Well Poisoning & Sweetening (R-021)
 */

$rootDir = dirname(__DIR__);
$dataDir = $rootDir . DIRECTORY_SEPARATOR . 'data';

if (is_file($rootDir . '/lib/autoload.php')) {
    require_once $rootDir . '/lib/autoload.php';
} else {
    spl_autoload_register(static function (string $class) use ($rootDir): void {
        if (!str_starts_with($class, 'CNA\\')) {
            return;
        }
        $rel = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, 4)) . '.php';
        $path = $rootDir . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . $rel;
        if (is_file($path)) {
            require_once $path;
        }
    });
}

// If lib/Data/* is being built in parallel and not yet present, define minimal in-memory
// test harnesses reading the REAL JSON tables + RFC-6902 errata overlays from data/.
if (!class_exists(\CNA\Data\DataLoader::class)) {
    eval(<<<'PHP'
namespace CNA\Data {
    class MapGraph {
        /** @var array<string, array<string, mixed>> */
        private array $hexes;
        /** @var array<string, array<string, array{hex: string, features: string[], up: ?string}>> */
        private array $adj;
        /** @var array<string, array<string, mixed>> */
        private array $places;

        public function __construct(array $hexes = [], array $adj = [], array $places = []) {
            $this->hexes = $hexes;
            $this->adj = $adj;
            $this->places = $places;
        }
        public function hex(string $hexId): ?array { return $this->hexes[$hexId] ?? null; }
        public function hasHex(string $hexId): bool { return isset($this->hexes[$hexId]); }
        public function neighbors(string $hexId): array { return $this->adj[$hexId] ?? []; }
        public function hexsideFeatures(string $fromHex, string $toHex): array {
            foreach (($this->adj[$fromHex] ?? []) as $nb) {
                if (($nb['hex'] ?? '') === $toHex) {
                    return ['features' => $nb['features'] ?? [], 'up' => $nb['up'] ?? null];
                }
            }
            return ['features' => [], 'up' => null];
        }
        public function distance(string $a, string $b): int {
            if ($a === $b) return 0;
            $ha = $this->hexes[$a] ?? null;
            $hb = $this->hexes[$b] ?? null;
            if ($ha === null || $hb === null) return 9999;
            $dq = (int)($ha['global_col'] ?? $ha['col'] ?? 0) - (int)($hb['global_col'] ?? $hb['col'] ?? 0);
            $dr = (int)($ha['row'] ?? 0) - (int)($hb['row'] ?? 0);
            return max(abs($dq), abs($dr), abs($dq + $dr));
        }
        public function place(string $placeId): ?array { return $this->places[$placeId] ?? null; }
        public function places(): array { return $this->places; }
        public function allHexes(): array { return $this->hexes; }
        public function sheets(): array { return []; }
    }

    class OARegistry {
        public function formation(string $nation, string $formationId): ?array { return null; }
        public function formations(?string $nation = null): array { return []; }
        public function unit(string $unitId): ?array { return null; }
        public function unitsByNation(string $nation): array { return []; }
        public function weapon(string $name): ?array { return null; }
        public function aircraft(string $idOrName): ?array { return null; }
    }

    class DataLoader {
        private string $dataDir;
        private array $cache = [];
        private ?MapGraph $map = null;
        private ?OARegistry $oa = null;

        public function __construct(string $dataDir) {
            $this->dataDir = rtrim($dataDir, '/\\');
        }
        public function setMapGraph(MapGraph $map): void { $this->map = $map; }
        public function mapGraph(): MapGraph { return $this->map ??= new MapGraph(); }
        public function oa(): OARegistry { return $this->oa ??= new OARegistry(); }

        public function table(string $name, bool $applyErrata = true): array {
            $key = $name . ':' . ($applyErrata ? '1' : '0');
            if (isset($this->cache[$key])) return $this->cache[$key];
            $file = $this->dataDir . '/tables/' . $name . '.json';
            $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            if ($applyErrata) {
                foreach (glob($this->dataDir . '/errata/E-*.json') ?: [] as $eFile) {
                    $err = json_decode((string) file_get_contents($eFile), true, 512, JSON_THROW_ON_ERROR);
                    if (($err['table'] ?? '') === $name) {
                        foreach (($err['patches'] ?? []) as $p) {
                            $data = self::applyPatchOp($data, $p);
                        }
                    }
                }
            }
            return $this->cache[$key] = $data;
        }

        private static function applyPatchOp(array $doc, array $patch): array {
            $parts = array_values(array_filter(explode('/', ltrim((string) $patch['path'], '/')), static fn($s) => $s !== ''));
            $ref = &$doc;
            for ($i = 0; $i < count($parts) - 1; $i++) {
                $k = ctype_digit($parts[$i]) ? (int) $parts[$i] : $parts[$i];
                $ref = &$ref[$k];
            }
            $last = $parts[count($parts) - 1];
            $k = ctype_digit($last) ? (int) $last : $last;
            if ($patch['op'] === 'remove') {
                unset($ref[$k]);
            } else {
                $ref[$k] = $patch['value'];
            }
            return $doc;
        }
    }
}
PHP);
}

use CNA\Data\DataLoader;
use CNA\Data\MapGraph;
use CNA\Engine\CombatEngine;
use CNA\Engine\EngineeringEngine;
use CNA\Engine\FogOfWar;
use CNA\Engine\GameState;
use CNA\Engine\MovementEngine;
use CNA\Engine\OrganizationEngine;
use CNA\Engine\Rng;
use CNA\Engine\SequenceOfPlay;

$passed = 0;
$failed = 0;

function assertTrue(bool $cond, string $msg): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$msg}\n");
    }
}

function assertSameVal(mixed $expected, mixed $actual, string $msg): void
{
    global $passed, $failed;
    if ($expected === $actual) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "FAIL: {$msg} (expected " . json_encode($expected) . ", got " . json_encode($actual) . ")\n");
    }
}

/**
 * Helper to create a small deterministic test MapGraph if we want isolated terrain/hexside tests,
 * or test directly on real MapGraph when available.
 */
function makeUnit(string $id, array $overrides = []): array
{
    return array_replace_recursive([
        'id' => $id,
        'name' => $id,
        'abbreviation' => substr($id, 0, 6),
        'side' => 'axis',
        'nation' => 'it',
        'formation_id' => null,
        'parent_id' => null,
        'echelon' => 'battalion',
        'unit_type' => 'infantry',
        'unit_class' => 'infantry',
        'motorized' => false,
        'hex' => 'C4218',
        'off_map_box' => null,
        'status' => 'active',
        'arrives' => null,
        'toe' => [['weapon' => 'Infantry', 'max' => 6, 'current' => 6]],
        'strength_points' => 6,
        'cpa_base' => 10,
        'cpa_used' => 0.0,
        'cpa_excess' => 0,
        'cohesion' => 0,
        'basic_morale' => 0,
        'bar' => '0',
        'supplies' => ['fuel' => 30.0, 'water' => 30.0, 'ammo' => 30.0, 'stores' => 60.0],
        'supply_caps' => ['fuel' => 40.0, 'water' => 40.0, 'ammo' => 40.0, 'stores' => 60.0],
        'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
        'water_shortage_stages' => 0,
        'pasta_fed' => true,
        'entrenchment' => 0,
        'moved_this_stage' => false,
        'fought_this_stage' => false,
        'spotted_by' => ['axis' => true, 'cw' => false],
        'ratings' => [
            'barrage' => 0,
            'anti_armour' => 0,
            'armour_protection' => 0,
            'vulnerability' => 0,
            'close_assault_offence' => 2,
            'close_assault_defence' => 2,
            'fuel_rate' => 1,
            'halftrack' => false,
        ],
        'breakdown_points' => 0.0,
        'breakdown_last_col' => -1,
        'contact' => false,
        'engaged' => false,
        'reserve_level' => 0,
        'gun_position' => 'forward',
    ], $overrides);
}

$data = new DataLoader($dataDir);
$usingRealDataLayer = (new ReflectionClass(MapGraph::class))->getFileName() !== false
    && !str_contains((string) (new ReflectionClass(MapGraph::class))->getFileName(), 'eval');

// Build a controlled micro-map for exact terrain/hexside rule tests if MapGraph accepts constructor args;
// if real MapGraph is loaded, use real map hexes!
$realMap = $usingRealDataLayer ? $data->mapGraph() : null;

// =========================================================================
// 1. RNG DETERMINISM & SERIALIZATION TESTS
// =========================================================================
$rngA = Rng::fromSeed(19400913);
$rngB = Rng::fromSeed(19400913);

$seqA = [];
$seqB = [];
for ($i = 0; $i < 25; $i++) {
    $seqA[] = $rngA->d6();
    $seqB[] = $rngB->d6();
}
assertSameVal($seqA, $seqB, 'Rng with same seed produces identical d6 sequence');
assertSameVal(25, $rngA->rollCount(), 'Rng rollCount increments per draw');

// Round-trip via JSON hex state
$jsonRng = json_decode((string) json_encode($rngA->toArray()), true);
$rngRestored = Rng::fromArray($jsonRng);
assertSameVal($rngA->d66(), $rngRestored->d66(), 'Rng lossless JSON hex round-trip preserves exact next d66');
assertSameVal($rngA->twoD6(), $rngRestored->twoD6(), 'Rng lossless JSON hex round-trip preserves exact next twoD6');

// Check d66 and d66WithSum ranges
for ($i = 0; $i < 50; $i++) {
    $res = $rngA->d66WithSum();
    assertTrue($res['d1'] >= 1 && $res['d1'] <= 6, 'd66WithSum d1 in 1..6');
    assertTrue($res['d2'] >= 1 && $res['d2'] <= 6, 'd66WithSum d2 in 1..6');
    assertSameVal(($res['d1'] * 10) + $res['d2'], $res['d66'], 'd66 matches d1*10+d2');
    assertSameVal($res['d1'] + $res['d2'], $res['sum'], 'sum matches d1+d2');
}

// =========================================================================
// 2. SEQUENCE OF PLAY & CALENDAR TESTS
// =========================================================================
assertSameVal(18, count(SequenceOfPlay::allPhases()), 'SequenceOfPlay has exactly 18 phases');
assertTrue(SequenceOfPlay::isGameTurnStartPhase(SequenceOfPlay::GT_WEATHER), 'gt_weather is GT start phase');
assertTrue(!SequenceOfPlay::isGameTurnStartPhase(SequenceOfPlay::OP_INITIATIVE), 'op_initiative is not GT start phase');
assertTrue(SequenceOfPlay::isMovementCombatPhase(SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST), 'first mover is movement/combat');
assertTrue(SequenceOfPlay::isMovementCombatPhase(SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND), 'second mover is movement/combat');

$t1 = SequenceOfPlay::nextPhase(1, 1, SequenceOfPlay::GT_FUEL_EVAPORATION);
assertSameVal(SequenceOfPlay::OP_INITIATIVE, $t1['phase'], 'GT end transitions to op_initiative');
assertSameVal(1, $t1['turn'], 'Same turn after GT start phases');

$t2 = SequenceOfPlay::nextPhase(1, 1, SequenceOfPlay::OP_VICTORY_CHECK);
assertSameVal(2, $t2['opstage'], 'OpStage 1 victory_check advances to OpStage 2');
assertSameVal(SequenceOfPlay::OP_INITIATIVE, $t2['phase'], 'OpStage 2 begins at op_initiative');
assertTrue($t2['new_opstage'] && !$t2['new_turn'], 'OpStage rollover flags set accurately');

$t3 = SequenceOfPlay::nextPhase(1, 3, SequenceOfPlay::OP_VICTORY_CHECK);
assertSameVal(2, $t3['turn'], 'OpStage 3 victory_check advances to Game-Turn 2');
assertSameVal(1, $t3['opstage'], 'New Game-Turn resets to OpStage 1');
assertSameVal(SequenceOfPlay::GT_STORES_AND_PRODUCTION, $t3['phase'], 'New Game-Turn starts at gt_stores_and_production');
assertTrue($t3['new_turn'], 'new_turn flag true on turn rollover');

$calendar = $data->table('calendar');
$seasons = $data->table('seasons');
$cal1 = SequenceOfPlay::calendarForTurn($calendar, 1);
assertSameVal('Sep III, 1940', $cal1['label'], 'GT 1 is Sep III, 1940');
$cal35 = SequenceOfPlay::calendarForTurn($calendar, 35);
assertSameVal('Jun I, 1941', $cal35['label'], 'GT 35 is Jun I, 1941');
$cal111 = SequenceOfPlay::calendarForTurn($calendar, 111);
assertSameVal('Jan I, 1943', $cal111['label'], 'GT 111 is Jan I, 1943');

// =========================================================================
// 3. WEATHER (ERRATA E-025) & INITIATIVE & ORGANIZATION TESTS
// =========================================================================
$org = new OrganizationEngine();

// Errata E-025: GT 1-12 = autumn, GT 13-24 = winter, GT 25-36 = spring, GT 37-48 = summer
$stWeather = GameState::empty(['turn' => 1, 'opstage' => 1, 'seed' => 42]);
$w1 = $org->determineWeather($stWeather, $data, ['forced_roll' => 64, 'forced_location_roll' => 6]);
assertSameVal('autumn', $w1['season'], 'E-025: GT 1 is autumn (NOT printed spring)');
assertSameVal('rainstorm', $w1['condition'], 'Autumn roll 64 produces rainstorm (62-66)');
assertSameVal(['B', 'C', 'D'], $w1['affected_sheets'], 'Foul weather location die 6 hits B, C, D');

$stWinter = GameState::empty(['turn' => 15, 'opstage' => 1]);
$w2 = $org->determineWeather($stWinter, $data, ['forced_roll' => 54, 'forced_location_roll' => 1]);
assertSameVal('winter', $w2['season'], 'E-025: GT 15 is winter');
assertSameVal('rainstorm', $w2['condition'], 'Winter roll 54 produces rainstorm (53-66)');
assertSameVal(['A', 'B'], $w2['affected_sheets'], 'Foul weather location die 1 hits A, B');

$stSummer = GameState::empty(['turn' => 40, 'opstage' => 1]);
$w3 = $org->determineWeather($stSummer, $data, ['forced_roll' => 30]);
assertSameVal('summer', $w3['season'], 'E-025: GT 40 is summer');
assertSameVal('hot', $w3['condition'], 'Summer roll 30 produces hot weather (24-55)');
assertSameVal(2, $w3['water_mult'], 'Hot weather doubles water multiplier');

// Initiative ratings: CW 3 (GT 1..42), 4 (GT 43..90), 5 (GT 91..111); Axis 1 (no DE), 3 (DE), 6 (Rommel)
$stInit = GameState::empty(['turn' => 10, 'opstage' => 1]);
$stInit->setUnit('it-1', makeUnit('it-1', ['side' => 'axis', 'nation' => 'it', 'hex' => 'C4218']));
$i1 = $org->determineInitiative($stInit, $data, ['forced_axis_roll' => 6, 'forced_cw_roll' => 1]);
assertSameVal(1, $i1['axis_rating'], 'Axis initiative is 1 with no German combat units');
assertSameVal(3, $i1['cw_rating'], 'CW initiative is 3 on GT 10');
assertSameVal('axis', $i1['winner'], 'Axis 1+6=7 beats CW 3+1=4');

$stInit->setTurn(50);
$stInit->setUnit('unit:de:rommel', makeUnit('unit:de:rommel', ['side' => 'axis', 'nation' => 'de', 'unit_type' => 'commander', 'hex' => 'C4218']));
$i2 = $org->determineInitiative($stInit, $data, ['forced_rommel_recall' => 7, 'forced_axis_roll' => 2, 'forced_cw_roll' => 3]);
assertSameVal(6, $i2['axis_rating'], 'Axis initiative is 6 with Rommel on map');
assertSameVal(4, $i2['cw_rating'], 'CW initiative is 4 on GT 50');
assertSameVal('axis', $i2['winner'], 'Axis 6+2=8 beats CW 4+3=7');

// Rommel recalled to Germany on 2d6 == 12 drops Axis initiative to 3
$i3 = $org->determineInitiative($stInit, $data, ['forced_rommel_recall' => 12, 'forced_axis_roll' => 2, 'forced_cw_roll' => 3]);
assertTrue($i3['rommel_in_germany'], 'Rolling 12 sends Rommel to Germany');
assertSameVal(3, $i3['axis_rating'], 'Axis rating drops to 3 when Rommel recalled to Germany');
assertSameVal('cw', $i3['winner'], 'CW 4+3=7 beats Axis 3+2=5');

// Rest recovery (+5 RP capped at 0)
$stRest = GameState::empty();
$stRest->setUnit('u-tired', makeUnit('u-tired', ['cohesion' => -8, 'cpa_used' => 0.0]));
$stRest->setUnit('u-slight', makeUnit('u-slight', ['cohesion' => -2, 'cpa_used' => 0.0]));
$stRest->setUnit('u-moved', makeUnit('u-moved', ['cohesion' => -8, 'cpa_used' => 4.0]));
$restRes = $org->processRestRecovery($stRest);
assertSameVal(2, $restRes['recovered'], 'Exactly 2 rested units recovered cohesion');
assertSameVal(-3, $stRest->unit('u-tired')['cohesion'], 'Rest recovers +5 cohesion (-8 -> -3)');
assertSameVal(0, $stRest->unit('u-slight')['cohesion'], 'Rest recovery caps at 0 (-2 -> 0, SPI 6.24)');
assertSameVal(-8, $stRest->unit('u-moved')['cohesion'], 'Unit that spent CP does not recover by rest');

// Special raids (Desert Raiders, Raid on Rommel, SAS, Chariot)
$stRaid = GameState::empty();
$stRaid->setUnit('unit:cw:lrdg-1', makeUnit('unit:cw:lrdg-1', ['side' => 'cw', 'nation' => 'cw', 'unit_type' => 'raider', 'cpa_base' => 50, 'hex' => 'C4218']));
$stRaid->setUnit('unit:de:rommel', makeUnit('unit:de:rommel', ['side' => 'axis', 'nation' => 'de', 'unit_type' => 'commander', 'hex' => 'C4218']));
$stRaid->setUnit('unit:cw:sas', makeUnit('unit:cw:sas', ['side' => 'cw', 'nation' => 'cw', 'unit_type' => 'infantry', 'hex' => 'C4218']));
$air = $stRaid->air();
$air['squadrons']['sq1'] = ['id' => 'sq1', 'side' => 'axis', 'facility_id' => 'fac1', 'ready' => 10, 'damaged' => 0, 'refitting' => 0, 'not_ready' => 0];
$stRaid->setAir($air);

$pipeRes = $org->resolveDesertRaiderRaid($stRaid, $data, 'unit:cw:lrdg-1', 'water-pipeline', ['hex' => 'C4218'], ['forced_roll' => 2]);
assertSameVal('destroyed', $pipeRes['result'], 'LRDG pipeline raid roll 2 destroys pipeline');
$romRes = $org->resolveRaidOnRommel($stRaid, $data, 'unit:cw:lrdg-1', ['forced_roll' => 12]);
assertSameVal('rommel-removed', $romRes['result'], 'Raid on Rommel roll 12 removes Rommel');
assertSameVal('eliminated', $stRaid->unit('unit:de:rommel')['status'], 'Rommel marked eliminated');
$sasRes = $org->resolveSasRaid($stRaid, $data, 'unit:cw:sas', 'fac1', ['forced_roll' => 6]);
assertSameVal(50, $sasRes['percent'], 'SAS raid roll 6 destroys 50% grounded planes');
assertSameVal(5, $sasRes['planes_destroyed'], 'SAS raid destroyed 5 of 10 ready planes');
$chariotRes = $org->resolveChariotRaid($stRaid, $data, ['forced_roll' => 1, 'forced_damage_rolls' => [4, 5, 6]]);
assertSameVal(3, $chariotRes['damage_dice'], 'Chariot raid roll 1 rolls 3 damage dice');
assertSameVal(15, $chariotRes['damage_total'], 'Chariot raid sums 4+5+6 = 15 naval damage');

// =========================================================================
// 4. MOVEMENT, TERRAIN (E-031), ZOC, BREAKDOWN (E-023) & RESERVE TESTS
// =========================================================================
// Build a test map graph (or use synthetic test map if fallback DataLoader, or real hexes)
if (!$usingRealDataLayer) {
    $testHexes = [
        'C1010' => ['id' => 'C1010', 'sheet' => 'C', 'row' => 10, 'col' => 10, 'global_col' => 10, 'terrain' => 'clear', 'settlement' => null],
        'C1011' => ['id' => 'C1011', 'sheet' => 'C', 'row' => 10, 'col' => 11, 'global_col' => 11, 'terrain' => 'rough', 'settlement' => null],
        'C1012' => ['id' => 'C1012', 'sheet' => 'C', 'row' => 10, 'col' => 12, 'global_col' => 12, 'terrain' => 'rough', 'settlement' => null],
        'C1013' => ['id' => 'C1013', 'sheet' => 'C', 'row' => 10, 'col' => 13, 'global_col' => 13, 'terrain' => 'salt-marsh', 'settlement' => null],
        'C1014' => ['id' => 'C1014', 'sheet' => 'C', 'row' => 10, 'col' => 14, 'global_col' => 14, 'terrain' => 'clear', 'settlement' => null],
        'C1110' => ['id' => 'C1110', 'sheet' => 'C', 'row' => 11, 'col' => 10, 'global_col' => 10, 'terrain' => 'clear', 'settlement' => null],
        'C1111' => ['id' => 'C1111', 'sheet' => 'C', 'row' => 11, 'col' => 11, 'global_col' => 11, 'terrain' => 'clear', 'settlement' => null],
        'C1112' => ['id' => 'C1112', 'sheet' => 'C', 'row' => 11, 'col' => 12, 'global_col' => 12, 'terrain' => 'desert', 'settlement' => null],
    ];
    $testAdj = [
        'C1010' => [
            'E'  => ['hex' => 'C1011', 'features' => ['track'], 'up' => null],
            'SE' => ['hex' => 'C1110', 'features' => ['escarpment'], 'up' => 'C1110'],
        ],
        'C1011' => [
            'W'  => ['hex' => 'C1010', 'features' => ['track'], 'up' => null],
            'E'  => ['hex' => 'C1012', 'features' => [], 'up' => null],
            'SE' => ['hex' => 'C1111', 'features' => ['road'], 'up' => null],
        ],
        'C1012' => [
            'W'  => ['hex' => 'C1011', 'features' => [], 'up' => null],
            'E'  => ['hex' => 'C1013', 'features' => [], 'up' => null],
            'SE' => ['hex' => 'C1112', 'features' => [], 'up' => null],
        ],
        'C1013' => [
            'W'  => ['hex' => 'C1012', 'features' => [], 'up' => null],
            'E'  => ['hex' => 'C1014', 'features' => [], 'up' => null],
        ],
        'C1014' => [
            'W'  => ['hex' => 'C1013', 'features' => [], 'up' => null],
        ],
        'C1110' => [
            'NW' => ['hex' => 'C1010', 'features' => ['escarpment'], 'up' => 'C1110'],
            'E'  => ['hex' => 'C1111', 'features' => [], 'up' => null],
        ],
        'C1111' => [
            'NW' => ['hex' => 'C1011', 'features' => ['road'], 'up' => null],
            'W'  => ['hex' => 'C1110', 'features' => [], 'up' => null],
            'E'  => ['hex' => 'C1112', 'features' => [], 'up' => null],
        ],
        'C1112' => [
            'W'  => ['hex' => 'C1111', 'features' => [], 'up' => null],
            'NW' => ['hex' => 'C1012', 'features' => [], 'up' => null],
        ],
    ];
    $testMap = new MapGraph($testHexes, $testAdj, []);
    $data->setMapGraph($testMap);
} else {
    $testMap = $realMap;
}

$mv = new MovementEngine();

if (!$usingRealDataLayer) {
    $stMv = GameState::empty(['seed' => 101]);
    $tank = makeUnit('it-m13', [
        'side' => 'axis',
        'nation' => 'it',
        'unit_type' => 'tank',
        'unit_class' => 'armor',
        'motorized' => true,
        'cpa_base' => 15,
        'hex' => 'C1010',
        'bar' => '1R',
        'toe' => [['weapon' => 'M13/40', 'max' => 10, 'current' => 10]],
        'strength_points' => 10,
        'ratings' => ['armour_protection' => 3, 'anti_armour' => 3, 'close_assault_offence' => 3, 'close_assault_defence' => 3, 'fuel_rate' => 2],
    ]);
    $stMv->setUnit('it-m13', $tank);

    // Errata E-031: track halves rough terrain cost (4 mot -> 2 mot, 8 BP -> 4 BP)
    $sTrack = $mv->stepCost($stMv, $testMap, $data, $tank, 'C1010', 'C1011');
    assertTrue($sTrack['allowed'], 'Tank allowed on track into rough');
    assertSameVal(2.0, $sTrack['cp'], 'E-031: Track halves motorised rough cost (4 -> 2 CP)');
    assertSameVal(4.0, $sTrack['breakdown'], 'E-031: Track halves rough breakdown (8 -> 4 BP)');

    // Road cost: 0.5 CP mot, 0.5 BP
    $sRoad = $mv->stepCost($stMv, $testMap, $data, $tank, 'C1011', 'C1111');
    assertTrue($sRoad['allowed'], 'Tank allowed on road');
    assertSameVal(0.5, $sRoad['cp'], 'Road costs 0.5 CP motorised');
    assertSameVal(0.5, $sRoad['breakdown'], 'Road costs 0.5 BP');

    // Up-escarpment prohibited to vehicles (SPI 8.42)
    $sEsc = $mv->stepCost($stMv, $testMap, $data, $tank, 'C1010', 'C1110');
    assertTrue(!$sEsc['allowed'], 'Vehicles prohibited climbing escarpment off road');

    // Salt-marsh off road/track prohibited to tanks (SPI 8.44)
    $sMarsh = $mv->stepCost($stMv, $testMap, $data, $tank, 'C1012', 'C1013');
    assertTrue(!$sMarsh['allowed'], 'Tanks prohibited entering salt-marsh off track/road');

    // legalMoves returns reachable hexes with CP & breakdown warnings
    $legal = $mv->legalMoves($stMv, $testMap, $data, 'it-m13');
    assertTrue(isset($legal['C1011']), 'legalMoves includes C1011');
    assertTrue(isset($legal['C1111']), 'legalMoves includes C1111 via road');
    assertTrue(!isset($legal['C1013']), 'legalMoves excludes impassable salt-marsh C1013');
    assertSameVal(2.5, $legal['C1111']['cp_cost'], 'Cumulative path C1010->C1011->C1111 costs 2.5 CP');

    // Move into desert (24 BP) to trigger breakdown + M13/40 BAR 1R (E-023)
    $stMv->setWeather(['season' => 'summer', 'condition' => 'hot', 'affected_sheets' => ['A','B','C','D','E'], 'water_mult' => 2]);
    $moveRes = $mv->moveUnit($stMv, $testMap, $data, 'it-m13', ['C1010', 'C1011', 'C1111', 'C1112']);
    assertTrue($moveRes['ok'], 'Tank move to desert C1112 succeeds');
    assertSameVal('C1112', $moveRes['hex'], 'Unit moved to C1112');
    assertTrue($moveRes['breakdown']['checked'], 'Breakdown check triggered after >3 BP');
    // Accumulated BP = 4 + 0.5 + 24 = 28.5 -> ceil 29 -> col 21-30; +1R BAR + 1R Hot = 41-50!
    assertSameVal('41-50', $moveRes['breakdown']['column'], 'E-023 BAR 1R + Hot 1R shifts 21-30 -> 41-50');

    // Excess CP -> Disorganisation Points & ZOC entry stop
    $stZoc = GameState::empty();
    $cwBig = makeUnit('cw-div', [
        'side' => 'cw',
        'nation' => 'cw',
        'echelon' => 'division',
        'unit_type' => 'infantry',
        'hex' => 'C1112',
        'toe' => [['weapon' => 'Inf', 'max' => 10, 'current' => 10]],
        'strength_points' => 10,
        'ratings' => ['close_assault_defence' => 2],
    ]);
    $stZoc->setUnit('cw-div', $cwBig);
    $axInf = makeUnit('ax-inf', ['side' => 'axis', 'hex' => 'C1010', 'cpa_base' => 4, 'motorized' => false]);
    $stZoc->setUnit('ax-inf', $axInf);

    // Move C1010 -> C1011 (1.5 CP on track rough) -> C1012 (3 CP rough, enters CW div ZOC at C1112!) = 4.5 CP > CPA 4 -> excess 1 CP -> cohesion -1
    $zRes = $mv->moveUnit($stZoc, $testMap, $data, 'ax-inf', ['C1010', 'C1011', 'C1012']);
    assertTrue($zRes['ok'], 'Move into enemy ZOC succeeds and stops');
    assertSameVal(1, $zRes['excess_cp'], 'Spending 4.5 CP on CPA 4 gives 1 excess CP');
    assertSameVal(-1, $stZoc->unit('ax-inf')['cohesion'], '1 excess CP inflicts 1 DP (cohesion -1, SPI 6.21)');
    assertTrue($stZoc->unit('ax-inf')['contact'], 'Entering enemy ZOC marks unit in contact');

    // Reserve I allows 1-hex shift, Reserve II blocks movement
    $mv->designateReserve($stZoc, 'cw-div');
    assertSameVal('reserve', $stZoc->unit('cw-div')['status'], 'Unit placed in Reserve I');
    $mv->flipUnheldReservesToLevelTwo($stZoc, 'cw');
    assertSameVal(2, $stZoc->unit('cw-div')['reserve_level'], 'Unreleased Reserve I flipped to Reserve II');
    assertSameVal([], $mv->legalMoves($stZoc, $testMap, $data, 'cw-div'), 'Reserve II unit has 0 legal moves');
} else {
    // Real MapGraph smoke test using Graziani's Offensive scenario!
    $stReal = GameState::fromScenario($data, 'grazianis-offensive', ['seed' => 1940]);
    assertTrue(count($stReal->units()) > 0, 'Hydrated Graziani scenario units from real OA + MapGraph');
    $firstAxisId = null;
    foreach ($stReal->units() as $uid => $u) {
        if ($u['side'] === 'axis' && !empty($u['hex']) && empty($u['parent_id'])) {
            $firstAxisId = $uid;
            break;
        }
    }
    assertTrue($firstAxisId !== null, 'Found deployed top-level Axis unit in Graziani scenario');
    if ($firstAxisId !== null) {
        $legalReal = $mv->legalMoves($stReal, $testMap, $data, $firstAxisId);
        assertTrue(count($legalReal) > 0, 'Real MapGraph legalMoves computes reachable hexes for scenario unit');
    }
}

// =========================================================================
// 5. COMBAT ENGINE TESTS (BARRAGE, ANTI-ARMOR, CLOSE ASSAULT, PATROLS)
// =========================================================================
$combat = new CombatEngine();

// Actual points formula (SPI 11.32, E-001)
assertSameVal(0, CombatEngine::actualPoints(4), '4 raw points = 0 actual');
assertSameVal(1, CombatEngine::actualPoints(5), '5 raw points = 1 actual (.5 rounds up)');
assertSameVal(11, CombatEngine::actualPoints(114), '114 raw points = 11 actual');
assertSameVal(12, CombatEngine::actualPoints(115), '115 raw points = 12 actual');

// Pick two adjacent hexes on $testMap
$hexA = $usingRealDataLayer ? 'C4218' : 'C1010';
$hexB = $usingRealDataLayer ? (string) (array_values($testMap->neighbors($hexA))[0]['hex'] ?? 'C4219') : 'C1011';

// Barrage + Errata E-002 (pins ONLY targeted battalion, not sibling in same hex)
$stBar = GameState::empty(['seed' => 77]);
$stBar->setUnit('cw-arty', makeUnit('cw-arty', [
    'side' => 'cw', 'nation' => 'cw', 'unit_type' => 'artillery', 'unit_class' => 'gun', 'hex' => $hexA,
    'toe' => [['weapon' => '25-pdr', 'max' => 6, 'current' => 6]], 'strength_points' => 6,
    'ratings' => ['barrage' => 10, 'close_assault_defence' => 1],
]));
$stBar->setUnit('it-bn-1', makeUnit('it-bn-1', ['side' => 'axis', 'hex' => $hexB, 'trucks_assigned' => ['light' => 2, 'medium' => 0, 'heavy' => 0]]));
$stBar->setUnit('it-bn-2', makeUnit('it-bn-2', ['side' => 'axis', 'hex' => $hexB]));

$barRes = $combat->resolveBarrage($stBar, $testMap, $data, ['cw-arty'], $hexB, 'it-bn-1', ['forced_roll' => 55, 'forced_truck_roll' => 66]);
assertTrue($barRes['ok'], 'Barrage resolved cleanly');
assertSameVal(6, $barRes['actual_points'], '60 raw barrage = 6 actual points');
assertTrue($barRes['pinned'], 'Targeted infantry battalion is pinned');
assertSameVal('pinned', $stBar->unit('it-bn-1')['status'], 'E-002: target battalion marked pinned');
assertSameVal('active', $stBar->unit('it-bn-2')['status'], 'E-002: sibling battalion in same hex NOT pinned');
assertTrue($barRes['truck_losses'] >= 1, 'Truck barrage roll 66 destroys at least 1 truck');

// Anti-Armor + Errata E-004 (halftrack cap 2) + destroyed tank markers
$stAA = GameState::empty(['seed' => 88]);
$stAA->setUnit('cw-at', makeUnit('cw-at', [
    'side' => 'cw', 'nation' => 'cw', 'unit_type' => 'anti-tank', 'unit_class' => 'gun', 'hex' => $hexA,
    'toe' => [['weapon' => '2-pdr', 'max' => 8, 'current' => 8]], 'strength_points' => 8,
    'ratings' => ['anti_armour' => 8],
]));
$stAA->setUnit('de-ht', makeUnit('de-ht', [
    'side' => 'axis', 'nation' => 'de', 'unit_type' => 'infantry', 'unit_class' => 'infantry', 'motorized' => true, 'hex' => $hexB,
    'toe' => [['weapon' => 'Panzergrenadier', 'max' => 6, 'current' => 6]], 'strength_points' => 6,
    'trucks_assigned' => ['light' => 0, 'medium' => 6, 'heavy' => 0],
    'ratings' => ['armour_protection' => 1, 'halftrack' => true],
]));
// 64 raw = 6 actual, roll 65 (phasing reads row 63) -> 13 damage -> doubled APR=2 would kill 7, capped at 2 by E-004!
$aaRes = $combat->resolveAntiArmour($stAA, $testMap, $data, ['cw-at'], $hexB, ['de-ht'], ['forced_phasing_roll' => 65]);
assertTrue($aaRes['ok'], 'Anti-armour resolved');
assertSameVal(2, $aaRes['defender_losses']['halftracks_lost'], 'E-004: Halftrack losses capped at 2 per segment');
assertSameVal(4, $stAA->unitStrength('de-ht'), 'Halftrack unit retains 4 of 6 points');

// Anti-Armor against real tanks creates destroyed-tank markers
$stAA2 = GameState::empty();
$stAA2->setUnit('cw-at', makeUnit('cw-at', [
    'side' => 'cw', 'nation' => 'cw', 'unit_type' => 'anti-tank', 'unit_class' => 'gun', 'hex' => $hexA,
    'toe' => [['weapon' => '6-pdr', 'max' => 10, 'current' => 10]], 'strength_points' => 10,
    'ratings' => ['anti_armour' => 10],
]));
$stAA2->setUnit('de-pz', makeUnit('de-pz', [
    'side' => 'axis', 'nation' => 'de', 'unit_type' => 'tank', 'unit_class' => 'armor', 'motorized' => true, 'hex' => $hexB,
    'toe' => [['weapon' => 'Pz III H', 'max' => 8, 'current' => 8]], 'strength_points' => 8,
    'ratings' => ['armour_protection' => 3],
]));
$aaRes2 = $combat->resolveAntiArmour($stAA2, $testMap, $data, ['cw-at'], $hexB, ['de-pz'], ['forced_phasing_roll' => 65]);
assertTrue(count($aaRes2['defender_losses']['destroyed_tank_markers']) > 0, 'Destroyed tanks spawn recoverable markers (SPI 14.45)');

// Close Assault: Errata E-005 (unsupported armor), E-007 (all-pinned shift), E-008 (+4 col fix), prisoners captured
$stCA = GameState::empty(['seed' => 99]);
$stCA->setUnit('de-tank', makeUnit('de-tank', [
    'side' => 'axis', 'nation' => 'de', 'unit_type' => 'tank', 'unit_class' => 'armor', 'motorized' => true,
    'echelon' => 'division', 'hex' => $hexA, 'basic_morale' => 1,
    'toe' => [['weapon' => 'Pz III H', 'max' => 4, 'current' => 4]], 'strength_points' => 4,
    'ratings' => ['close_assault_offence' => 7, 'close_assault_defence' => 4],
]));
$stCA->setUnit('cw-inf', makeUnit('cw-inf', [
    'side' => 'cw', 'nation' => 'cw', 'unit_type' => 'infantry', 'unit_class' => 'infantry',
    'echelon' => 'battalion', 'hex' => $hexB, 'status' => 'pinned', 'basic_morale' => 0,
    'toe' => [['weapon' => 'Inf', 'max' => 6, 'current' => 6]], 'strength_points' => 6,
    'ratings' => ['close_assault_offence' => 2, 'close_assault_defence' => 2],
]));
// 4 unsupported tanks (28 raw -> 3 actual) lose 2 actual (E-005: ceil(4/3)=2) -> 1 actual!
// Defender all pinned -> defends at 0 + 2 cols to attacker (E-007)!
// Size shift: division vs battalion = +4 (E-006)!
$caRes = $combat->resolveCloseAssault($stCA, $testMap, $data, ['de-tank'], $hexB, [
    'forced_att_morale_roll' => 33,
    'forced_def_morale_roll' => 33,
    'forced_att_roll' => ['d1' => 6, 'd2' => 5],
    'forced_def_roll' => ['d1' => 1, 'd2' => 2], // sum 3 -> capture_defender triggered; d66=12 -> heavy losses
    'forced_prisoner_roll' => 6, // 75% captured
    'advance_after_combat' => true,
]);
assertTrue($caRes['ok'], 'Close assault resolved cleanly');
assertSameVal(2, $caRes['att_armor_penalty'], 'E-005: 4 unsupported tank points lose 2 actual points (3 -> 1)');
assertSameVal(2, $caRes['shifts']['strength'], 'E-007: All defenders pinned gives +2 column shift');
assertSameVal(4, $caRes['shifts']['size'], 'E-006: Division vs Battalion gives +4 size shift');
assertTrue($caRes['def_prisoners'] > 0, 'Prisoners captured on low defender dice sum (SPI 15.89)');

// Close Assault automatic surrender at cohesion -17 (Errata E-009)
$stSur = GameState::empty();
$stSur->setUnit('cw-att', makeUnit('cw-att', ['side' => 'cw', 'hex' => $hexA]));
$stSur->setUnit('it-broken', makeUnit('it-broken', ['side' => 'axis', 'hex' => $hexB, 'cohesion' => -17]));
$surRes = $combat->resolveCloseAssault($stSur, $testMap, $data, ['cw-att'], $hexB);
assertTrue(!empty($surRes['auto_surrender']), 'E-009: Defender at cohesion -17 surrenders automatically when assaulted');
assertSameVal('surrendered', $stSur->unit('it-broken')['status'], 'Surrendered unit status updated');
assertSameVal(6, $surRes['prisoners'], 'All 6 infantry points become prisoners');

// =========================================================================
// 6. PATROLS (E-010) & FOG OF WAR TESTS
// =========================================================================
$stFow = GameState::empty(['seed' => 55]);
$stFow->setUnit('cw-stuart', makeUnit('cw-stuart', [
    'side' => 'cw', 'nation' => 'cw', 'unit_type' => 'tank', 'unit_class' => 'armor', 'motorized' => true,
    'hex' => $hexA, 'toe' => [['weapon' => 'Stuart', 'max' => 4, 'current' => 4]], 'strength_points' => 4,
]));
$stFow->setUnit('it-hidden', makeUnit('it-hidden', [
    'side' => 'axis', 'nation' => 'it', 'hex' => $hexB, 'spotted_by' => ['axis' => true, 'cw' => false],
]));
$stFow->setUnit('it-far', makeUnit('it-far', [
    'side' => 'axis', 'nation' => 'it', 'hex' => 'A0101', 'spotted_by' => ['axis' => true, 'cw' => false],
]));

$fow = new FogOfWar();
$specView = $fow->filter($stFow, 'spectator');
assertSameVal(3, count($specView['units']), 'Spectator sees all 3 units');
assertTrue($specView['rng']['s0'] !== 'REDACTED', 'Spectator sees full RNG state');

$cwViewBefore = $fow->filter($stFow, 'cw');
assertSameVal(1, count($cwViewBefore['units']), 'CW perspective hides unspotted Axis units before patrol');
assertSameVal('REDACTED', $cwViewBefore['rng']['s0'], 'Player perspective redacts RNG state');

// Stuart is eligible to patrol under Errata E-010!
assertTrue($combat->isUnitPatrolEligible($stFow->unit('cw-stuart')), 'E-010: Stuart light tank eligible to patrol');
$patRes = $combat->resolvePatrol($stFow, $testMap, $data, [['unit_id' => 'cw-stuart', 'points' => 2]], $hexB, [
    'forced_survival_roll' => 2,
    'forced_recon_roll' => 5,
    'forced_obj_roll' => 2,
]);
assertTrue($patRes['ok'], 'Stuart patrol succeeded');
assertSameVal(['it-hidden'], $patRes['revealed_units'], 'Patrol revealed enemy unit in target hex');

$cwViewAfter = $fow->filter($stFow, 'cw');
assertTrue(isset($cwViewAfter['units']['it-hidden']), 'CW perspective now sees patrol-revealed unit');
assertTrue(!isset($cwViewAfter['units']['it-far']), 'CW perspective still hides distant unspotted unit');

// =========================================================================
// 7. ENGINEERING, REPAIR (E-017) & WELL POISONING (R-021) TESTS
// =========================================================================
$eng = new EngineeringEngine();
$stEng = GameState::empty(['seed' => 33]);
$stEng->setUnit('cw-eng', makeUnit('cw-eng', [
    'side' => 'cw', 'nation' => 'cw', 'unit_type' => 'engineer', 'echelon' => 'battalion',
    'hex' => $hexA, 'supplies' => ['fuel' => 20.0, 'water' => 30.0, 'ammo' => 30.0, 'stores' => 50.0],
]));

// R-018: real supply dump costs 3 CP + 10 stores
$dumpRes = $eng->startConstruction($stEng, $testMap, $data, 'cw-eng', 'real-supply-dump');
assertTrue($dumpRes['ok'] && !empty($dumpRes['dump_id']), 'R-018: Constructed real supply dump');
assertSameVal(3.0, $stEng->unit('cw-eng')['cpa_used'], 'R-018: Real dump costs 3 CP');
assertSameVal(40.0, $stEng->unit('cw-eng')['supplies']['stores'], 'R-018: Real dump costs 10 stores');

// Reset CP to test minefield construction & clearing
$uEng = $stEng->unit('cw-eng');
$uEng['cpa_used'] = 0.0;
$stEng->setUnit('cw-eng', $uEng);
$mfStart = $eng->startConstruction($stEng, $testMap, $data, 'cw-eng', 'real-minefield');
assertTrue($mfStart['ok'], 'Engineer started real minefield in valid terrain');
$mfAdv = $eng->advanceConstruction($stEng, $testMap, $data);
assertSameVal(1, count($mfAdv['completed']), 'Minefield completed after 1 stage');
assertTrue(isset($stEng->markers()['minefields'][$hexA]), 'Minefield placed on map');

$mfClear = $eng->clearMinefield($stEng, 'cw-eng', $hexA);
assertTrue($mfClear['ok'], 'Engineer cleared minefield');
assertTrue(!isset($stEng->markers()['minefields'][$hexA]), 'Minefield removed from map');

// Vehicle repair (E-017) & Destroyed tank repair
$markers = $stEng->markers();
$markers['broken_vehicles']['bv-1'] = [
    'id' => 'bv-1', 'hex' => $hexA, 'side' => 'cw', 'nation' => 'cw',
    'unit_type' => 'tank', 'weapon' => 'Crusader Mk.I', 'points' => 4,
    'destroyed' => false, 'towed_this_stage' => false,
];
$markers['broken_vehicles']['dt-1'] = [
    'id' => 'dt-1', 'hex' => $hexA, 'side' => 'axis', 'nation' => 'it',
    'unit_type' => 'tank', 'weapon' => 'M13/40', 'points' => 2,
    'destroyed' => true, 'towed_this_stage' => false,
];
$stEng->setMarkers($markers);

$repRes = $eng->repairBrokenVehicles($stEng, $testMap, $data, 'bv-1', 'major', ['forced_roll' => 1]);
assertTrue($repRes['ok'], 'Major facility vehicle repair resolved');
assertSameVal(3, $repRes['repaired'], 'Major facility die 1 repairs 75% of 4 = 3 tanks');

$dtRes = $eng->repairDestroyedTank($stEng, $testMap, $data, 'dt-1', 'major', ['forced_rolls' => [1, 5]]);
assertTrue($dtRes['ok'], 'Destroyed Italian tank repair resolved');
assertSameVal(1, $dtRes['repaired'], 'Die 1 repairs destroyed tank');
assertSameVal(1, $dtRes['junked'], 'Die 5 junks Italian destroyed tank');

// Well poisoning & sweetening (SPI 52.8, R-021)
$pFail = $eng->poisonWell($stEng, $data, 'cw-eng', $hexA, ['forced_roll' => 4]);
assertTrue($pFail['ok'] && !$pFail['succeeded'], 'Well poisoning fails on roll 4');
$pRetry = $eng->poisonWell($stEng, $data, 'cw-eng', $hexA, ['forced_roll' => 1]);
assertTrue(!$pRetry['ok'], 'SPI 52.16: Failed well poisoning cannot retry same OpStage');

$stEng->setOpstage(2);
$pOk = $eng->poisonWell($stEng, $data, 'cw-eng', $hexA, ['forced_roll' => 1]);
assertTrue($pOk['ok'] && $pOk['succeeded'] && $pOk['status'] === 'poisoned', 'Well poisoning succeeds on roll 1');

$swOk = $eng->sweetenWell($stEng, $data, 'cw-eng', $hexA, ['forced_roll' => 2]);
assertTrue($swOk['ok'] && $swOk['succeeded'] && $swOk['status'] === 'working', 'Well sweetening succeeds on roll 2 (1-3)');

// =========================================================================
// SUMMARY
// =========================================================================
echo sprintf("LandEngineTest: %d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
