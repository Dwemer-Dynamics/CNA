<?php
declare(strict_types=1);

require_once __DIR__ . '/../lib/autoload.php';

use CNA\AI\OperationalPlanner;
use CNA\Data\DataLoader;
use CNA\Engine\CommandDispatcher;
use CNA\Engine\GameState;
use CNA\Engine\SequenceOfPlay as Phase;

$data = new DataLoader(__DIR__ . '/../data', dirname(__DIR__));
$planner = new OperationalPlanner();
$dispatcher = new CommandDispatcher();
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};

// Keep the campaign's real port data, map, unit profiles and seeded dice.
$base = GameState::fromScenario($data, 'campaign-game', ['seed' => 42, 'campaign_id' => 'chrome'])->toArray();
$profiles = [];
foreach ($base['units'] as $u) {
    $profiles[$u['side']][$u['unit_type']] ??= $u;
}
$base['units'] = [];
$base['logistics']['dumps'] = $base['logistics']['convoys'] = [];
$base['turn'] = 12;
$base['opstage'] = 1;
$unit = static function (string $id, string $type, string $hex, string $side = 'cw') use ($profiles): array {
    return array_replace($profiles[$side][$type], [
        'id' => $id, 'name' => $id, 'hex' => $hex, 'status' => 'active', 'parent_id' => null,
        'cpa_base' => 12, 'cpa_used' => 0, 'cohesion' => 0, 'off_map_box' => null,
        'supplies' => ['water' => 30, 'stores' => 30, 'ammo' => 30, 'fuel' => 40],
        'toe' => [['weapon' => $type, 'current' => 6, 'max' => 6]], 'strength_points' => 6,
    ]);
};
$play = static function (GameState $state, string $side, string $phase = Phase::OP_ORGANISATION,
    string $posture = 'defensive') use ($planner, $dispatcher, $data, $check): array {
    $state->setPhase($phase);
    $state->setActiveSide($side);
    $result = $planner->executePhase($state, $data, $dispatcher,
        [$side => ['posture' => $posture, 'priority_hexes' => ['C4807']]],
        ['end_phase' => false, 'skip_sides' => [GameState::enemySide($side)]]);
    $check($result['illegal_attempts'] === 0, implode(', ', $result['errors']));
    return $result['commands'];
};

foreach (['tobruk', 'benghazi'] as $to) {
    $a = $base;
    foreach (['tobruk', 'bardia', 'derna', 'benghazi', 'sollum'] as $id) {
        if ($id !== $to) {
            $a['logistics']['ports'][$id]['efficiency'] = 0;
        }
    }
    $state = GameState::fromArray($a);
    $cmds = $play($state, 'axis', Phase::OP_TRUCK_CONVOY);
    $ships = array_values(array_filter($cmds, static fn ($c) => $c['type'] === 'coastal_ship_move'));
    $ids = array_column($ships, 'ship_id');
    $check(count($ids) >= 2 && $ids === array_unique($ids), 'Distinct ships');
    foreach ($ships as $ship) {
        $check($ship['from_port'] === 'tripoli' && $ship['to_port'] === $to, 'Open port only');
        $check($state->logistics()['dumps']['port:' . $to][$ship['supply_type']] > 0, 'Cargo landed');
    }
}

$a = $base;
$a['weather']['condition'] = 'hot';
$a['units']['harbour'] = $unit('harbour', 'engineer', 'C4807', 'axis');
$a['units']['dry'] = $unit('dry', 'engineer', 'C4607', 'axis');
$a['units']['dry']['supplies']['water'] = 0;
$a['units']['mine'] = $unit('mine', 'engineer', 'C4508', 'axis');
$a['units']['spare'] = $unit('spare', 'engineer', 'C4608', 'axis');
$state = GameState::fromArray($a);
$play($state, 'axis');
$check($state->logistics()['ports']['tobruk']['blockship_penalty'] === $a['logistics']['ports']['tobruk']['blockship_penalty'] - 1, 'Harbour cleared');
$projects = array_values($state->markers()['construction']);
$check(count($projects) === 1 && $projects[0]['item'] === 'real-minefield' && $projects[0]['unit_id'] === 'mine', 'One supplied engineer starts mines');
$check($state->unit('mine')['supplies']['water'] === 30.0 - $data->table('construction', true)['hot_weather_extra_water'], 'Hot weather water spent');

