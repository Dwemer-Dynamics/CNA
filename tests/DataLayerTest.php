<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/autoload.php';

use CNA\App\Config;
use CNA\App\Database;
use CNA\Data\DataLoader;
use CNA\Data\ErrataPatcher;
use CNA\Data\MapGraph;

$passed = 0;
$failed = 0;

function check(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
    } else {
        $failed++;
        fwrite(STDERR, "[FAIL] {$label}\n");
    }
}

function checkEquals(mixed $expected, mixed $actual, string $label): void
{
    if ($expected === $actual) {
        check(true, $label);
    } else {
        $expStr = json_encode($expected, JSON_UNESCAPED_SLASHES);
        $actStr = json_encode($actual, JSON_UNESCAPED_SLASHES);
        check(false, "{$label} (expected {$expStr}, got {$actStr})");
    }
}

$root = dirname(__DIR__);
$loader = new DataLoader($root . '/data', $root);

// 1. DwemerDistro contract checks
$manifest = json_decode((string) file_get_contents($root . '/dwemer-mod.json'), true);
checkEquals(1, $manifest['schema_version'] ?? null, 'dwemer-mod.json schema_version === 1');
checkEquals('cna', $manifest['id'] ?? null, 'dwemer-mod.json id === cna');
checkEquals('ui/', $manifest['dashboard_path'] ?? null, 'dwemer-mod.json dashboard_path === ui/');
checkEquals('health.php', $manifest['health_path'] ?? null, 'dwemer-mod.json health_path === health.php');
checkEquals('scripts/migrate.php', $manifest['setup']['migrate_script'] ?? null, 'dwemer-mod.json migrate_script');
checkEquals('scripts/service.sh', $manifest['setup']['service_script'] ?? null, 'dwemer-mod.json service_script');

$cfgTemplate = (string) file_get_contents($root . '/config/config.example.php');
checkEquals(1, substr_count($cfgTemplate, 'CHANGE_ME_TOKEN'), 'config.example.php has CHANGE_ME_TOKEN exactly once');
checkEquals(1, substr_count($cfgTemplate, 'cna_ai_mod'), 'config.example.php has cna_ai_mod exactly once');
$cfgArray = require $root . '/config/config.example.php';
check(is_array($cfgArray) && ($cfgArray['token'] ?? null) === 'CHANGE_ME_TOKEN', 'config.example.php returns valid array');
checkEquals('mock', $cfgArray['llm']['mode'] ?? null, 'config.example.php defaults llm.mode to mock');
checkEquals(null, Database::schemaManifestProblem($root . '/sql'), 'sql/ matches Database::SCHEMA_MIGRATIONS');

$effLlm = Config::effectiveLlmConfig([
    'llm' => [
        'mode' => 'openrouter',
        'model' => 'base-model',
        'api_key' => 'secret',
        'roles' => ['cinc' => ['model' => 'cinc-model', 'mode' => '']],
    ],
], 'cinc');
checkEquals('openrouter', $effLlm['mode'], 'effectiveLlmConfig inherits empty role override');
checkEquals('cinc-model', $effLlm['model'], 'effectiveLlmConfig applies non-empty role override');

// 2. All 78 tables load cleanly
$tableNames = $loader->tableNames();
checkEquals(78, count($tableNames), 'DataLoader discovers all 78 tables');
foreach ($tableNames as $tName) {
    $raw = $loader->table($tName, false);
    $patched = $loader->table($tName, true);
    check(is_array($raw) && $raw !== [], "Raw table loads: {$tName}");
    check(is_array($patched) && $patched !== [], "Patched table loads: {$tName}");
}

// 3. All 7 errata overlays apply accurately
$errata = $loader->errataIndex();
checkEquals(7, count($errata), 'DataLoader discovers all 7 errata overlays');

// E-008: close-assault-results
$carRaw = $loader->table('close-assault-results', false);
$carPatched = $loader->table('close-assault-results', true);
checkEquals(['from' => 24, 'to' => 45], $carRaw['losses']['defender']['10']['+4'] ?? null, 'E-008 raw value is 24..45');
checkEquals(['from' => 34, 'to' => 45], $carPatched['losses']['defender']['10']['+4'] ?? null, 'E-008 patched value is 34..45');

// E-012: replacement-conversion (removes row 19 SGSU line)
$rcRaw = $loader->table('replacement-conversion', false);
$rcPatched = $loader->table('replacement-conversion', true);
checkEquals(count($rcRaw['rows']) - 1, count($rcPatched['rows']), 'E-012 removes SGSU row from replacement-conversion');

