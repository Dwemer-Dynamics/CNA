<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/autoload.php';

use CNA\AI\CommanderProfiles as Profiles;
use CNA\AI\CommandStaff;
use CNA\AI\LlmClient;
use CNA\AI\OperationalPlanner;
use CNA\AI\TacticalDecisionMaker;
use CNA\Api\SettingsApi;
use CNA\App\CampaignStore;
use CNA\App\Config;
use CNA\App\Database;
use CNA\Data\DataLoader;
use CNA\Engine\CommandDispatcher;
use CNA\Engine\GameState;
use CNA\Engine\SequenceOfPlay as Phase;

$count = 0;
$check = static function (bool $ok, string $message) use (&$count): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$count;
};
$defaults = Profiles::historicalDefaults();
$roll = Profiles::randomizeAll(42);
$check(count(Profiles::archetypes()) === 8 && $roll === Profiles::randomizeAll(42)
    && $roll !== Profiles::randomizeAll(43), 'Preset catalog and isolated seeded rolls');
foreach (Config::SIDES as $side) {
    foreach (Config::STAFF_ROLES as $role) {
        $profile = $defaults[$side][$role];
        $check($profile == Profiles::profileFor(Config::defaults(), $side, $role)
            && $profile['standing_orders'] === '' && isset(Profiles::ARCHETYPES[$roll[$side][$role]['archetype']]), "$side $role");
    }
    $check($roll[$side]['logistics']['logistics_caution'] > $roll[$side]['frontline']['logistics_caution'], 'Role weighting');
}
foreach (['axis' => [19 => 'Graziani', 20 => 'Rommel'], 'cw' => [28 => 'Wavell', 29 => 'Auchinleck', 76 => 'Auchinleck', 77 => 'Montgomery']] as $side => $eras) {
    foreach ($eras as $turn => $name) {
        $check(str_contains(Profiles::promptPersonaBlock($side, 'cinc', $defaults[$side]['cinc'], $turn), $name), $name);
    }
}

$path = tempnam(sys_get_temp_dir(), 'cna-commanders-');
try {
    file_put_contents($path, "<?php return ['token'=>'local-test-token-123456'];");
    $api = new SettingsApi();
    $api->save(['commanders' => ['axis' => ['air' => [
        'archetype' => 'custom', 'aggression' => 999, 'friction' => -1, 'standing_orders' => "\0" . str_repeat('é', 320),
    ]]]], $path);
    $api->save(['llm' => ['commanders' => ['cw' => ['rear' => ['archetype' => 'gambler']]]]], $path);
    $settings = $api->get(Config::load($path), $path);
    $air = $settings['commanders']['axis']['air'];
    $check($settings['commanders'] === $settings['llm']['commanders'] && count($settings['commander_archetypes']) === 8
        && $settings['commanders']['cw']['rear']['aggression'] === 95, 'Both settings forms persist');
    $check($air['aggression'] === 100 && $air['friction'] === 0 && $air['standing_orders'] === str_repeat('é', 300), 'Sanitization');
} finally {
    unlink($path);
    if (is_file($path . '.lock')) {
        unlink($path . '.lock');
    }
}

$fence = str_repeat(chr(96), 3);
$check(LlmClient::extractJson($fence . 'json {"dispatch":"Advance"}' . $fence)['dispatch'] === 'Advance', 'Fences');
$partial = LlmClient::extractJson($fence . 'json {"objective":"Hold","dispatch":"Save \"fuel\" at C4807');
$check($partial === ['objective' => 'Hold', 'dispatch' => 'Save "fuel" at C4807'], 'Truncated dispatch');
$cutOff = LlmClient::extractJson('{"posture":"defensive","priority_hexes":["C4321","C4807"],"dispatch":"Hold, dig in","recommendations":["Send water, th');
$check($cutOff === ['posture' => 'defensive', 'priority_hexes' => ['C4321', 'C4807'], 'dispatch' => 'Hold, dig in'], 'Cut-off order keeps its complete fields');
$staff = new CommandStaff();
$prompt = new ReflectionMethod($staff, 'buildRolePrompt');
foreach (['logistics' => 'pasta', 'frontline' => 'Schwerpunkt', 'air' => 'CAP', 'rear' => 'minefields'] as $role => $term) {
    $system = $prompt->invoke($staff, 'axis', $role, [], 'test', null)[0]['content'];
    $check(str_contains($system, 'Never repeat') && str_contains($system, $term) && str_contains($system, 'friction'), $role);
}
$maker = new TacticalDecisionMaker();
$report = ['friendly' => ['ready_sp' => 12, 'active_units' => 10, 'mobile_armour' => true],
    'enemy_front_sp' => 10, 'open_desert_flank' => true];
