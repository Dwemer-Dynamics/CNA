<?php
declare(strict_types=1);

namespace CNA\Api;

use CNA\App\CampaignStore;
use CNA\Data\DataLoader;
use CNA\Engine\CombatEngine;
use CNA\Engine\CommandDispatcher;
use CNA\Engine\FogOfWar;
use CNA\Engine\GameState;
use CNA\Engine\MovementEngine;
use CNA\Engine\SequenceOfPlay;
use InvalidArgumentException;
use OutOfBoundsException;

/**
 * Human command submission and legal action / reachable hex / target computation API.
 */
final class CommandApi
{
    private CommandDispatcher $dispatcher;
    private MovementEngine $movement;
    private CombatEngine $combat;
    private FogOfWar $fow;

    public function __construct(
        private readonly DataLoader $data,
        private readonly ?CampaignStore $store = null,
        ?CommandDispatcher $dispatcher = null,
        ?MovementEngine $movement = null,
        ?CombatEngine $combat = null,
        ?FogOfWar $fow = null
    ) {
        $this->movement = $movement ?? new MovementEngine();
        $this->combat = $combat ?? new CombatEngine();
        $this->dispatcher = $dispatcher ?? new CommandDispatcher($this->movement, $this->combat);
        $this->fow = $fow ?? new FogOfWar();
    }

