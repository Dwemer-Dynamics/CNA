<?php

declare(strict_types=1);

/**
 * Records a short real engine run for the offline demonstration (src/api/demo-run.json).
 *
 * Both sides follow a simple script: close with the enemy, then attack. Nothing here calls an AI model.
 * Run from the repository root: php ui-src/tools/build-demo.php
 */

use CNA\Data\DataLoader;
use CNA\Data\ScenarioLoader;
use CNA\Engine\AirEngine;
use CNA\Engine\CombatEngine;
use CNA\Engine\CommandDispatcher;
use CNA\Engine\FogOfWar;
use CNA\Engine\GameState;
use CNA\Engine\MovementEngine;

$root = dirname(__DIR__, 2);
require $root . '/lib/autoload.php';

const SCENARIO = 'scenario:operation-crusader';
const PHASES_TO_RECORD = 57;
const MOVES_PER_PHASE = 22;
const ATTACKS_PER_PHASE = 5;
const LEGAL_UNITS = 30;

$data = new DataLoader($root . '/data');
$map = $data->mapGraph();
$dispatcher = new CommandDispatcher();
$movement = new MovementEngine();
$combat = new CombatEngine();
$state = GameState::fromScenario($data, SCENARIO, ['campaign_id' => 'demo:crusader', 'seed' => 19411118]);
(new AirEngine())->processAirReinforcements($state, $data);

/** Lists [path, value] for each changed leaf or list, and [path] for each removed key. */
function changes(mixed $old, mixed $new, array $path = []): array
{
    if ($old === $new) {
        return [];
    }
    $isMap = static fn (mixed $v): bool => is_array($v) && $v !== [] && !array_is_list($v);
    if (!$isMap($old) || !$isMap($new)) {
        return [[$path, $new]];
    }
    $out = [];
    foreach ($new as $key => $value) {
        $child = [...$path, (string) $key];
        array_push($out, ...(array_key_exists($key, $old) ? changes($old[$key], $value, $child) : [[$child, $value]]));
    }
    foreach (array_diff_key($old, $new) as $key => $_) {
        $out[] = [[...$path, (string) $key]];
    }
    return $out;
}

$events = $state->drainEvents();
$issue = static function (array $command) use (&$events, $state, $data, $dispatcher): bool {
    try {
        $result = $dispatcher->dispatch($state, $data, $command);
    } catch (InvalidArgumentException) {
        return false;
    }
    array_push($events, ...$result['events']);
    return $result['ok'];
};

/** Closes the active side's nearest units with the enemy, then attacks from the best-placed hexes. */
$fight = static function (string $side) use ($state, $data, $map, $movement, $combat, $issue): void {
    $on = static fn (array $u): bool => !empty($u['hex']) && $u['hex'][0] !== 'M' && $state->isCombatUnit($u) && $u['status'] === 'active';
    $enemyHexes = array_unique(array_column(array_filter($state->units(), static fn (array $u): bool => $u['side'] !== $side && $on($u)), 'hex'));
    $nearest = static fn (string $hex): int => min([999, ...array_map(static fn (string $e): int => $map->distance($hex, $e), $enemyHexes)]);
    $queue = [];
    foreach ($state->units() as $id => $u) {
        if ($u['side'] === $side && $on($u) && $u['motorized'] && ($gap = $nearest($u['hex'])) >= 2 && $gap <= 22) {
            $queue[$id] = $gap;
        }
    }
    asort($queue);
    foreach (array_slice(array_keys($queue), 0, MOVES_PER_PHASE) as $id) {
        $best = null;
        foreach ($movement->legalMoves($state, $map, $data, $id) as $move) {
            $gap = $nearest($move['hex']);
            if ($move['excess_cp'] === 0 && $gap >= 1 && ($best === null || $gap < $best[0])) {
                $best = [$gap, $move['path']];
            }
        }
        if ($best !== null && $best[0] < $queue[$id]) {
            $issue(['type' => 'move_unit', 'unit_id' => $id, 'path' => $best[1]]);
        }
    }
    $attacks = 0;
    foreach ($state->units() as $id => $u) {
        if ($attacks >= ATTACKS_PER_PHASE || $u['side'] !== $side || !$on($u)) {
            continue;
        }
        $targets = $combat->legalTargets($state, $map, $data, $id);
        foreach (['barrage' => 'attack_barrage', 'anti_armour' => 'attack_anti_armor', 'close_assault' => 'attack_close_assault'] as $kind => $type) {
            $target = $targets[$kind][0]['hex'] ?? null;
            if ($target === null) {
                continue;
            }
            $with = array_keys(array_filter(
                $state->unitsInHex($u['hex'], $side),
                static fn (array $f, string $fid): bool => in_array($target, array_column($combat->legalTargets($state, $map, $data, $fid)[$kind], 'hex'), true),
                ARRAY_FILTER_USE_BOTH
            ));
            if ($with !== [] && $issue(['type' => $type, 'unit_ids' => $with, 'target_hex' => $target])) {
                $attacks++;
                break;
            }
        }
    }
};