$bold = ['commander_aggression' => 90, 'commander_logistics_caution' => 10];
$axis = $maker->decideOperationalAxis($report, $bold, 'axis', []);
$check($axis['baseline_id'] === 'flank_encircle' && count($axis['candidates']) === 4
    && str_contains(implode(' ', array_column($axis['candidates'], 'cues')), '0.85'), 'Quantitative candidates');
$check($maker->decideOperationalAxis($report, [], 'axis', [])['baseline_id'] === 'coastal_push', 'Aggression changes axis');
$check($maker->decideOperationalAxis($report, $bold, 'axis', ['C4807'])['baseline_id'] === 'fortress_storm', 'Siege threshold');
$report['friendly']['dehydrated_units'] = 2;
$check($maker->decideOperationalAxis($report, $bold, 'axis', ['C4807'])['baseline_id'] === 'consolidate_front', 'Crisis precedence');
$check($maker->decideAirFocus([], ['air_doctrine' => 'interdiction'], 'axis')['baseline_id'] === 'malta_or_interdiction', 'Air doctrine');
$check($maker->decideLogisticsFocus([], ['ration_policy' => 'water_and_pasta_first'], 'axis')['baseline_id'] === 'emergency_water_pasta', 'Rations');
$check($maker->decideInitiativeOrder([], ['commander_aggression' => 0], 'cw')['baseline_id'] === 'move_second', 'Initiative');

$data = new DataLoader(__DIR__ . '/../data', dirname(__DIR__));
$state = GameState::fromScenario($data, 'campaign-game', ['seed' => 42]);
$council = $staff->conveneStaff($state, $data, 'axis');
$order = $council['directives']['cinc']['directive'];
$check($order['min_attack_odds'] === 1.5 && $order['assault_doctrine'] === 'armored_flank', 'Mock directive');
foreach ($council['messages'] as $message) {
    $check(isset($message['structured']['commander_archetype']) && $message['structured']['operation_name'] === $order['operation_name'], 'Metadata');
}
$planner = new OperationalPlanner();
foreach (['trucks', 'heavy_armour', 'anti_tank_artillery', 'infantry'] as $focus) {
    $copy = GameState::fromArray($state->toArray());
    $copy->setTurn(85);
    $copy->setPhase(Phase::OP_ORGANISATION);
    $order['production_focus'] = $focus;
    $result = $planner->executePhase($copy, $data, new CommandDispatcher(), ['axis' => $order], ['end_phase' => false]);
    $orders = $copy->logistics()['production']['axis']['turn_orders'][85] ?? [];
    $check($result['illegal_attempts'] === 0 && $orders && !isset($orders['m-11-39']), $focus . json_encode($result['errors']));
}

foreach ([Phase::OP_AIR_ALLOCATION, Phase::OP_TRUCK_CONVOY, Phase::OP_MOVEMENT_COMBAT_FIRST] as $phase) {
    $copy = GameState::fromArray($state->toArray());
    $copy->setPhase($phase);
    $copy->setActiveSide($phase === Phase::OP_MOVEMENT_COMBAT_FIRST ? 'axis' : null);
    $result = $planner->executePhase($copy, $data, new CommandDispatcher(), ['axis' => $order], ['end_phase' => false]);
    $check($result['illegal_attempts'] === 0 && $result['decisions'] !== [], $phase . json_encode($result['errors']));
}

// A session-local table avoids touching existing campaigns or requiring a persistent test schema.
$config = Config::defaults();
$config['database']['name'] = 'postgres';
$db = Database::connect($config);
Database::query($db, 'CREATE TEMP TABLE cna_ai_memory (id bigserial, campaign_id text, seq bigint, side text,
    role text, turn int, opstage int, kind text, sector_hex text, importance int, summary text,
    tags jsonb, metadata_json jsonb, created_at timestamptz default now())');
$store = new CampaignStore($db);
$note = ['side' => 'cw', 'summary' => 'Water convoy reached the Tobruk forward dump'];
$first = $store->addAiMemory('a', $note);
$note['summary'] .= '.';
$second = $store->addAiMemory('a', $note + ['turn' => 9, 'opstage' => 2, 'importance' => 90]);
$check($first['id'] === $second['id'] && $second['turn'] === 9 && $second['opstage'] === 2 && $second['importance'] === 90, 'Deduplication');
$check($store->addAiMemory('b', $note)['id'] !== $first['id']
    && $store->addAiMemory('a', ['side' => 'axis'] + $note)['id'] !== $first['id'], 'Memory isolation');
echo "CommanderPersonalitiesTest: $count checks passed, 0 illegal commands.\n";