    /**
     * Validates and applies a player command through CommandDispatcher, persists the
     * updated state + emitted causal events, and auto-checkpoints on turn/opstage transitions.
     *
     * @param array<string, mixed> $command
     * @return array<string, mixed>
     */
    public function submit(string $campaignId, array $command): array
    {
        if ($this->store === null) {
            throw new \RuntimeException('CampaignStore is not configured.');
        }

        $type = trim((string) ($command['type'] ?? ''));
        if (in_array($type, ['rail_transfer', 'rail_move'], true)) {
            $command['type'] = $type = 'rail_transport';
        }
        if ($type === '') {
            throw new InvalidArgumentException('Command requires a non-empty "type" field.');
        }

        $campaign = $this->store->getCampaign($campaignId, true);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $state = GameState::fromArray($campaign['state']);
        $mode = (string) ($campaign['mode'] ?? 'spectator');
        $humanSide = isset($campaign['human_side']) && is_string($campaign['human_side']) ? $campaign['human_side'] : null;
        $humanRoles = is_array($campaign['human_roles'] ?? null) ? array_values(array_map('strval', $campaign['human_roles'])) : [];

        // Enforce human side & staff role ownership in player/takeover modes
        if (($mode === 'player' || $mode === 'takeover') && $humanSide !== null) {
            if ($type !== 'end_phase') {
                if (isset($command['side']) && (string) $command['side'] !== $humanSide) {
                    throw new InvalidArgumentException("You control '{$humanSide}' and cannot issue commands for '{$command['side']}'.");
                }
                if (isset($command['unit_id']) && is_string($command['unit_id'])) {
                    $u = $state->unit($command['unit_id']);
                    if ($u !== null && ($u['side'] ?? '') !== $humanSide) {
                        throw new InvalidArgumentException("Unit '{$command['unit_id']}' does not belong to your side ({$humanSide}).");
                    }
                }
                if (isset($command['unit_ids']) && is_array($command['unit_ids'])) {
                    foreach ($command['unit_ids'] as $uid) {
                        $u = $state->unit((string) $uid);
                        if ($u !== null && ($u['side'] ?? '') !== $humanSide) {
                            throw new InvalidArgumentException("Unit '{$uid}' does not belong to your side ({$humanSide}).");
                        }
                    }
                }
                if (!isset($command['side'])) {
                    $command['side'] = $humanSide;
                }
            }

            // Enforce role authorization when specific roles are assigned (CinC has full theater authority)
            if ($humanRoles !== [] && !in_array('cinc', $humanRoles, true)) {
                $allowedRoles = self::rolesForCommand($type);
                if ($allowedRoles !== [] && array_intersect($humanRoles, $allowedRoles) === []) {
                    throw new InvalidArgumentException(
                        sprintf(
                            "Your assigned roles [%s] do not authorize '%s' (requires %s or cinc).",
                            implode(', ', $humanRoles),
                            $type,
                            implode(' / ', $allowedRoles)
                        )
                    );
                }
            }
        }

        $prevTurn = $state->turn();
        $prevOpstage = $state->opstage();

        // Clear any leftover pending events before dispatch
        $state->drainEvents();
        $result = $this->dispatcher->dispatch($state, $this->data, $command);

        if (empty($result['ok'])) {
            return [
                'accepted' => false,
                'command_type' => $type,
                'error' => (string) ($result['error'] ?? 'Command rejected by engine.'),
                'events' => is_array($result['events'] ?? null) ? $result['events'] : [],
                'legal_commands' => CommandDispatcher::legalCommandsForPhase($state->phase()),
            ];
        }

        $events = is_array($result['events'] ?? null) ? $result['events'] : [];
        $drained = $state->drainEvents();
        if ($drained !== []) {
            $seenSeq = [];
            foreach ($events as $ev) {
                if (isset($ev['seq'])) {
                    $seenSeq[(int) $ev['seq']] = true;
                }
            }
            foreach ($drained as $ev) {
                if (!isset($ev['seq']) || !isset($seenSeq[(int) $ev['seq']])) {
                    $events[] = $ev;
                }
            }
        }

        // Auto-checkpoint when Game-Turn or Operations Stage advances
        $checkpoint = null;
        if ($state->turn() !== $prevTurn) {
            $cal = SequenceOfPlay::calendarForTurn($this->data->table('calendar'), $state->turn());
            $checkpoint = [
                'kind' => 'auto_turn',
                'label' => sprintf('GT %d (%s) Start', $state->turn(), $cal['label']),
            ];
        } elseif ($state->opstage() !== $prevOpstage) {
            $checkpoint = [
                'kind' => 'auto_opstage',
                'label' => sprintf('GT %d OpStage %d Start', $state->turn(), $state->opstage()),
            ];
        }

        $saved = $this->store->saveCampaignState($campaignId, $state->toArray(), $events, $checkpoint);

        $effectivePerspective = ($mode === 'spectator' || $humanSide === null) ? 'spectator' : $humanSide;
        $filteredState = $this->fow->filter($state, $effectivePerspective, $this->data->mapGraph());
        $cal = SequenceOfPlay::calendarForTurn($this->data->table('calendar'), $state->turn());

        return [
            'accepted' => true,
            'command_type' => $type,
            'seq' => $saved['seq'],
            'events_written' => $saved['events_written'],
            'checkpoint_id' => $saved['checkpoint_id'],
            'campaign' => $saved['campaign'],
            'perspective' => $effectivePerspective,
            'calendar' => $cal,
            'phase_label' => SequenceOfPlay::phaseLabel($state->phase()),
            'legal_commands' => CommandDispatcher::legalCommandsForPhase($state->phase()),
            'events' => $events,
            'state' => $filteredState,
        ];
    }

    /**
     * Loads a persisted campaign and computes legal actions for a selected unit or hex.
     *
     * @return array<string, mixed>
     */
    public function legalActions(
        string $campaignId,
        ?string $unitId = null,
        ?string $hex = null,
        string $perspective = 'auto'
    ): array {
        if ($this->store === null) {
            throw new \RuntimeException('CampaignStore is not configured.');
        }

        $campaign = $this->store->getCampaign($campaignId, true);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $mode = (string) ($campaign['mode'] ?? 'spectator');
        $humanSide = isset($campaign['human_side']) && is_string($campaign['human_side']) ? $campaign['human_side'] : null;
        $req = strtolower(trim($perspective));
        if (!in_array($req, ['auto', 'spectator', 'axis', 'cw'], true)) {
            throw new InvalidArgumentException("Invalid perspective: '{$perspective}'.");
        }
        $effectivePerspective = ($mode === 'player' && $humanSide !== null)
            ? $humanSide
            : ($req === 'auto' ? (($mode === 'spectator' || $humanSide === null) ? 'spectator' : $humanSide) : $req);

        $state = GameState::fromArray($campaign['state']);
        return $this->legalActionsForState($state, $unitId, $hex, $effectivePerspective);
    }

