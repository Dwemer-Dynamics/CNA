<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/lib/autoload.php';

use CNA\AI\SimulationRunner;
use CNA\Api\CampaignApi;
use CNA\Api\CommandApi;
use CNA\App\CampaignStore;
use CNA\App\Config;
use CNA\App\Database;
use CNA\Data\DataLoader;
use CNA\Engine\GameState;
use CNA\Engine\SequenceOfPlay as Phase;

$root = dirname(__DIR__);
$data = new DataLoader("$root/data", $root);
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
    ++$checks;
};

// The other Italian HQs deliberately use ^E to denote engineering capability.
$italian = file_get_contents("$root/data/oa/it.json");
json_decode($italian, true, flags: JSON_THROW_ON_ERROR);
foreach (['1st', '2nd'] as $ordinal) {
    $check(str_contains($italian, "\"$ordinal Libyan Infantry HQ\""), "$ordinal Libyan HQ name");
}
foreach (glob("$root/data/oa/*.json") as $path) {
    $check(!str_contains(file_get_contents($path), '\u0005'), "Control character in $path");
}
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/data")) as $file) {
    if ($file->getExtension() === 'json') {
        $check(!preg_match('/"\s*\);\s*morale training/i', file_get_contents($file->getPathname())), "Broken excerpt in $file");
    }
}

