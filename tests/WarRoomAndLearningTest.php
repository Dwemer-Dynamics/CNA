<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/autoload.php';

use CNA\AI\CommanderProfiles;
use CNA\AI\SimulationRunner;
use CNA\Api\AiApi;
use CNA\Api\CampaignApi;
use CNA\Api\ReplayApi;
use CNA\App\CampaignStore;
use CNA\App\Config;
use CNA\App\Database;
use CNA\Data\DataLoader;
use CNA\Engine\GameState;
use CNA\Engine\SequenceOfPlay;

$checks = 0;
$check = static function (bool $ok, string $name) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($name);
    }
    ++$checks;
};
$root = dirname(__DIR__);
$data = new DataLoader("$root/data", $root);
$config = Config::defaults();
$config['database']['name'] = 'postgres';
$config['llm']['mode'] = 'mock';
$config['llm']['decision']['enabled'] = false;
$db = Database::connect($config);
$schema = 'war_room_' . bin2hex(random_bytes(8));
Database::query($db, "CREATE SCHEMA $schema");
try {
    Database::query($db, "SET search_path TO $schema");
    foreach ([...Database::SCHEMA_MIGRATIONS, Database::SCHEMA_VERSION] as $version) {
        Database::query($db, file_get_contents("$root/sql/$version.sql"));
    }
    Database::query($db, 'LISTEN cna_campaign_wake');
    $store = new CampaignStore($db);
    $campaigns = new CampaignApi($store, $data, $config);
    $ai = new AiApi($store, $data, $config);
    $replay = new ReplayApi($store, $data);
    $created = $campaigns->create(['name' => 'War room', 'seed' => 42, 'mode' => 'player', 'human_side' => 'cw',
        'human_roles' => ['cinc'], 'randomize_commanders' => true]);
    $id = $created['campaign']['id'];
    $campaign = $store->getCampaign($id);
    $check($campaign['commander_roster'] == CommanderProfiles::randomizeAll(42), 'Seeded campaign roster');
    $check(!isset($created['campaign']['commander_roster']['axis']), 'Player roster');
    $reply = $ai->staffDirective($id, ['issue_order' => true, 'message' => 'Push Tobruk, flank Bardia. Water first, CAS.']);
    $order = $reply['applied_directive'];
    $check($order['schwerpunkt_hex'] === 'C4807' && $order['priority_hexes'] === ['C4807','C4321']
        && $order['supply_priority'] === 'water' && $order['assault_doctrine'] === 'armored_flank'
        && $order['air_priority'] === 'tactical' && count($reply['staff_reactions']) === 2, 'Order and reactions');
    $wake = false;
    while ($message = pg_get_notify($db, PGSQL_ASSOC)) {
        $wake = $wake || str_contains($message['payload'], 'human_cinc_directive');
    }
    $check($wake, 'Worker notification');
    $state = GameState::fromArray($store->getCampaign($id)['state']);
    $check($state->toArray()['ai_directives']['cw'] == $order, 'Persisted order');
    $advice = $ai->staffDirective($id, ['issue_order' => false, 'message' => 'Hold Bardia?']);
    $check($advice['applied_directive'] === null && !$advice['directive']['active']
        && $store->getCampaign($id)['state']['ai_directives']['cw'] == $order, 'Advisory message leaves order intact');
    $runner = new SimulationRunner($data, $store, $config);
    $rounds = [];
    $runner->staff()->conveneStaff($state, $data, 'cw', councilContext: [
        'progress' => static function ($progress) use (&$rounds, $store, $id): void {
            $store->setCouncilProgress($id, $progress);
            $rounds[] = $store->getCampaign($id, false)['council_progress']['round'];
        },
    ]);
    $check($rounds === [1, 2, 3, 0], 'Live rounds');
    $runner->consultStaff($state, 'cw', $id);
    $check($runner->staff()->llm()->commanderProfile('cw', 'cinc') == $campaign['commander_roster']['cw']['cinc'], 'Roster used');
    $check($state->toArray()['ai_directives']['cw']['human_intent'] === $order['human_intent'], 'Binding order survives council');
    $arr = $state->toArray();
    $arr['ai_directives']['axis'] = ['schwerpunkt_hex' => 'A4827', 'operation_name' => 'Hidden'];
    $arr['staff_predictions']['cw']['offensive'] = true;
    $arr['staff_predictions']['cw']['support'] = true;
    $arr['staff_predictions']['cw']['warning'] = true;
    $arr['staff_predictions']['cw']['fuel'] = 0;
    foreach ($arr['units'] as &$unit) {
        if ($unit['side'] === 'cw' && !empty($unit['motorized']) && !empty($unit['hex']) && $unit['status'] === 'active') {
            $unit['supplies']['fuel'] = 0;
        }
    }
    unset($unit);
    $events = [];
    foreach (['axis','cw'] as $army) {
        $base = ['turn' => 1, 'opstage' => 1, 'phase' => $state->phase(), 'actor' => $army, 'summary' => 'Engagement at C4807'];
        $events[] = $base + ['category' => 'combat', 'cause' => 'unit_eliminated', 'payload' => ['hex' => 'C4807']];
        $events[] = $base + ['category' => 'logistics', 'cause' => 'convoy_move', 'prev' => ['hex' => 'D3714'], 'next' => ['hex' => 'C4021']];
        $events[] = $base + ['category' => 'air', 'cause' => 'assign_air_mission', 'payload' => ['from_hex' => 'C4807'],
            'next' => ['target_hex' => 'C4321', 'mission_id' => 'cas']];
        $events[] = $base + ['category' => 'ai', 'cause' => 'operation'];
    }
    $events[] = ['turn' => 1, 'opstage' => 1, 'phase' => $state->phase(), 'actor' => 'cw', 'category' => 'air',
        'cause' => 'air_bombardment', 'next' => ['result' => 2], 'summary' => 'Air bombardment at C4807'];
    $store->saveCampaignState($id, $arr, $events, ['kind' => 'manual', 'label' => 'Battle']);
    $live = $campaigns->state($id, 'spectator');
    $snap = $replay->snapshot($id, $live['campaign']['seq'], 'axis');
    foreach ([$live, $snap] as $view) {
        $check(!isset($view['state']['ai_directives']['axis']), 'Hidden enemy order');
        foreach ($view['war_room_overlays'] as $layer => $rows) {
            $check(array_column($rows, 'side') === ['cw'], "Visible $layer");
        }
    }
    $pins = $replay->timeline($id)['turning_points'];
    $check(count($pins) >= 2 && array_unique(array_column($pins, 'side')) === ['cw'], 'Filtered pins');
    $state = GameState::fromArray($arr);
    $state->setOpstage(3);
    $state->setPhase(SequenceOfPlay::OP_VICTORY_CHECK);
    $runner->stepPhase($state, $id, ['force_ai' => true]);
    $store->updateAiCredibility($id, 'axis', 'rear', 100, true, 'Test');
    $store->recordSectorThreat($id, 'axis', 'A4827', 10, 1, 0, 1, 'Hidden');
    $learning = $ai->learning($id, 'axis');
    $check(count($learning['credibility']) === 5 && $learning['side'] === 'cw'
        && array_keys($learning['campaign_phases']) === ['cw'], 'Learning side clamp');
    $scores = array_column($learning['credibility'], 'score', 'role');
    $check($scores['frontline'] === 56.0 && $scores['air'] === 54.0 && $scores['rear'] === 53.0, 'Turn outcome scoring');
    $check($scores['logistics'] === 56.0, 'Supply warning confirmed');
    $check(array_column($store->getAiCredibility($id, 'axis'), 'score', 'role')['rear'] === 95.0, 'Clamp high score');
    $store->updateAiCredibility($id, 'axis', 'rear', -100, false, 'Test miss');
    $check(array_column($store->getAiCredibility($id, 'axis'), 'score', 'role')['rear'] === 10.0, 'Clamp low score');
    $check(array_column($learning['sector_threats'], 'hex') === ['C4807']
        && $learning['sector_threats'][0]['threat_score'] < 10, 'Threat visibility and decay');
    $fork = $store->branchCurrent($id, 'Fork');
    $check($fork['commander_roster'] == $campaign['commander_roster']
        && array_column($store->getAiCredibility($fork['id']), 'score') === array_column($store->getAiCredibility($id), 'score')
        && count($store->getSectorThreats($fork['id'])) === 2, 'Fork snapshots roster and learning');

    $state = GameState::fromScenario($data, 'campaign-game', ['seed' => 42]);
    $old = [];
    unset($order['human_issued'], $order['human_intent'], $order['order_id'], $order['posture']);
    foreach ([25 => 'stockpile', 26 => 'breakthrough', 27 => 'exploit', 29 => 'consolidate_port'] as $turn => $expected) {
        $state->setTurn($turn);
        if ($turn === 27) {
            $arr = $state->toArray();
            $arr['logistics']['ports']['bardia']['side'] = 'cw';
            $state = GameState::fromArray($arr);
        }
        $old = SimulationRunner::campaignOrder($state, 'cw', $old, $order, []);
        $check($old['campaign_phase'] === $expected, $expected);
    }
    foreach (['offensive' => 'breakthrough', 'defensive' => 'stockpile', 'withdraw' => 'stockpile'] as $posture => $expected) {
        $old = SimulationRunner::campaignOrder($state, 'cw', $old, compact('posture') + $order, []);
        $check($old['posture'] === $posture && $old['campaign_phase'] === $expected, "Commander orders $posture");
    }
    $arr = $state->toArray();
    $arr['units'] = [];
    foreach ($state->units() as $uid => $u) {
        if ($u['side'] === 'cw' && $u['unit_type'] === 'infantry' && $state->isCombatUnit($u)) {
            $arr['units'][$uid] = ['hex' => 'C4321', 'parent_id' => null, 'status' => 'active'] + $u;
            if (count($arr['units']) === 2) {
                break;
            }
        }
    }
    $state = GameState::fromArray($arr);
    $state->setPhase(SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST);
    $state->setActiveSide('cw');
    $res = $runner->planner()->executePhase($state, $data, $runner->dispatcher(), ['cw' => $order], ['end_phase' => false]);
    $check(count($state->unitsInHex('C4321','cw')) === 2 && $res['illegal_attempts'] === 0, 'Garrison held legally');
    echo "$checks checks passed\n";
} finally {
    Database::query($db, "DROP SCHEMA $schema CASCADE");
}