    /**
     * Pure engine computation of reachable hexes (CP cost, path, warnings), legal combat
     * targets (barrage, anti-armor, close assault, patrol), and available logistics/air actions
     * for a unit or hex. Callable directly without PostgreSQL.
     *
     * @return array<string, mixed>
     */
    public function legalActionsForState(
        GameState $state,
        ?string $unitId = null,
        ?string $hex = null,
        ?string $perspective = null
    ): array {
        $map = $this->data->mapGraph();
        $phase = $state->phase();
        $phaseCommands = CommandDispatcher::legalCommandsForPhase($phase);
        $activeSide = $state->activeSide();

        $unitIdClean = ($unitId !== null && trim($unitId) !== '') ? trim($unitId) : null;
        $hexClean = ($hex !== null && trim($hex) !== '') ? trim($hex) : null;

        $destinations = [];
        $movesByHex = [];
        $combatTargets = [
            'barrage' => [],
            'anti_armour' => [],
            'close_assault' => [],
            'patrol' => [],
        ];
        $flatTargets = [];
        $unitCommands = [];
        $notes = [];
        $unitSide = $activeSide;
        $selectedHex = $hexClean;

        if ($unitIdClean !== null) {
            $unit = $state->unit($unitIdClean);
            if ($unit === null) {
                $notes[] = "Unit '{$unitIdClean}' not found.";
            } elseif (
                $perspective !== null
                && $perspective !== 'spectator'
                && ($unit['side'] ?? '') !== $perspective
            ) {
                $notes[] = "Unit '{$unitIdClean}' belongs to the opposing side.";
            } else {
                $unitSide = (string) ($unit['side'] ?? $activeSide ?? 'axis');
                $selectedHex = is_string($unit['hex'] ?? null) && $unit['hex'] !== '' ? (string) $unit['hex'] : $selectedHex;

                $isActiveOwner = ($activeSide === null || $activeSide === $unitSide);
                $canMovePhase = CommandDispatcher::isCommandAllowedInPhase('move_unit', $phase);

                if (!$isActiveOwner) {
                    $notes[] = "Active side is '{$activeSide}'; '{$unitSide}' cannot act in this phase.";
                }

                if ($selectedHex === null) {
                    $notes[] = 'Unit is off-map or inactive.';
                } else {
                    // Reachable moves
                    if ($canMovePhase && $isActiveOwner) {
                        $rawMoves = $this->movement->legalMoves($state, $map, $this->data, $unitIdClean);
                        foreach ($rawMoves as $destHex => $m) {
                            $item = [
                                'hex' => (string) $m['hex'],
                                'cost' => (float) $m['cp_cost'],
                                'cp_cost' => (float) $m['cp_cost'],
                                'total_cp_after' => (float) $m['total_cp_after'],
                                'excess_cp' => (int) $m['excess_cp'],
                                'breakdown_points' => (float) $m['breakdown_points'],
                                'fuel_needed' => (float) $m['fuel_needed'],
                                'path' => is_array($m['path'] ?? null) ? array_values($m['path']) : null,
                                'enters_zoc' => (bool) ($m['enters_zoc'] ?? false),
                                'warnings' => is_array($m['warnings'] ?? null) ? array_values($m['warnings']) : [],
                            ];
                            $destinations[] = $item;
                            $movesByHex[(string) $destHex] = $item;
                        }
                        if ($destinations !== []) {
                            $unitCommands[] = 'move_unit';
                        } else {
                            $notes[] = 'No legal destination hexes available for this unit.';
                        }
                    } elseif (!$canMovePhase) {
                        $notes[] = "Movement is not allowed during phase '{$phase}'.";
                    }

                    // Combat & Patrol targets
                    $rawTargets = $this->combat->legalTargets($state, $map, $this->data, $unitIdClean);
                    $combatTargets = $rawTargets;

                    $cmdMap = [
                        'barrage' => ['command' => 'attack_barrage', 'label' => 'Barrage'],
                        'anti_armour' => ['command' => 'attack_anti_armor', 'label' => 'Anti-Armour'],
                        'close_assault' => ['command' => 'attack_close_assault', 'label' => 'Close Assault'],
                        'patrol' => ['command' => 'patrol', 'label' => 'Patrol'],
                    ];

                    foreach ($cmdMap as $bucket => $meta) {
                        $cmdName = $meta['command'];
                        if (!CommandDispatcher::isCommandAllowedInPhase($cmdName, $phase) || !$isActiveOwner) {
                            continue;
                        }
                        $entries = $rawTargets[$bucket] ?? [];
                        if ($entries !== []) {
                            $unitCommands[] = $cmdName;
                        }
                        foreach ($entries as $t) {
                            $tHex = (string) ($t['hex'] ?? '');
                            if ($tHex === '') {
                                continue;
                            }
                            $flatTargets[] = [
                                'hex' => $tHex,
                                'command' => $cmdName,
                                'unit_ids' => [$unitIdClean],
                                'target_unit_ids' => is_array($t['units'] ?? null) ? array_values($t['units']) : [],
                                'label' => $meta['label'] . ' ' . $tHex,
                                'odds' => isset($t['distance']) ? ('Range ' . (int) $t['distance']) : null,
                            ];
                        }
                    }

                    if (CommandDispatcher::isCommandAllowedInPhase('designate_reserve', $phase)) {
                        $unitCommands[] = 'designate_reserve';
                    }
                    if (CommandDispatcher::isCommandAllowedInPhase('reorganise', $phase)) {
                        $unitCommands[] = 'reorganise';
                    }
                }
            }
        }

        // Logistics & Air actions available for the selected unit/hex in the current phase
        $logisticsActions = $this->computeLogisticsActions($state, $map, $phase, $unitIdClean, $selectedHex, $unitSide);
        $airActions = $this->computeAirActions($state, $phase, $selectedHex, $unitSide);

        foreach ($logisticsActions as $la) {
            $unitCommands[] = (string) $la['command'];
        }
        foreach ($airActions as $aa) {
            $unitCommands[] = (string) $aa['command'];
        }
        $unitCommands[] = 'end_phase';
        $unitCommands = array_values(array_unique($unitCommands));

        $hexInfo = ($selectedHex !== null && $map->hasHex($selectedHex)) ? $map->hex($selectedHex) : null;

        return [
            'unit_id' => $unitIdClean ?? '',
            'hex' => $selectedHex,
            'hex_info' => $hexInfo,
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
            'phase' => $phase,
            'active_side' => $activeSide,
            'legal_commands' => $phaseCommands,
            'commands' => $unitCommands,
            'destinations' => $destinations,
            'moves' => $movesByHex,
            'targets' => $flatTargets,
            'combat_targets' => $combatTargets,
            'logistics_actions' => $logisticsActions,
            'air_actions' => $airActions,
            'notes' => $notes,
        ];
    }