/** Sends a few squadrons against the nearest enemy-held hexes and air facilities they can reach. */
$fly = static function () use ($state, $issue): void {
    $sent = ['axis' => 0, 'cw' => 0];
    $air = $state->air();
    foreach ($air['squadrons'] as $id => $sq) {
        $side = $sq['side'];
        if ($sent[$side] >= 5 || $sq['ready'] < 3) {
            continue;
        }
        $targets = array_column(array_filter($state->units(), static fn (array $u): bool => $u['side'] !== $side && !empty($u['hex']) && ($u['strength_points'] ?? 0) > 2), 'hex');
        foreach (['bomb-personnel', 'cap', 'strafe-infantry', 'land-recon'] as $mission) {
            foreach (array_slice(array_unique($targets), $sent[$side] * 3, 12) as $hex) {
                if ($issue(['type' => 'assign_air_mission', 'squadron_id' => $id, 'mission_id' => $mission, 'target_hex' => $hex, 'planes' => min(9, $sq['ready'])])) {
                    $sent[$side]++;
                    continue 3;
                }
            }
        }
    }
};

/** Legal moves within CPA, and legal targets, for the active side's strongest units. */
$legal = static function (string $side) use ($state, $data, $map, $movement, $combat): array {
    $units = array_filter($state->units(), static fn (array $u): bool => $u['side'] === $side && !empty($u['hex']) && $u['status'] === 'active');
    uasort($units, static fn (array $a, array $b): int => $b['strength_points'] <=> $a['strength_points']);
    $out = [];
    foreach (array_slice(array_keys($units), 0, LEGAL_UNITS) as $id) {
        $out[$id] = [
            // [hex, cost, previous hex]: the client rebuilds each path from the previous-hex links.
            'steps' => array_map(
                static fn (array $m): array => [$m['hex'], $m['cp_cost'], $m['path'][count($m['path']) - 2]],
                array_values(array_filter($movement->legalMoves($state, $map, $data, $id), static fn (array $m): bool => $m['excess_cp'] === 0))
            ),
            'targets' => $combat->legalTargets($state, $map, $data, $id),
        ];
    }
    return $out;
};

$seq = 0;
$first = null;
$last = null;
$frames = [];
/** Adds one replay frame holding the changes and events since the previous frame. */
$record = static function (array $legal) use (&$seq, &$first, &$last, &$frames, &$events, $state, $map): void {
    FogOfWar::refreshSpotting($state, $map);
    $now = $state->toArray();
    unset($now['rng'], $now['last_auto_phase_run']);
    foreach ($events as &$event) {
        $event['seq'] = ++$seq;
    }
    unset($event);
    $frames[] = [
        'seq' => $seq,
        'turn' => $now['turn'],
        'opstage' => $now['opstage'],
        'phase' => $now['phase'],
        'changes' => $last === null ? [] : changes($last, $now),
        'events' => $events,
        'legal' => (object) $legal,
        'legal_commands' => CommandDispatcher::legalCommandsForPhase($now['phase']),
    ];
    $first ??= $now;
    $last = $now;
    $events = [];
};

for ($i = 0; $i < PHASES_TO_RECORD; $i++) {
    if ($state->phase() === 'op_air_allocation') {
        $fly();
    } elseif (str_starts_with($state->phase(), 'op_movement_combat')) {
        // A frame before the scripted orders lets the demonstration offer that side's legal moves.
        $record($i < 14 ? $legal($state->activeSide()) : []);
        $fight($state->activeSide());
    }
    $record([]);
    $issue(['type' => 'end_phase']);
}

$refs = [];
foreach ($frames as $frame) {
    foreach ($frame['events'] as $event) {
        foreach (preg_split('~[,;/]\s*~', preg_replace('/^(SPI|CNA1979:)\s*/', '', (string) $event['rule_ref'])) as $ref) {
            $refs[str_replace('§', '', $ref)] = true;
        }
    }
}
$rules = [];
foreach (array_filter(array_map('strval', array_keys($refs))) as $ref) {
    $rules[$ref] = array_slice($data->lookupRule($ref), 0, 1);
}

$json = json_encode(
    ['scenarios' => (new ScenarioLoader($data))->listAll(), 'state' => $first, 'frames' => $frames, 'rules' => $rules],
    JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
);
file_put_contents($root . '/ui-src/src/api/demo-run.json', $json);
printf("%d frames, %d events, %d rules, %d KB\n", count($frames), $seq, count($rules), strlen($json) / 1024);
foreach ($frames as $f) {
    printf("GT%d/%d %-28s events %3d changes %4d\n", $f['turn'], $f['opstage'], $f['phase'], count($f['events']), count($f['changes']));
}