// E-014: axis-replacement-pool
$arpPatched = $loader->table('axis-replacement-pool', true);
checkEquals(['m-11-39'], $arpPatched['italian']['no_replacements_for'] ?? null, 'E-014 corrects M 11/39 note');

// E-025: weather (turns 1-12 moved to autumn)
$wPatched = $loader->table('weather', true);
checkEquals('spring', $wPatched['rows'][0]['season'] ?? null, 'E-025 row 0 is spring');
checkEquals(25, $wPatched['rows'][0]['turns'][0]['from'] ?? null, 'E-025 spring starts turn 25');
checkEquals('autumn', $wPatched['rows'][2]['season'] ?? null, 'E-025 row 2 is autumn');
checkEquals(1, $wPatched['rows'][2]['turns'][0]['from'] ?? null, 'E-025 autumn starts turn 1');

// E-031: terrain-effects
$tePatched = $loader->table('terrain-effects', true);
check(!isset($tePatched['rows'][9]['footnotes']), 'E-031 removes footnote 4 from swamp');
checkEquals([4], $tePatched['rows'][8]['footnotes'] ?? null, 'E-031 adds footnote 4 to major-city');
checkEquals('halves-hex-terrain', $tePatched['rows'][13]['cp'] ?? null, 'E-031 sets track cp to halves-hex-terrain');

// E-032: supply-dump-demolition
$sddPatched = $loader->table('supply-dump-demolition', true);
checkEquals(0, $sddPatched['rows'][1]['percent'] ?? null, 'E-032 sets die -1 demolition percent to 0');
checkEquals(100, $sddPatched['rows'][9]['percent'] ?? null, 'E-032 sets die 7 demolition percent to 100');

// E-035: reinforcement-schedule (inserts 42nd RTR @ 28/2 and 32nd Army Tank Bde withdrawal @ 64/2)
$rsRaw = $loader->table('reinforcement-schedule', false);
$rsPatched = $loader->table('reinforcement-schedule', true);
checkEquals(count($rsRaw['rows']) + 2, count($rsPatched['rows']), 'E-035 inserts 2 rows into reinforcement-schedule');
$found42 = false;
$found32 = false;
foreach ($rsPatched['rows'] as $row) {
    if (($row['game_turn'] ?? 0) === 28 && ($row['opstage'] ?? 0) === 2 && in_array('unit:cw:42-rtr', $row['units'] ?? [], true)) {
        $found42 = ($row['trucks']['medium'] ?? 0) === 4;
    }
    if (($row['game_turn'] ?? 0) === 64 && ($row['opstage'] ?? 0) === 2 && ($row['kind'] ?? '') === 'withdraws'
        && in_array('unit:cw:32-army-tank-bde-hq', $row['units'] ?? [], true)) {
        $found32 = true;
    }
}
check($found42, 'E-035 adds 42nd RTR arriving at 28/2 with 4 medium trucks');
check($found32, 'E-035 adds 32nd Army Tank Bde withdrawal at 64/2');

// Standalone ErrataPatcher pointer unescaping test
$doc = ['a/b' => ['c~d' => [10, 20]]];
$doc = ErrataPatcher::apply($doc, [
    ['op' => 'add', 'path' => '/a~1b/c~0d/-', 'value' => 30],
    ['op' => 'add', 'path' => '/a~1b/c~0d/1', 'value' => 15],
]);
checkEquals([10, 15, 20, 30], $doc['a/b']['c~d'], 'ErrataPatcher handles RFC-6901 escapes and list insertions');

// 4. MapGraph tests
$map = $loader->mapGraph();
checkEquals(7073, $map->hexCount(), 'MapGraph loads all 7,073 hexes');
checkEquals(6, count($map->sheets()), 'MapGraph loads 6 sheets (A-E + M)');
checkEquals(51, count($map->places()), 'MapGraph loads all 51 places');

// Cross-sheet seam connectivity A<->B<->C<->D<->E
$a0233 = $map->neighbors('A0233');
checkEquals('B0201', $a0233['E']['hex'] ?? null, 'Seam A->B: A0233 E is B0201');
checkEquals('B0301', $a0233['NE']['hex'] ?? null, 'Seam A->B: A0233 NE is B0301');
checkEquals('B0101', $a0233['SE']['hex'] ?? null, 'Seam A->B: A0233 SE is B0101');
checkEquals('A0233', $map->neighbors('B0201')['W']['hex'] ?? null, 'Seam B->A: B0201 W is A0233');
checkEquals('A0233', $map->neighbors('B0301')['SW']['hex'] ?? null, 'Seam B->A: B0301 SW is A0233');