    /**
     * Computes available logistics & engineering actions for a unit/hex in the current phase.
     *
     * @return array<int, array<string, mixed>>
     */
    private function computeLogisticsActions(
        GameState $state,
        \CNA\Data\MapGraph $map,
        string $phase,
        ?string $unitId,
        ?string $hex,
        ?string $side
    ): array {
        $actions = [];
        $logistics = $state->logistics();
        $unit = $unitId !== null ? $state->unit($unitId) : null;
        $effSide = $side ?? ($unit !== null ? (string) ($unit['side'] ?? 'cw') : null);

        if ($hex !== null && $map->hasHex($hex)) {
            $hexData = $map->hex($hex);
            $settlement = $hexData['settlement'] ?? null;
            $hasWell = in_array($settlement, ['major-city', 'village', 'bir', 'oasis'], true)
                || isset($logistics['wells'][$hex])
                || (($logistics['pipeline']['end_hex'] ?? null) === $hex);

            if ($unit !== null && CommandDispatcher::isCommandAllowedInPhase('create_dump', $phase)) {
                $actions[] = ['command' => 'create_dump', 'hex' => $hex, 'unit_id' => $unitId, 'label' => "Create supply dump at {$hex}"];
            }

            if ($unit !== null && $hasWell && CommandDispatcher::isCommandAllowedInPhase('draw_water', $phase)) {
                $actions[] = ['command' => 'draw_water', 'hex' => $hex, 'unit_id' => $unitId, 'label' => "Draw water at {$hex}"];
            }

            if ($unit !== null && in_array($settlement, ['village', 'bir'], true) && CommandDispatcher::isCommandAllowedInPhase('poison_well', $phase)) {
                $actions[] = ['command' => 'poison_well', 'hex' => $hex, 'unit_id' => $unitId, 'label' => "Poison well at {$hex}"];
            }

            if ($unit !== null && (($logistics['wells'][$hex]['status'] ?? '') === 'poisoned') && CommandDispatcher::isCommandAllowedInPhase('sweeten_well', $phase)) {
                $actions[] = ['command' => 'sweeten_well', 'hex' => $hex, 'unit_id' => $unitId, 'label' => "Sweeten poisoned well at {$hex}"];
            }

            // Fuel siphoning if another friendly unit is stacked in the same hex
            if ($unit !== null && $effSide !== null && CommandDispatcher::isCommandAllowedInPhase('siphon_fuel', $phase)) {
                $mates = $state->unitsInHex($hex, $effSide, true);
                if (count($mates) >= 2) {
                    $actions[] = ['command' => 'siphon_fuel', 'hex' => $hex, 'unit_id' => $unitId, 'label' => "Siphon fuel with friendly unit in {$hex}"];
                }
            }

            // Dump demolition if a dump exists in hex
            if ($unit !== null && CommandDispatcher::isCommandAllowedInPhase('demolish', $phase)) {
                foreach (($logistics['dumps'] ?? []) as $dumpId => $dump) {
                    if (($dump['hex'] ?? '') === $hex) {
                        $actions[] = ['command' => 'demolish', 'hex' => $hex, 'dump_id' => $dumpId, 'unit_id' => $unitId, 'label' => "Demolish dump {$dumpId} at {$hex}"];
                    }
                }
            }

            // Engineering construction if engineer unit
            if ($unit !== null && ($unit['unit_type'] ?? '') === 'engineer' && CommandDispatcher::isCommandAllowedInPhase('build_engineering', $phase)) {
                $actions[] = ['command' => 'build_engineering', 'hex' => $hex, 'unit_id' => $unitId, 'label' => "Construct fortification/facility at {$hex}"];
            }
        }

        // Convoy actions in Truck Convoy / Organisation phases
        foreach (($logistics['convoys'] ?? []) as $convoyId => $convoy) {
            if ($effSide !== null && ($convoy['side'] ?? '') !== $effSide) {
                continue;
            }
            if ($hex !== null && ($convoy['hex'] ?? '') !== $hex) {
                continue;
            }
            if (CommandDispatcher::isCommandAllowedInPhase('convoy_load', $phase)) {
                $actions[] = ['command' => 'convoy_load', 'convoy_id' => $convoyId, 'hex' => $convoy['hex'], 'label' => "Load convoy {$convoyId}"];
            }
            if (CommandDispatcher::isCommandAllowedInPhase('convoy_move', $phase)) {
                $actions[] = ['command' => 'convoy_move', 'convoy_id' => $convoyId, 'hex' => $convoy['hex'], 'label' => "Move convoy {$convoyId}"];
            }
            if (CommandDispatcher::isCommandAllowedInPhase('convoy_unload', $phase)) {
                $actions[] = ['command' => 'convoy_unload', 'convoy_id' => $convoyId, 'hex' => $convoy['hex'], 'label' => "Unload convoy {$convoyId}"];
            }
        }

        if (CommandDispatcher::isCommandAllowedInPhase('rail_transport', $phase)) {
            $actions[] = ['command' => 'rail_transport', 'side' => $effSide ?? 'cw', 'label' => 'Run rail transport'];
        }
        if (CommandDispatcher::isCommandAllowedInPhase('plan_production', $phase)) {
            $actions[] = ['command' => 'plan_production', 'side' => $effSide ?? 'cw', 'label' => 'Plan strategic production'];
        }
        if ($effSide === 'cw' && CommandDispatcher::isCommandAllowedInPhase('cw_fleet_action', $phase)) {
            $actions[] = ['command' => 'cw_fleet_action', 'side' => 'cw', 'label' => 'Commonwealth Fleet action'];
        }

        return $actions;
    }