$config = Config::defaults();
$config['database']['name'] = 'postgres';
$config['llm']['mode'] = 'mock';
$config['llm']['decision']['enabled'] = false;
$db = Database::connect($config);
$schema = 'player_parity_' . bin2hex(random_bytes(8));
Database::query($db, "CREATE SCHEMA $schema");
try {
    Database::query($db, "SET search_path TO $schema");
    foreach ([...Database::SCHEMA_MIGRATIONS, Database::SCHEMA_VERSION] as $version) {
        Database::query($db, file_get_contents("$root/sql/$version.sql"));
    }
    $store = new CampaignStore($db);
    $campaigns = new CampaignApi($store, $data, $config);
    $api = new CommandApi($data, $store);
    $runner = new SimulationRunner($data, $store, $config);
    $created = $campaigns->create(['name' => 'Player parity', 'mode' => 'player', 'human_side' => 'cw',
        'human_roles' => ['cinc', 'air', 'rear', 'frontline', 'logistics'], 'seed' => 42]);
    $id = $created['campaign']['id'];
    $read = static fn() => $store->getCampaign($id)['state'];
    $submit = static function (string $type, array $fields = [], ?string $error = null) use ($api, $id, $check): void {
        $result = $api->submit($id, ['type' => $type] + $fields);
        $check($error === null ? ($result['accepted'] && empty($result['error']))
            : (!$result['accepted'] && str_contains($result['error'], $error)),
            "$type expected " . ($error ?? 'acceptance') . ', got ' . ($result['error'] ?? 'acceptance'));
    };

    // Seed a known initiative winner and adjacent forces, then use the API for phase transitions.
    $s = $read();
    $s['turn'] = 10;
    $s['opstage'] = 1;
    $s['phase'] = Phase::OP_INITIATIVE;
    $s['active_side'] = null;
    $s['initiative'] = ['stage_tag' => '10:1', 'winner' => 'cw', 'first_side' => 'cw'];
    $s['units'] = [];
    foreach (['march' => 'D3615', 'guns' => 'D3714', 'assault' => 'D3714', 'enemy' => 'D3715',
              'troops' => 'E3613', 'lost' => 'E3613'] as $uid => $hex) {
        $gun = $uid === 'guns';
        $s['units'][$uid] = [
            'id' => $uid, 'name' => $uid, 'abbreviation' => $uid, 'hex' => $hex,
            'side' => $uid === 'enemy' ? 'axis' : 'cw', 'nation' => $uid === 'enemy' ? 'it' : 'cw',
            'unit_class' => $gun ? 'gun' : 'infantry', 'unit_type' => $gun ? 'artillery' : 'infantry',
            'motorized' => false, 'echelon' => 'battalion', 'status' => $uid === 'lost' ? 'eliminated' : 'active',
            'strength_points' => 6, 'cpa_base' => 20, 'cpa_used' => 0, 'cohesion' => 0,
            'toe' => [['weapon' => $gun ? '25-pdr' : 'Infantry', 'max' => 6, 'current' => 6]],
            'ratings' => ['barrage' => $gun ? 10 : 0, 'close_assault_offence' => 2, 'close_assault_defence' => 2],
            'supplies' => ['fuel' => 30, 'water' => 30, 'ammo' => 30, 'stores' => 60],
            'spotted_by' => ['axis' => true, 'cw' => true],
        ];
    }
    $s['air']['facilities']['af'] = ['id' => 'af', 'side' => 'cw', 'hex' => 'D3714',
        'kind' => 'airfield', 'max_capacity' => 6, 'area' => 'on_map', 'damage' => 0, 'sgsus' => 3];
    $s['air']['squadrons']['sq'] = ['id' => 'sq', 'name' => '73 Sqn', 'side' => 'cw', 'nation' => 'cw',
        'facility_id' => 'af', 'aircraft_type' => 'aircraft:cw:hurricane-mk-i', 'ready' => 10,
        'damaged' => 0, 'refitting' => 0, 'not_ready' => 0, 'pilots' => 10];
    foreach (['origin' => 'E3613', 'destination' => 'C4807'] as $port => $hex) {
        $s['logistics']['ports'][$port] = ['place_id' => $port, 'hex' => $hex, 'side' => 'cw',
            'sp_out' => 3, 'sp_in' => 3, 'efficiency' => 3, 'max_level' => 3];
    }
    foreach (['src' => 50, 'dst' => 0] as $dump => $fuel) {
        $s['logistics']['dumps'][$dump] = ['id' => $dump, 'hex' => 'D3714', 'side' => 'cw',
            'type' => 'real', 'constructed' => true, 'fuel' => $fuel, 'water' => 0, 'ammo' => 0, 'stores' => 0];
    }
    $store->saveCampaignState($id, $s);
    $submit('declare_initiative', ['first_side' => 'cw']);
    $submit('end_phase');
    $submit('assign_air_mission', ['squadron_id' => 'sq', 'mission_id' => 'cap', 'target_hex' => 'C4321', 'planes' => 8]);
    $submit('end_phase');
    $submit('plan_production', ['orders' => ['armoured-recce' => 2]]);
    $submit('plan_production', ['orders' => ['armoured-recce' => 1]], 'cap');
    $existing = $read()['logistics']['convoys'];
    $submit('create_convoy', ['hex' => 'D3714', 'medium' => 10]);
    $convoy = array_key_first(array_diff_key($read()['logistics']['convoys'], $existing));
    $submit('end_phase');
    $fleet = $read();
    $bombard = ['mode' => 'bombard', 'ships' => ['valiant'], 'target_hex' => 'C4321'];
    foreach (['air', 'rear', 'logistics', 'cinc'] as $role) {
        $single = $fleet;
        $single['human_roles'] = [$role];
        $store->saveCampaignState($id, $single);
        $owner = $runner->checkHumanOwnership(GameState::fromArray($read()));
        $check($owner['is_human'] === ($role !== 'air') && $owner['role'] === ($role === 'air' ? null : $role), "Fleet prompt $role");
        if ($role === 'air') {
            try {
                $api->submit($id, ['type' => 'cw_fleet_action'] + $bombard);
                throw new RuntimeException('Air accepted fleet order');
            } catch (InvalidArgumentException $e) {
                $check(str_contains($e->getMessage(), 'do not authorize'), 'Fleet authorization');
            }
        } else {
            $submit('cw_fleet_action', $bombard);
        }
    }
    $store->saveCampaignState($id, $fleet);
    $transport = ['mode' => 'transport', 'from_port' => 'origin', 'to_port' => 'destination'];
    $submit('cw_fleet_action', $transport + ['unit_id' => 'march'], 'embarkation');
    $submit('cw_fleet_action', $transport + ['unit_ids' => ['troops', 'lost']], 'embarkation');
    $submit('cw_fleet_action', $transport + ['unit_id' => 'troops']);
    $check($read()['units']['troops']['hex'] === 'C4807', 'Sea transport arrival');
    $submit('end_phase');
    $submit('end_phase'); // Reserve designation
    $submit('move_unit', ['unit_id' => 'march', 'to_hex' => 'D3516']);
    $submit('attack_barrage', ['unit_id' => 'guns', 'target_hex' => 'D3715', 'target_unit_id' => 'enemy']);
    $submit('attack_close_assault', ['unit_id' => 'assault', 'target_hex' => 'D3715']);
    $submit('end_phase');
    $submit('end_phase'); // Second mover
    $submit('convoy_transfer', ['convoy_id' => $convoy, 'from_dump_id' => 'src', 'to_dump_id' => 'dst', 'cargo' => ['fuel' => 4]]);
    $submit('convoy_transfer', ['convoy_id' => $convoy, 'source_dump_id' => 'src', 'target_dump_id' => 'dst',
        'load_cargo' => ['fuel' => 3], 'unload_cargo' => ['fuel' => 3]]);
    $log = $read()['logistics'];
    $check($log['dumps']['src']['fuel'] == 43 && $log['dumps']['dst']['fuel'] == 7
        && $log['convoys'][$convoy]['cargo']['fuel'] == 0, 'Convoy cargo conservation');
    $submit('end_phase');
    $s = $read();
    $s['units']['enemy']['status'] = 'withdrawn';
    $s['logistics']['railroad']['damaged_hexes'] = ['D3715'];
    $store->saveCampaignState($id, $s);
    $rail = ['from_hex' => 'D3714', 'to_hex' => 'D3615', 'supply_type' => 'fuel', 'points' => 3];
    $submit('rail_transfer', $rail, 'broken');
    $s['logistics']['railroad']['damaged_hexes'] = [];
    $store->saveCampaignState($id, $s);
    $submit('rail_transport', $rail);
    $check($read()['logistics']['dumps']['rail:cw:D3615']['fuel'] == 3, 'Rail delivery');
    $s = $read();
    $s['phase'] = Phase::OP_ORGANISATION;
    $s['human_side'] = 'axis';
    $s['active_side'] = null;
    $store->saveCampaignState($id, $s);
    $submit('plan_production', ['orders' => ['m-11-39' => 1]], 'E-014');
    echo "$checks checks passed\n";
} finally {
    Database::query($db, "DROP SCHEMA $schema CASCADE");
}