// Verify all 4 seams (A-B, B-C, C-D, D-E) are wired bidirectionally
foreach (['A' => 'B', 'B' => 'C', 'C' => 'D', 'D' => 'E'] as $w => $e) {
    $crossed = false;
    foreach ($map->allHexes() as $hid => $h) {
        if ($h['sheet'] !== $w) {
            continue;
        }
        foreach ($map->neighbors($hid) as $edge) {
            if (str_starts_with($edge['hex'], $e)) {
                $crossed = true;
                // Check reverse edge exists
                $revFound = false;
                foreach ($map->neighbors($edge['hex']) as $rev) {
                    if ($rev['hex'] === $hid) {
                        $revFound = true;
                        break;
                    }
                }
                check($revFound, "Bidirectional seam {$hid} <-> {$edge['hex']}");
                break 2;
            }
        }
    }
    check($crossed, "Seam {$w} <-> {$e} has cross-sheet adjacency");
}

// Exact cross-sheet distances (verified against data/tables/air-off-map-distances.json notes!)
checkEquals(0, $map->distance('C4807', 'C4807'), 'Distance self === 0');
checkEquals(1, $map->distance('A0233', 'B0201'), 'Distance across A-B seam === 1');
checkEquals(1, $map->distance('A0233', 'B0301'), 'Diagonal distance across A-B seam === 1');
checkEquals(21, $map->distance('B5925', 'C4807'), 'Distance Derna (B5925) to Tobruk (C4807) === 21');
checkEquals(16, $map->distance('C4807', 'C4321'), 'Distance Tobruk (C4807) to Bardia (C4321) === 16');
checkEquals(140, $map->distance('A2629', 'E3433'), 'Distance Agedabia (A2629) to E3433 === 140 (across A-B-C-D-E)');
checkEquals(MapGraph::DISCONNECTED_DISTANCE, $map->distance('M0802', 'A2629'), 'Malta to mainland distance === 9999');
check($map->distance('M0802', 'M0704') > 0 && $map->distance('M0802', 'M0704') < 10, 'Intra-Malta distance computes cleanly');

// Country classification (Libya / Egypt frontier on sheet C)
checkEquals('egypt', $map->hex('C4021')['country'] ?? null, 'Sollum C4021 is in Egypt');
checkEquals('libya', $map->hex('C4020')['country'] ?? null, 'Fort Capuzzo C4020 is in Libya');
checkEquals('libya', $map->hex('C4321')['country'] ?? null, 'Bardia C4321 is in Libya');
checkEquals('egypt', $map->hex('E1730')['country'] ?? null, 'Cairo E1730 is in Egypt');
checkEquals(null, $map->hex('M0802')['country'] ?? null, 'Malta M0802 has null country');

// Places & multi-hex place (Cairo)
$cairo = $map->place('cairo');
check($cairo !== null && count($cairo['hexes']) === 5, 'Cairo place resolves all 5 hexes');
check(in_array('cairo', $map->hex('E1730')['place_ids'] ?? [], true), 'E1730 lists cairo in place_ids');

// A* shortestPath across B->C seam (Derna B5925 -> Tobruk C4807)
$sp = $map->shortestPath(
    'B5925',
    'C4807',
    static fn(string $cur, string $nxt, array $edge, array $hex): ?float => $hex['terrain'] === 'sea' ? null : 1.0,
    100,
    1.0
);
check($sp !== null, 'A* finds land path from Derna (B5925) to Tobruk (C4807)');
if ($sp !== null) {
    checkEquals('B5925', $sp['path'][0], 'Path starts at B5925');
    checkEquals('C4807', $sp['path'][count($sp['path']) - 1], 'Path ends at C4807');
    check($sp['cost'] >= 21.0 && $sp['cost'] <= 35.0, 'Land path Derna->Tobruk cost is realistic (' . $sp['cost'] . ')');
}

$staticPayload = $map->exportStaticPayload();
checkEquals(7073, $staticPayload['meta']['hex_count'] ?? 0, 'exportStaticPayload reports 7,073 hexes');

// 5. OARegistry tests
$oa = $loader->oa();
$counts = $oa->counts();
checkEquals(1024, $counts['units'], 'OARegistry loads all 1,024 units');
checkEquals(88, $counts['formations'], 'OARegistry loads all 88 formations');
checkEquals(3, $counts['trucks'], 'OARegistry loads 3 truck classes');