$a = $base;
$a['units']['rear'] = $unit('rear', 'infantry', 'C4507', 'axis');
$state = GameState::fromArray($a);
$types = array_column($play($state, 'axis', Phase::OP_MOVEMENT_COMBAT_FIRST, 'withdraw'), 'type');
$check(in_array('poison_well', $types, true) && in_array('move_unit', $types, true)
    && array_search('poison_well', $types) < array_search('move_unit', $types), 'Poison before withdrawing');
$a['logistics']['wells']['C4507'] = ['status' => 'poisoned'];
$a['units']['rear']['cpa_used'] = 8;
foreach (['first', 'second'] as $id) {
    $a['units'][$id] = $unit($id, 'infantry', 'C4507', 'axis');
}
$state = GameState::fromArray($a);
$cmds = $play($state, 'axis');
$check(count(array_filter($cmds, static fn ($c) => $c['type'] === 'sweeten_well')) === 1, 'One sweetening attempt');
$check($state->logistics()['wells']['C4507']['sweeten_unit'] === 'first', 'Insufficient CPA skipped');

foreach (['cw', 'axis'] as $side) {
    $state = GameState::fromArray($base);
    foreach ([1, 5, 9, 12, 38, 53, 74, 75, 81, 82, 87, 107] as $turn) {
        $state->setTurn($turn);
        $play($state, $side);
        $orders = $state->logistics()['production'][$side]['turn_orders'][$turn] ?? [];
        $check(count($orders) <= 3 && !isset($orders['m-11-39']), 'Order count and E-014');
        if ($turn >= 12) {
            $check($orders !== [], "Missing $side production on $turn");
        }
        if ($turn === 12) {
            $check(!in_array('plan_production', array_column($play($state, $side), 'type'), true), 'No duplicate orders');
        }
    }
}
$a = $base;
$a['logistics']['production']['cw']['turn_orders'][9]['2-pounder'] = 5;
$a['logistics']['production']['cw']['lifetime_used']['25-pounder'] = 249;
$state = GameState::fromArray($a);
$play($state, 'cw');
$orders = $state->logistics()['production']['cw']['turn_orders'][12];
$check($orders['25-pounder'] === 1 && !isset($orders['2-pounder']) && !isset($orders['6-pounder']), 'Lifetime, month and start turn');
$a['turn'] = 85;
$a['logistics']['production']['axis']['turn_orders'][84]['pziv-f2-special'] = 1;
$state = GameState::fromArray($a);
$play($state, 'axis');
$orders = $state->logistics()['production']['axis']['turn_orders'][85];
$check(!isset($orders['pziv-f2-special']) && isset($orders['pziii-j-special']), 'Fortnight cap');

$a = $base;
$a['opstage'] = 2;
$classes = ['tank' => 'matilda', 'artillery' => '25-pounder', 'anti-tank' => '2-pounder', 'recce' => 'armoured-recce', 'infantry' => 'infantry'];
foreach ($classes as $type => $pool) {
    $a['units'][$type] = $unit($type, $type, 'C4508');
    $a['units'][$type]['toe'][0]['max'] = 8;
    $a['logistics']['production']['cw']['pools'][$pool] = 1;
}
$a['units']['commando'] = array_replace($a['units']['infantry'], ['id' => 'commando', 'name' => 'Commando']);
$state = GameState::fromArray($a);
$cmds = $play($state, 'cw');
$check(!in_array('plan_production', array_column($cmds, 'type'), true), 'No orders after stage one');
$check($state->unitStrength('commando') === 6, 'Cannot afford specialist conversion');
foreach ($classes as $type => $pool) {
    $check($state->unitStrength($type) === 7 && $state->logistics()['production']['cw']['pools'][$pool] === 0, "Absorb $pool");
}

$a = $base;
$a['units']['guard'] = $unit('guard', 'infantry', 'C4807', 'axis');
foreach (['tank', 'infantry'] as $type) {
    $a['units'][$type] = $unit($type, $type, 'C4608');
}
$state = GameState::fromArray($a);
$play($state, 'cw', Phase::OP_MOVEMENT_COMBAT_FIRST, 'offensive');
$check(in_array($state->unit('tank')['hex'], ['C4806', 'C4805', 'C4804', 'C4904'], true), 'Armour cuts the western road');
$check(in_array($state->unit('infantry')['hex'], ['C4707', 'C4708'], true), 'Infantry presses the southern perimeter');

echo "GrandmasterChromeTest: $checks assertions passed, 0 illegal commands.\n";