    /**
     * Computes available air actions (squadron mission assignments, execution, Malta raids).
     *
     * @return array<int, array<string, mixed>>
     */
    private function computeAirActions(
        GameState $state,
        string $phase,
        ?string $hex,
        ?string $side
    ): array {
        $actions = [];
        $air = $state->air();

        if (CommandDispatcher::isCommandAllowedInPhase('assign_air_mission', $phase)) {
            foreach (($air['squadrons'] ?? []) as $sqId => $sq) {
                if ($side !== null && ($sq['side'] ?? '') !== $side) {
                    continue;
                }
                if ((int) ($sq['ready'] ?? 0) <= 0 || !empty($sq['mission'])) {
                    continue;
                }
                $actions[] = [
                    'command' => 'assign_air_mission',
                    'squadron_id' => $sqId,
                    'side' => $sq['side'],
                    'ready' => (int) $sq['ready'],
                    'aircraft_type' => (string) ($sq['aircraft_type'] ?? ''),
                    'target_hex' => $hex,
                    'label' => "Assign mission to {$sq['name']} ({$sq['ready']} ready)",
                ];
            }
        }

        if (CommandDispatcher::isCommandAllowedInPhase('execute_air_missions', $phase) && !empty($air['active_missions'])) {
            $actions[] = [
                'command' => 'execute_air_missions',
                'active_count' => count($air['active_missions']),
                'label' => 'Execute assigned air missions',
            ];
        }

        if (($side === null || $side === 'axis') && CommandDispatcher::isCommandAllowedInPhase('malta_raid', $phase)) {
            $actions[] = [
                'command' => 'malta_raid',
                'side' => 'axis',
                'malta_status' => (string) ($air['malta']['status'] ?? 'active'),
                'label' => 'Launch Axis air raid on Malta',
            ];
        }

        return $actions;
    }

    /**
     * Maps command types to the CNA command staff roles authorized to execute them
     * (in addition to 'cinc', which always has theater-wide command authority).
     *
     * @return string[]
     */
    public static function rolesForCommand(string $type): array
    {
        return match ($type) {
            'declare_initiative', 'set_directive' => ['cinc'],
            'move_unit', 'designate_reserve', 'attack_barrage', 'attack_anti_armor', 'attack_close_assault', 'patrol', 'poison_well', 'sweeten_well' => ['frontline'],
            'build_engineering', 'demolish', 'reorganise' => ['frontline', 'rear'],
            'create_dump', 'create_convoy', 'convoy_load', 'convoy_move', 'convoy_unload', 'convoy_transfer', 'coastal_ship_move' => ['logistics'],
            'rail_transport', 'plan_production' => ['logistics', 'rear'],
            'siphon_fuel', 'draw_water' => ['frontline', 'logistics'],
            'assign_air_mission', 'execute_air_missions', 'malta_raid' => ['air'],
            'cw_fleet_action' => CommandDispatcher::FLEET_ROLES,
            'end_phase' => [], // Any role on the controlled side may end its phase
            default => ['cinc'],
        };
    }
}