$rtr6 = $oa->unit('unit:cw:6-rtr');
check($rtr6 !== null && $rtr6['nation'] === 'cw' && $rtr6['side'] === 'cw', 'OARegistry resolves 6th RTR');
checkEquals('weapon:cw:mark-vi-light', $rtr6['resolved_toe'][0]['weapon_id'] ?? null, '6th RTR TOE resolves Mark VI Light weapon');
$sub7 = $oa->subtreeUnits('unit:cw:7th-armored-div-hq');
check(count($sub7) >= 10, '7th Armoured Div HQ subtree expands subordinates (' . count($sub7) . ')');

check($oa->weapon('Grant', 'cw') !== null, 'OARegistry resolves CW Grant weapon');
check($oa->weapon('PzIIIH', 'de') !== null, 'OARegistry resolves DE PzIIIH weapon');
check($oa->weapon('M13/40', 'it') !== null, 'OARegistry resolves IT M13/40 weapon');
check($oa->aircraft('aircraft:cw:hurricane-mk-i') !== null, 'OARegistry resolves Hurricane Mk I');
check($oa->truck('medium') !== null, 'OARegistry resolves medium truck stats');

// 6. ScenarioLoader tests
$scenarios = $loader->listScenarios();
checkEquals(9, count($scenarios), 'ScenarioLoader lists all 9 scenarios');

foreach ($scenarios as $meta) {
    $loaded = $loader->scenario($meta['id']);
    check(isset($loaded['setup']['sides']['axis'], $loaded['setup']['sides']['cw']), "Scenario loads cleanly: {$meta['slug']}");
    check(
        ($loaded['setup']['sides']['axis']['deployed_unit_count'] ?? 0) > 0
        && ($loaded['setup']['sides']['cw']['deployed_unit_count'] ?? 0) > 0,
        "Scenario has deployed units for both sides: {$meta['slug']} (Axis="
            . ($loaded['setup']['sides']['axis']['deployed_unit_count'] ?? 0)
            . ', CW=' . ($loaded['setup']['sides']['cw']['deployed_unit_count'] ?? 0) . ')'
    );
}

$campaign = $loader->scenario('campaign-game');
checkEquals(
    ['scenario:grazianis-offensive', 'scenario:campaign-game'],
    $campaign['extends_chain'] ?? null,
    'campaign-game inherits grazianis-offensive'
);
checkEquals(1, $campaign['start']['game_turn'] ?? null, 'campaign-game starts turn 1');
checkEquals(111, $campaign['end']['game_turn'] ?? null, 'campaign-game ends turn 111');
checkEquals('points', $campaign['victory']['kind'] ?? null, 'campaign-game overrides victory kind to points');
checkEquals(2, $campaign['setup']['construction']['ports']['tobruk']['efficiency'] ?? null, 'campaign-game inherits Tobruk efficiency 2 (R-027)');
checkEquals('D3714', $campaign['setup']['construction']['railroad_ends'] ?? null, 'campaign-game inherits railroad_ends D3714');
check(count($campaign['setup']['sides']['cw']['reinforcements'] ?? []) > 50, 'campaign-game includes scheduled CW reinforcements');

$longRetreat = $loader->scenario('the-long-retreat');
$lastChance = $loader->scenario('the-last-chance');
checkEquals(
    $lastChance['setup']['sides']['axis']['deployed_unit_count'],
    $longRetreat['setup']['sides']['axis']['deployed_unit_count'],
    'the-long-retreat inherits axis deployments from the-last-chance'
);
check(
    str_contains(implode(' ', $longRetreat['setup']['sides']['axis']['special'] ?? []), 'Malta'),
    'the-long-retreat keeps its own axis special rules'
);

// 7. Rules & Rulings lookup
$r027 = $loader->lookupRule('R-027');
check(count($r027) === 1 && $r027[0]['id'] === 'R-027', 'lookupRule resolves R-027');

$e008 = $loader->lookupRule('E-008');
check(count($e008) === 1 && $e008[0]['id'] === 'E-008', 'lookupRule resolves E-008');

$c526 = $loader->lookupRule('52.6');
check(count($c526) > 0 && str_contains($c526[0]['file'], '30-water.md'), 'lookupRule resolves SPI case 52.6 to rules/logistics/30-water.md');

$pasta = $loader->lookupRule('pasta');
check(count($pasta) > 0, 'lookupRule resolves keyword "pasta"');

echo sprintf("DataLayerTest: %d passed, %d failed\n", $passed, $failed);
exit($failed === 0 ? 0 : 1);
