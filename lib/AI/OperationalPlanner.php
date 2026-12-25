<?php

declare(strict_types=1);

namespace CNA\AI;

use CNA\Data\DataLoader;
use CNA\Data\MapGraph;
use CNA\Engine\AirEngine;
use CNA\Engine\CombatEngine;
use CNA\Engine\CommandDispatcher;
use CNA\Engine\FogOfWar;
use CNA\Engine\GameState;
use CNA\Engine\LogisticsEngine;
use CNA\Engine\MovementEngine;
use CNA\Engine\SequenceOfPlay;

/**
 * Fast, deterministic local operational & tactical planner.
 *
 * Reads each side's active strategic directives and Fog-of-War-filtered view of the battlefield,
 * validates every candidate action against MovementEngine / CombatEngine / LogisticsEngine / AirEngine
 * preconditions, and executes 100% legal commands via CommandDispatcher across EVERY interactive phase.
 */
final class OperationalPlanner
{
    private MovementEngine $movement;
    private CombatEngine $combat;
    private LogisticsEngine $logistics;
    private AirEngine $air;
    private FogOfWar $fow;

   private TacticalDecisionMaker $decisionMaker;

    /** Maximum land combat units moved per movement phase to keep simulation crisp & focused. */
    private const int MAX_UNIT_MOVES_PER_PHASE = 44;

    /** Maximum total reserved units allowed per side at any time (never freeze whole armies!). */
    private const int MAX_RESERVES_PER_SIDE = 4;

    public function __construct(
        ?MovementEngine $movement = null,
        ?CombatEngine $combat = null,
        ?LogisticsEngine $logistics = null,
        ?AirEngine $air = null,
        ?FogOfWar $fow = null,
        ?TacticalDecisionMaker $decisionMaker = null
    ) {
        $this->movement = $movement ?? new MovementEngine();
        $this->combat = $combat ?? new CombatEngine();
        $this->logistics = $logistics ?? new LogisticsEngine();
        $this->air = $air ?? new AirEngine();
        $this->decisionMaker = $decisionMaker ?? new TacticalDecisionMaker();
        $this->fow = $fow ?? new FogOfWar();
    }

    /**
     * Plans and executes all legal AI commands for the current interactive phase,
     * optionally concluding the phase with `end_phase`.
     *
     * @param array{axis?: array<string, mixed>, cw?: array<string, mixed>} $directivesBySide
     * @param array<string, mixed> $options ['decision_config' => array, 'skip_sides' => string[], 'end_phase' => bool]
     * @return array{
     *   ok: bool,
     *   commands: list<array<string, mixed>>,
     *   events: list<array<string, mixed>>,
     *   illegal_attempts: int,
     *   decisions: list<array>, errors: string[]
     * }
     */
    public function executePhase(
        GameState $state,
        DataLoader $data,
        CommandDispatcher $dispatcher,
        array $directivesBySide = [],
        array $options = []
    ): array {
        $phase = $state->phase();
        $map = $data->mapGraph();
        $skipSides = is_array($options['skip_sides'] ?? null) ? $options['skip_sides'] : [];
        $shouldEndPhase = (bool) ($options['end_phase'] ?? true);

        $axisDir = CommandStaff::mergeDirectives(
            isset($directivesBySide['axis']) ? [$directivesBySide['axis']] : [],
            $map,
            CommandStaff::scenarioObjectiveHexes($data, $state->scenarioId(), 'axis', $state)
        );
        $cwDir = CommandStaff::mergeDirectives(
            isset($directivesBySide['cw']) ? [$directivesBySide['cw']] : [],
            $map,
            CommandStaff::scenarioObjectiveHexes($data, $state->scenarioId(), 'cw', $state)
        );
        $dirs = ['axis' => $axisDir, 'cw' => $cwDir];

        foreach (['axis', 'cw'] as $side) {
            $profiles = [];
            foreach (CommandStaff::ROLES as $role) {
                $profiles[$role] = CommanderProfiles::profileFor($options, $side, $role);
            }
            $dirs[$side] += CommanderProfiles::planningDefaults($profiles);
        }
        $decisions = [];
        $config = $options['decision_config'] ?? [];
        $commands = [];
        $events = [];
        $errors = [];
        $illegal = 0;

        $run = function (array $cmd) use ($state, $data, $dispatcher, &$commands, &$events, &$errors, &$illegal): array {
            $res = $dispatcher->dispatch($state, $data, $cmd);
            if (!empty($res['ok'])) {
                $commands[] = $cmd;
                if (!empty($res['events']) && is_array($res['events'])) {
                    $events = array_merge($events, $res['events']);
                }
            } else {
                $illegal++;
                $errors[] = ($cmd['type'] ?? 'unknown') . ': ' . (string) ($res['error'] ?? 'rejected');
            }
            return $res;
        };

        switch ($phase) {
            case SequenceOfPlay::OP_INITIATIVE:
                $this->planInitiative($state, $map, $dirs, $run, $config, $decisions);
                break;

            case SequenceOfPlay::OP_AIR_ALLOCATION:
                foreach (['axis', 'cw'] as $side) {
                    if (!in_array($side, $skipSides, true)) {
                        $this->planAirAllocation($state, $data, $map, $side, $dirs[$side], $run, $config, $decisions);
                    }
                }
                break;

            case SequenceOfPlay::OP_ORGANISATION:
                foreach (['axis', 'cw'] as $side) {
                    if (!in_array($side, $skipSides, true)) {
                        $this->planOrganisation($state, $data, $map, $side, $dirs[$side], $run);
                    }
                }
                break;

            case SequenceOfPlay::OP_CW_FLEET:
                if (!in_array('cw', $skipSides, true)) {
                    $this->planCwFleet($state, $data, $map, $dirs['cw'], $run);
                }
                break;

            case SequenceOfPlay::OP_RESERVE_DESIGNATION:
                foreach (['axis', 'cw'] as $side) {
                    if (!in_array($side, $skipSides, true)) {
                        $this->planReserves($state, $map, $side, $dirs[$side], $run);
                    }
                }
                break;

            case SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST:
            case SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND:
                $activeSide = $state->activeSide() ?? (string) ($state->initiative()['first_side'] ?? 'axis');
                if (!in_array($activeSide, $skipSides, true)) {
                    $this->planMovementAndCombat($state, $data, $map, $activeSide, $dirs[$activeSide], $run, $config, $decisions);
                }
                break;

            case SequenceOfPlay::OP_TRUCK_CONVOY:
                foreach (['axis', 'cw'] as $side) {
                    if (!in_array($side, $skipSides, true)) {
                        $this->planTruckConvoys($state, $data, $map, $side, $dirs[$side], $run, $config, $decisions);
                    }
                }
                break;

            case SequenceOfPlay::OP_RAIL_AND_PIPELINE:
                foreach (['cw', 'axis'] as $side) {
                    if (!in_array($side, $skipSides, true)) {
                        $this->planRailAndPipeline($state, $data, $map, $side, $dirs[$side], $run);
                    }
                }
                break;

            case SequenceOfPlay::OP_PATROL:
                foreach (['axis', 'cw'] as $side) {
                    if (!in_array($side, $skipSides, true)) {
                        $this->planPatrols($state, $data, $map, $side, $run);
                    }
                }
                break;

            default:
                // Automatic phase or unhandled phase: just advance via end_phase
                break;
        }

        if ($shouldEndPhase) {
            $run(['type' => 'end_phase', 'run_automatic' => true]);
        }

        return [
            'ok' => $illegal === 0,
            'commands' => $commands,
            'decisions' => $decisions,
            'events' => $events,
            'illegal_attempts' => $illegal,
            'errors' => $errors,
        ];
    }

    // =========================================================================
    // PHASE PLANNERS
    // =========================================================================

    // Keep tactical requests limited to friendly totals and a count of visible contacts.
    private function decisionSummary(GameState $state, array $filtered, string $side): array
    {
        $active = $total = $ready = $thirst = $pasta = $fuel = $air = 0;
        $contacts = [];
        $motorized = $enemySp = 0;
        foreach ($filtered['units'] ?? [] as $unit) {
            if (empty($unit['hex'])) {
                continue;
            }
            if (($unit['side'] ?? '') !== $side) {
                $contacts[] = true;
                $enemySp += (int) ($unit['strength_points'] ?? 0);
                continue;
            }
            if (in_array($unit['status'] ?? '', ['eliminated', 'surrendered', 'withdrawn', 'reinforcement'], true)) {
                continue;
            }
            $active++;
            $sp = (int) ($unit['strength_points'] ?? 0);
            $total += $sp;
            if (!empty($unit['dehydrated']) || ($unit['water_shortage_stages'] ?? 0) > 0) {
                $thirst++;
            } elseif (($unit['cohesion'] ?? 0) > -12) {
                $ready += $sp;
            }
            $pasta += (int) (($unit['nation'] ?? '') === 'it' && ($unit['pasta_fed'] ?? true) === false);
            $motorized += (int) !empty($unit['motorized']);
            $fuel += (int) (!empty($unit['motorized']) && ($unit['supplies']['fuel'] ?? 0) < 4);
        }
        foreach ($filtered['air']['squadrons'] ?? [] as $sq) {
            if (($sq['side'] ?? '') === $side) {
                $air += (int) ($sq['ready'] ?? 0);
            }
        }
        $vp = $filtered['victory'] ?? [];
        return [
            'turn' => $state->turn(), 'opstage' => $state->opstage(), 'phase' => $state->phase(),
            'spotted_enemies' => $contacts, 'enemy_front_sp' => $enemySp,
            'victory' => ['vp_margin' => ($vp[$side . '_vp'] ?? 0) - ($vp[GameState::enemySide($side) . '_vp'] ?? 0)],
            'friendly' => [
                'active_units' => $active, 'ready_sp' => $ready, 'motorized_units' => $motorized,
                'ready_sp_ratio' => $total ? $ready / $total : 1.0, 'dehydrated_units' => $thirst,
                'pasta_short_units' => $pasta, 'low_fuel_units' => $fuel, 'air' => ['ready_aircraft' => $air],
            ],
        ];
    }

    /**
     * @param array{axis: array<string, mixed>, cw: array<string, mixed>} $dirs
     */
    private function planInitiative(GameState $state, MapGraph $map, array $dirs, callable $run, array $config, array &$decisions): void
    {
        $init = $state->initiative();
        $fixed = $init['fixed_side'] ?? null;
        $stageTag = $state->turn() . ':' . $state->opstage();
        $winner = (($init['stage_tag'] ?? '') === $stageTag && is_string($init['winner'] ?? null))
            ? (string) $init['winner']
            : (is_string($fixed) ? $fixed : ((int) ($init['axis_rating'] ?? 1) >= (int) ($init['cw_rating'] ?? 3) ? 'axis' : 'cw'));
        $summary = $this->decisionSummary($state, $this->fow->filter($state, $winner, $map), $winner);
        $decisions[] = $choice = $this->decisionMaker->decideInitiativeOrder($summary, $dirs[$winner], $winner, $fixed !== null, $config);
        $preferredFirst = $choice['chosen_id'] === 'move_first' ? $winner : GameState::enemySide($winner);

        $run([
            'type' => 'declare_initiative',
            'side' => $winner,
            'first_side' => $preferredFirst,
        ]);
    }

    /**
     * @param array<string, mixed> $dir
     */
    private function planAirAllocation(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        array $dir,
        callable $run,
        array $config,
        array &$decisions
    ): void {
        if (empty($state->rulesOptions()['full_air'])) {
            return;
        }

        $filtered = $this->fow->filter($state, $side, $map);
        $decisions[] = $choice = $this->decisionMaker->decideAirFocus(
            $this->decisionSummary($state, $filtered, $side), $dir, $side, $config);
        $focus = $choice['chosen_id'];
        $airPriority = match ($focus) {
            'close_air_support' => 'tactical',
            'malta_or_interdiction' => $side === 'axis' ? 'malta' : 'interdiction',
            default => 'recon',
        };

        if (($dir['campaign_phase'] ?? '') === 'breakthrough' || !empty($dir['human_issued'])) {
            $airPriority = $dir['air_priority'];
            if ($airPriority === 'tactical' && $dir['air_doctrine'] === 'close_support') {
                $focus = 'close_air_support';
            }
        }
        // 1. Axis Malta Raid check (once per Game-Turn; dynamically escalate to Level 2 when Malta is active & convoy losses mount)
        $maltaStatusNow = (string) ($filtered['air']['malta']['status'] ?? 'active');
        if ($side === 'axis' && $maltaStatusNow !== 'neutralized' && ($airPriority === 'malta' || $maltaStatusNow === 'active')) {
            $raidsThisTurn = (int) ($filtered['air']['malta']['raids_this_turn'] ?? 0);
            if ($raidsThisTurn === 0) {
                $sunkTons = (float) ($filtered['logistics']['shipping']['axis_sunk_tons'] ?? 0.0);
                $wantLevel = ($airPriority === 'malta' || ($maltaStatusNow === 'active' && $sunkTons > 0.0)) ? 2 : 1;
                if (!$this->canAxisRaidMalta($state, $data, $wantLevel)) {
                    $wantLevel = 1;
                }
                if ($this->canAxisRaidMalta($state, $data, $wantLevel)) {
                    $run([
                        'type' => 'malta_raid',
                        'side' => 'axis',
                        'commitment_level' => $wantLevel,
                    ]);
                }
            }
        }

        // 2. Assign ready squadrons to legal missions
        $squadrons = $filtered['air']['squadrons'] ?? [];
        if ($squadrons === []) {
            return;
        }
        ksort($squadrons);

        $facilities = $filtered['air']['facilities'] ?? [];
        $weather = $filtered['weather'] ?? [];
        $cond = strtolower((string) ($weather['condition'] ?? 'normal'));
        $stormSheets = in_array($cond, ['sandstorm', 'rainstorm'], true) ? ($weather['affected_sheets'] ?? []) : [];

        // Gather candidate target hexes (strictly from FoW-filtered spotted enemies + objectives),
        // ranked by combat SP concentration & VP port value so both air forces contest the SAME decisive airspace!
        $enemyHexSp = [];
        foreach (($filtered['units'] ?? []) as $u) {
            if (($u['side'] ?? '') !== $side && !empty($u['hex'])) {
                $eh = (string) $u['hex'];
                $enemyHexSp[$eh] = ($enemyHexSp[$eh] ?? 0) + max(2, (int) ($u['strength_points'] ?? 4));
            }
        }
        arsort($enemyHexSp);
        $enemyHexList = array_keys($enemyHexSp);

        $objectiveHexes = array_values(array_filter(
            (array) ($dir['priority_hexes'] ?? []),
            static fn (mixed $h): bool => is_string($h) && $map->hasHex($h)
        ));
        $friendlyFrontSp = [];
        $threatenedFrontSp = [];
        foreach (($filtered['units'] ?? []) as $u) {
            if (($u['side'] ?? '') === $side && !empty($u['hex']) && (int) ($u['strength_points'] ?? 0) > 0) {
                $fh = (string) $u['hex'];
                $sp = (int) ($u['strength_points'] ?? 0);
                $friendlyFrontSp[$fh] = ($friendlyFrontSp[$fh] ?? 0) + $sp;
                if ($enemyHexList !== [] && $this->minDistanceToAny($map, $fh, $enemyHexList) <= 6) {
                    $threatenedFrontSp[$fh] = ($threatenedFrontSp[$fh] ?? 0) + $sp;
                }
            }
        }
        arsort($friendlyFrontSp);
        arsort($threatenedFrontSp);
        $friendlyFrontList = array_keys($friendlyFrontSp);
        $threatenedFrontList = array_keys($threatenedFrontSp);

        // Friendly & enemy high-value ports for defensive CAP and offensive air strikes (encourages real CAP interceptions!)
        $friendlyPortHexes = [];
        $enemyPortHexes = [];
        foreach (($filtered['logistics']['ports'] ?? []) as $pid => $port) {
            $pHex = (string) ($port['hex'] ?? '');
            if ($pHex === '' || !$map->hasHex($pHex) || str_starts_with($pHex, 'M')) {
                continue;
            }
            if (($port['side'] ?? '') === $side) {
                $friendlyPortHexes[] = $pHex;
            } else {
                $enemyPortHexes[] = $pHex;
                if (isset($enemyHexSp[$pHex])) {
                    $enemyHexSp[$pHex] += 50; // High-value enemy port with spotted garrison!
                }
            }
        }
        $focusHex = $dir['schwerpunkt_hex'] ?? '';
        if (isset($enemyHexSp[$focusHex]) && ($dir['campaign_phase'] ?? '') === 'breakthrough') {
            $enemyHexSp[$focusHex] += 10000;
        }
        arsort($enemyHexSp);
        $enemyHexList = array_keys($enemyHexSp);
        $friendlyPortHexes = array_values(array_unique($friendlyPortHexes));
        $enemyPortHexes = array_values(array_unique($enemyPortHexes));

        // Defensive CAP target priority: heaviest threatened battle hexes -> friendly ports -> contested objectives -> frontline
        $capTargetHexes = array_values(array_unique(array_merge(
            array_slice($threatenedFrontList, 0, 4),
            $friendlyPortHexes,
            $objectiveHexes,
            array_slice($friendlyFrontList, 0, 4)
        )));

        // Offensive focal targets: top enemy battle concentrations & enemy ports
        $strikeFocalHexes = array_values(array_unique(array_merge(
            array_slice($enemyHexList, 0, 4),
            $enemyPortHexes,
            $objectiveHexes
        )));

        $missionsTable = $data->table('air-missions');
        $missionsById = [];
        foreach (($missionsTable['rows'] ?? []) as $r) {
            $missionsById[(string) ($r['id'] ?? '')] = $r;
        }

        // Count ready fighters before splitting defensive patrols and offensive escorts.
        $readySqIds = [];
        $readyCapFighterIds = [];
        $readyReconIds = [];
        $capSpec = $missionsById['cap'] ?? null;
        $reconSpec = $missionsById['land-recon'] ?? null;
        foreach ($squadrons as $sqId => $sq) {
            if (($sq['side'] ?? '') !== $side) {
                continue;
            }
            $ready = (int) ($sq['ready'] ?? 0);
            if ($ready <= 0 || !empty($sq['mission'])) {
                continue;
            }
            $facId = (string) ($sq['facility_id'] ?? '');
            $fac = $facilities[$facId] ?? null;
            if ($fac === null) {
                continue;
            }
            $origSheet = substr((string) ($fac['hex'] ?? ''), 0, 1);
            if ($origSheet !== '' && in_array($origSheet, $stormSheets, true)) {
                continue;
            }
            $acSpec = $this->findAircraftSpec($data, (string) ($sq['aircraft_type'] ?? ''));
            if ($acSpec === null) {
                continue;
            }
            $readySqIds[$sqId] = ['sq' => $sq, 'fac' => $fac, 'ac' => $acSpec];
            if ($capSpec !== null && $this->aircraftCanFlyMission($acSpec, $capSpec)) {
                $readyCapFighterIds[] = (string) $sqId;
            }
            if ($reconSpec !== null && $this->aircraftCanFlyMission($acSpec, $reconSpec)) {
                $readyReconIds[] = (string) $sqId;
            }
        }

        $maxAirAssignments = 18;
        $capShare = match ($focus) {
            'air_superiority' => 0.55, 'close_air_support' => 0.35, default => 0.40,
        };
        $capShare = match ($dir['air_doctrine']) {
            'cap_supremacy' => $capShare + 0.15,
            'close_support', 'interdiction' => $capShare - 0.10,
            default => $capShare,
        };
        $capQuota = 0;
        if (count($readyCapFighterIds) >= 2) {
            $capQuota = max(1, (int) round(count($readyCapFighterIds) * $capShare));
        } elseif (count($readyCapFighterIds) === 1 && count($readySqIds) >= 2) {
            $capQuota = 1;
        }

        $assignedSq = [];
        $assignedCount = 0;
        $capAssigned = 0;
        $maltaStatus = (string) ($filtered['air']['malta']['status'] ?? 'active');
        $maltaScenarioActive = !str_contains($state->scenarioId(), 'the-last-chance');

        // 2a. CW defensive CAP over Malta when Malta is active or under raid
        if ($side === 'cw' && $maltaScenarioActive && $maltaStatus !== 'neutralized' && $capQuota > 0 && isset($missionsById['cw-malta-cap'])) {
            $maltaCapSpec = $missionsById['cw-malta-cap'];
            foreach ($readyCapFighterIds as $sqId) {
                if (isset($assignedSq[$sqId])) {
                    continue;
                }
                $info = $readySqIds[$sqId];
                if (!$this->aircraftCanFlyMission($info['ac'], $maltaCapSpec)) {
                    continue;
                }
                $dist = $this->air->calculateAirDistance($data, $map, $info['fac'], 'malta');
                $maxRange = (int) ($info['ac']['range'] ?? 30);
                if ($dist > $maxRange || $dist >= 9999) {
                    continue;
                }
                $res = $run([
                    'type' => 'assign_air_mission',
                    'side' => 'cw',
                    'squadron_id' => $sqId,
                    'mission_id' => 'cw-malta-cap',
                    'target_hex' => 'malta',
                    'cap_mode' => 'D',
                    'planes' => min((int) ($info['sq']['ready'] ?? 1), 6),
                ]);
                if (!empty($res['ok'])) {
                    $assignedSq[$sqId] = true;
                    $assignedCount++;
                    $capAssigned++;
                    break;
                }
            }
        }

        // 2b. Defensive CAP (~40% of ready fighters) over top threatened frontline hexes & friendly ports
        if ($capAssigned < $capQuota && $capSpec !== null && $capTargetHexes !== []) {
            $capHexCursor = 0;
            foreach ($readyCapFighterIds as $sqId) {
                if ($capAssigned >= $capQuota || $assignedCount >= $maxAirAssignments) {
                    break;
                }
                if (isset($assignedSq[$sqId])) {
                    continue;
                }
                $info = $readySqIds[$sqId];
                $maxRange = (int) ($info['ac']['range'] ?? 30);
                $chosenHex = null;
                $totalTargets = count($capTargetHexes);
                for ($offset = 0; $offset < $totalTargets; $offset++) {
                    $tHex = $capTargetHexes[($capHexCursor + $offset) % $totalTargets];
                    $tSheet = substr($tHex, 0, 1);
                    if ($tSheet !== '' && in_array($tSheet, $stormSheets, true)) {
                        continue;
                    }
                    $dist = $this->air->calculateAirDistance($data, $map, $info['fac'], $tHex);
                    if ($dist <= $maxRange && $dist < 9999) {
                        $chosenHex = $tHex;
                        $capHexCursor = ($capHexCursor + $offset + 1) % $totalTargets;
                        break;
                    }
                }
                if ($chosenHex === null) {
                    continue;
                }
                $res = $run([
                    'type' => 'assign_air_mission',
                    'side' => $side,
                    'squadron_id' => $sqId,
                    'mission_id' => 'cap',
                    'target_hex' => $chosenHex,
                    'cap_mode' => 'D',
                    'planes' => min((int) ($info['sq']['ready'] ?? 1), 6),
                ]);
                if (!empty($res['ok'])) {
                    $assignedSq[$sqId] = true;
                    $assignedCount++;
                    $capAssigned++;
                }
            }
        }

        // 2b-bis. Offensive Fighter Sweep / Escort CAP (cap_mode='O') over primary enemy battle hex / enemy port
        // so bombers get fighter cover and both sides engage in authentic §45 fighter-vs-fighter dogfights!
        if ($capSpec !== null && $strikeFocalHexes !== []) {
            $escortsAssigned = 0;
            $escortMax = $focus === 'air_superiority' ? 3 : min(2, max(1, (int) floor(count($readyCapFighterIds) * 0.25)));
            foreach ($readyCapFighterIds as $sqId) {
                if ($escortsAssigned >= $escortMax || $assignedCount >= $maxAirAssignments) {
                    break;
                }
                if (isset($assignedSq[$sqId])) {
                    continue;
                }
                $info = $readySqIds[$sqId];
                $maxRange = (int) ($info['ac']['range'] ?? 30);
                $chosenHex = null;
                foreach ($strikeFocalHexes as $tHex) {
                    $tSheet = substr($tHex, 0, 1);
                    if ($tSheet !== '' && in_array($tSheet, $stormSheets, true)) {
                        continue;
                    }
                    $dist = $this->air->calculateAirDistance($data, $map, $info['fac'], $tHex);
                    if ($dist <= $maxRange && $dist < 9999) {
                        $chosenHex = $tHex;
                        break;
                    }
                }
                if ($chosenHex === null) {
                    continue;
                }
                $res = $run([
                    'type' => 'assign_air_mission',
                    'side' => $side,
                    'squadron_id' => $sqId,
                    'mission_id' => 'cap',
                    'target_hex' => $chosenHex,
                    'cap_mode' => 'O',
                    'planes' => min((int) ($info['sq']['ready'] ?? 1), 6),
                ]);
                if (!empty($res['ok'])) {
                    $assignedSq[$sqId] = true;
                    $assignedCount++;
                    $escortsAssigned++;
                }
            }
        }

        // 2b-ter. Dedicated Land Recon sortie (up to 1) over unspotted objectives/enemy ports to lift Fog of War
        if ($airPriority !== 'interdiction' && $reconSpec !== null && $readyReconIds !== []) {
            $reconTargets = array_values(array_unique(array_merge($enemyPortHexes, $objectiveHexes, $enemyHexList)));
            foreach ($readyReconIds as $sqId) {
                if ($assignedCount >= $maxAirAssignments || isset($assignedSq[$sqId])) {
                    continue;
                }
                $info = $readySqIds[$sqId];
                $maxRange = (int) ($info['ac']['range'] ?? 30);
                $chosenHex = null;
                foreach ($reconTargets as $tHex) {
                    $tSheet = substr($tHex, 0, 1);
                    if ($tSheet !== '' && in_array($tSheet, $stormSheets, true)) {
                        continue;
                    }
                    $dist = $this->air->calculateAirDistance($data, $map, $info['fac'], $tHex);
                    if ($dist <= $maxRange && $dist < 9999) {
                        $chosenHex = $tHex;
                        break;
                    }
                }
                if ($chosenHex !== null) {
                    $res = $run([
                        'type' => 'assign_air_mission',
                        'side' => $side,
                        'squadron_id' => $sqId,
                        'mission_id' => 'land-recon',
                        'target_hex' => $chosenHex,
                        'planes' => min((int) ($info['sq']['ready'] ?? 1), 4),
                    ]);
                    if (!empty($res['ok'])) {
                        $assignedSq[$sqId] = true;
                        $assignedCount++;
                        break;
                    }
                }
            }
        }

        // 2c. Assign remaining ready squadrons to strike / recon / interdiction missions focused on $strikeFocalHexes
        foreach ($readySqIds as $sqId => $info) {
            if ($assignedCount >= $maxAirAssignments) {
                break;
            }
            if (isset($assignedSq[$sqId])) {
                continue;
            }
            $sq = $info['sq'];
            $fac = $info['fac'];
            $acSpec = $info['ac'];
            $ready = (int) ($sq['ready'] ?? 0);

            // Pick best legal mission for this squadron's aircraft type & air_priority
            $candidateMissions = $this->prioritizedMissionsForAircraft($side, $acSpec, $airPriority, $enemyHexList !== []);
            foreach ($candidateMissions as [$missionId, $targetCandidates]) {
                $mSpec = $missionsById[$missionId] ?? null;
                if ($mSpec === null) {
                    continue;
                }
                if (($mSpec['side'] ?? 'both') !== 'both' && ($mSpec['side'] ?? '') !== $side) {
                    continue;
                }
                if (!$this->aircraftCanFlyMission($acSpec, $mSpec)) {
                    continue;
                }

                // Choose a target within aircraft range and outside storms (concentrate on $strikeFocalHexes!)
                $targets = $targetCandidates;
                if ($targets === []) {
                    $targets = $strikeFocalHexes !== []
                        ? $strikeFocalHexes
                        : array_slice($friendlyFrontList, 0, 3);
                }
                $maxRange = (int) ($acSpec['range'] ?? 30);
                $chosenHex = null;
                foreach ($targets as $tHex) {
                    if ($tHex === '') {
                        continue;
                    }
                    $tSheet = substr($tHex, 0, 1);
                    if ($tSheet !== '' && in_array($tSheet, $stormSheets, true)) {
                        continue;
                    }
                    if (!str_starts_with($missionId, 'cw-convoy-') && $missionId !== 'axis-convoy-offensive-cap') {
                        $dist = $this->air->calculateAirDistance($data, $map, $fac, $tHex);
                        if ($dist > $maxRange || $dist >= 9999) {
                            continue;
                        }
                    }
                    $chosenHex = $tHex;
                    break;
                }

                if ($chosenHex === null && !str_starts_with($missionId, 'cw-convoy-')) {
                    continue;
                }

                $cmd = [
                    'type' => 'assign_air_mission',
                    'side' => $side,
                    'squadron_id' => $sqId,
                    'mission_id' => $missionId,
                    'target_hex' => $chosenHex ?? 'lane:2',
                    'planes' => min($ready, 6),
                ];
                if (str_starts_with($missionId, 'cw-convoy-')) {
                    $cmd['lane'] = 2;
                }
                $res = $run($cmd);
                if (!empty($res['ok'])) {
                    $assignedSq[$sqId] = true;
                    $assignedCount++;
                    break;
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $dir
     */
    private function planOrganisation(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        array $dir,
        callable $run
    ): void {
        // 1. Units low on water / dehydrated / Italian pasta-short draw water on ANY oasis, major-city, village, bir, pipeline, or working well
        $this->drawWaterForNeedyUnits($state, $data, $map, $side, $run, 60);

        // 2. Resupply needy units stacked with or adjacent to a friendly real dump (guarded for CommandDispatcher support)
        $this->resupplyNeedyUnits($state, $data, $map, $side, $run, 50);

        // 3. Ensure each side operates up to 5 active supply convoys when rear hubs have supplies
        $this->ensureActiveConvoys($state, $data, $map, $side, $run);

        // 4. Free-CP convoy pre-loading in Organisation phase at rear dumps/ports (§53.24)
        $priority = match ($dir['ration_policy']) {
            'fuel_to_armour' => 'fuel',
            'water_and_pasta_first' => 'water',
            default => 'stores',
        };
        $this->loadIdleConvoys($state, $data, $map, $side, $priority, true, $run);

        // 5. Unparalyze healthy Division/Brigade HQs blocked by a single dehydrated motorized subordinate (§19.4, §52.51)
        $this->detachParalyzingSubordinates($state, $side, $run);

        $this->planEngineeringAndWells($state, $data, $map, $side, $dir['posture'] ?? 'consolidate', $run);
        $this->planStrategicProductionOrders($state, $data, $side, $dir['production_focus'], $run);

        // 6. Absorb available infantry/weapon replacement points from production pools into depleted combat units (§19.6, §20.3)
        $this->absorbAvailableReplacements($state, $data, $map, $side, $run);
    }

    /**
     * @param array<string, mixed> $dir
     */
    private function planCwFleet(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        array $dir,
        callable $run
    ): void {
        $filtered = $this->fow->filter($state, 'cw', $map);
        $fleet = $filtered['logistics']['shipping']['cw_fleet_status'] ?? [];
        if (!is_array($fleet) || $fleet === []) {
            return;
        }

        // Collect eligible warships (in_port, >= 50% guns, stages_at_sea < 3)
        $eligibleShips = [];
        $hasHeavyShip = false;
        ksort($fleet);
        foreach ($fleet as $sid => $ship) {
            if (($ship['status'] ?? '') !== 'in_port') {
                continue;
            }
            $guns = (int) ($ship['guns'] ?? 0);
            $maxGuns = max(1, (int) ($ship['max_guns'] ?? 1));
            if ($guns < ($maxGuns * 0.5) || (int) ($ship['stages_at_sea'] ?? 0) >= 3) {
                continue;
            }
            $eligibleShips[] = (string) $sid;
            if ($maxGuns >= 4) {
                $hasHeavyShip = true;
            }
            if (count($eligibleShips) >= 3) {
                break;
            }
        }
        if ($eligibleShips === []) {
            return;
        }

        // Prioritize coastal Axis VP ports & hexes where CW forces are actively besieging (east of Map B col 29, R-019)
        $coastalPriorityHexes = [
            'C4807' => 120.0, // Tobruk (200 VP fortress)
            'C4321' => 90.0,  // Bardia (100 VP)
            'C4021' => 70.0,  // Sollum (25 VP)
            'D3714' => 85.0,  // Mersa Matruh (if Axis-held)
            'B5925' => 65.0,  // Derna
            'C3921' => 50.0,  // Halfaya / frontier coast
        ];
        $cwFrontHexes = [];
        foreach (($filtered['units'] ?? []) as $cu) {
            if (($cu['side'] ?? '') === 'cw' && !empty($cu['hex']) && (int) ($cu['strength_points'] ?? 0) > 0) {
                $cwFrontHexes[] = (string) $cu['hex'];
            }
        }
        $cwFrontHexes = array_values(array_unique($cwFrontHexes));

        $targetHex = null;
        $bestFleetScore = -1e9;
        $scoredHexes = [];
        foreach (($filtered['units'] ?? []) as $u) {
            if (($u['side'] ?? '') !== 'axis' || empty($u['hex'])) {
                continue;
            }
            $hex = (string) $u['hex'];
            $hInfo = $map->hex($hex);
            if ($hInfo === null) {
                continue;
            }
            $sheet = (string) ($hInfo['sheet'] ?? '');
            $col = (int) ($hInfo['col'] ?? 0);
            if ($sheet === 'A' || ($sheet === 'B' && $col < 29)) {
                continue;
            }
            if (empty($hInfo['coastal']) && !$hasHeavyShip) {
                continue;
            }
            $scoredHexes[$hex] = ($scoredHexes[$hex] ?? 0.0) + max(2.0, (float) ($u['strength_points'] ?? 4));
        }
        foreach ($scoredHexes as $hex => $enemySp) {
            if (($dir['campaign_phase'] ?? '') === 'breakthrough' && $hex === $dir['schwerpunkt_hex']) {
                $enemySp += 10000;
            }
            $score = $enemySp + ($coastalPriorityHexes[$hex] ?? 0.0);
            if ($cwFrontHexes !== []) {
                $dCw = $this->minDistanceToAny($map, $hex, $cwFrontHexes);
                if ($dCw <= 1) {
                    $score += 100.0; // Direct naval gunfire support for active CW siege/assault!
                } elseif ($dCw <= 3) {
                    $score += 45.0;
                }
            }
            if ($score > $bestFleetScore || ($score === $bestFleetScore && ($targetHex === null || strcmp($hex, $targetHex) < 0))) {
                $bestFleetScore = $score;
                $targetHex = $hex;
            }
        }

        if ($targetHex !== null) {
            $run([
                'type' => 'cw_fleet_action',
                'side' => 'cw',
                'mode' => 'bombard',
                'ships' => $eligibleShips,
                'target_hex' => $targetHex,
            ]);
        }
    }

    /**
     * @param array<string, mixed> $dir
     */
    private function planReserves(
        GameState $state,
        MapGraph $map,
        string $side,
        array $dir,
        callable $run
    ): void {
        // 1. First release existing reserves if posture is offensive, enemies are within 5 hexes, or outnumbered
        $this->releaseReservesIfNeeded($state, $map, $side, $dir, $run);

        $posture = (string) ($dir['posture'] ?? 'consolidate');
        if (!in_array($posture, ['defensive', 'consolidate'], true)) {
            return;
        }

        // 2. Strictly cap total reserved units per side at <= MAX_RESERVES_PER_SIDE (4)
        $units = $state->units();
        $currentReserved = 0;
        $friendlySp = 0;
        foreach ($units as $u) {
            if (($u['side'] ?? '') !== $side || empty($u['hex'])) {
                continue;
            }
            if (($u['status'] ?? '') === 'reserve') {
                $currentReserved++;
            } elseif (($u['status'] ?? 'active') === 'active' && $state->isCombatUnit($u)) {
                $friendlySp += (int) ($u['strength_points'] ?? 0);
            }
        }
        if ($currentReserved >= self::MAX_RESERVES_PER_SIDE) {
            return;
        }

        $filtered = $this->fow->filter($state, $side, $map);
        $spottedEnemyHexes = [];
        $spottedEnemySp = 0;
        foreach (($filtered['units'] ?? []) as $eu) {
            if (($eu['side'] ?? '') !== $side && !empty($eu['hex'])) {
                $spottedEnemyHexes[] = (string) $eu['hex'];
                $spottedEnemySp += (int) ($eu['strength_points'] ?? 4);
            }
        }
        if ($spottedEnemySp > $friendlySp && $spottedEnemySp > 0) {
            return; // Outnumbered — keep units active on the line!
        }

        // Designate at most min(2, remaining cap) mobile combat units well behind the line (> 5 hexes from enemy)
        ksort($units);
        $maxNew = min(2, self::MAX_RESERVES_PER_SIDE - $currentReserved);
        $designated = 0;
        foreach ($units as $uid => $u) {
            if ($designated >= $maxNew) {
                break;
            }
            if (($u['side'] ?? '') !== $side || ($u['status'] ?? '') !== 'active' || empty($u['hex'])) {
                continue;
            }
            if (!$state->isCombatUnit($u) || empty($u['motorized'])) {
                continue;
            }
            if ((int) ($u['cpa_base'] ?? 0) < 15 || (int) ($u['cohesion'] ?? 0) <= -10) {
                continue;
            }
            $hex = (string) $u['hex'];
            if ($state->isInEnemyZoc($map, $hex, $side, true)) {
                continue;
            }
            if ($spottedEnemyHexes !== [] && $this->minDistanceToAny($map, $hex, $spottedEnemyHexes) <= 5) {
                continue;
            }
            $res = $run([
                'type' => 'designate_reserve',
                'side' => $side,
                'unit_id' => $uid,
            ]);
            if (!empty($res['ok'])) {
                $designated++;
            }
        }
    }

    /**
     * Plans and executes land movement, fuel siphoning, artillery barrages, anti-armour fire,
     * and favorable close assaults for `$side`.
     *
     * @param array<string, mixed> $dir
     */
    private function planMovementAndCombat(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        array $dir,
        callable $run,
        array $config,
        array &$decisions
    ): void {
        $posture = (string) ($dir['posture'] ?? 'consolidate');
        $risk = (string) ($dir['risk_tolerance'] ?? 'medium');
        $allowExcessCp = ($risk === 'high');

        // Step 0: Release reserves when offensive / threatened / outnumbered, plus top-up water/supplies
        $this->releaseReservesIfNeeded($state, $map, $side, $dir, $run);
        $this->resupplyNeedyUnits($state, $data, $map, $side, $run, 40);
        $this->drawWaterForNeedyUnits($state, $data, $map, $side, $run, 24);

        // Build target hex list from directives + FoW-spotted enemies
        $filtered = $this->fow->filter($state, $side, $map);
        $objectiveHexes = array_values(array_filter(
            (array) ($dir['priority_hexes'] ?? []),
            static fn (mixed $h): bool => is_string($h) && $map->hasHex($h)
        ));
        if ($objectiveHexes === []) {
            $objectiveHexes = CommandStaff::scenarioObjectiveHexes($data, $state->scenarioId(), $side, $state);
        }

        // Identify nearest uncaptured enemy VP port for concentrated coastal siege & breakout pushes
        $enemyPortHexes = [];
        foreach (($filtered['logistics']['ports'] ?? []) as $pid => $p) {
            $ph = (string) ($p['hex'] ?? '');
            if (($p['side'] ?? '') === GameState::enemySide($side) && $ph !== '' && $map->hasHex($ph) && !str_starts_with($ph, 'M')) {
                $enemyPortHexes[] = $ph;
            }
        }
        $enemyPortHexes = array_values(array_unique($enemyPortHexes));
        $enemyPortHexSet = array_flip($enemyPortHexes);

        $summary = $this->decisionSummary($state, $filtered, $side);
        $adjacent = [];
        $visibleEnemies = [];
        foreach ($filtered['units'] ?? [] as $unit) {
            if (($unit['side'] ?? '') !== $side && !empty($unit['hex'])) {
                $visibleEnemies[$unit['hex']] = true;
            }
        }
        foreach ($filtered['units'] ?? [] as $unit) {
            if (($unit['side'] ?? '') !== $side || ($unit['status'] ?? '') !== 'active'
                || empty($unit['hex']) || !empty($unit['dehydrated']) || ($unit['strength_points'] ?? 0) <= 0) {
                continue;
            }
            $armour = (($unit['unit_class'] ?? '') === 'armor' || in_array($unit['unit_type'] ?? '', ['tank', 'armor'], true))
                && ($unit['supplies']['fuel'] ?? 0) >= 4 && ($unit['cohesion'] ?? 0) > -12;
            if ($armour) {
                $summary['friendly']['mobile_armour'] = true;
            }
            if (!$armour && $this->minDistanceToAny($map, $unit['hex'], $enemyPortHexes) > 1) {
                continue;
            }
            foreach ($map->neighbors($unit['hex']) as $edge) {
                $h = $edge['hex'];
                $info = $map->hex($h);
                if (isset($enemyPortHexSet[$h]) && (($info['settlement'] ?? '') === 'major-city'
                    || ($filtered['markers']['fortifications'][$h]['level'] ?? 0) > 0 || $h === 'C4807')) {
                    $adjacent[$h] = true;
                }
                if ($armour && !isset($visibleEnemies[$h]) && in_array($info['terrain'] ?? '', ['clear', 'gravel', 'desert'], true)) {
                    $summary['open_desert_flank'] = true;
                }
            }
        }
        $summary['enemy_fortified_ports'] = count($adjacent);
        $decisions[] = $choice = $this->decisionMaker->decideOperationalAxis(
            $summary, $dir, $side, $enemyPortHexes, $config);
        $phase = $dir['campaign_phase'] ?? '';
        $axis = match ($phase) {
            'breakthrough' => $dir['assault_doctrine'] === 'armored_flank' ? 'flank_encircle' : 'fortress_storm',
            'exploit' => 'flank_encircle',
            'consolidate_port' => 'consolidate_front',
            default => $choice['chosen_id'],
        };
        $hold = $phase !== 'stockpile' && $axis === 'consolidate_front' && $posture !== 'withdraw';
        if ($hold) {
            $posture = 'consolidate';
            $allowExcessCp = false;
        }
        $siege = $side === 'cw' && $posture === 'offensive' && isset($enemyPortHexSet['C4807'])
            && array_any($state->units(), static fn ($u) => ($u['side'] ?? '') === 'cw'
                && ($u['status'] ?? '') === 'active' && !empty($u['hex']) && $state->isCombatUnit($u)
                && $map->distance($u['hex'], 'C4807') <= 18);
        $perimeter = [];
        if ($siege) {
            foreach ($map->neighbors('C4807') as $direction => $edge) {
                if (in_array($direction, ['E', 'SE', 'SW'], true) && $map->hex($edge['hex'])['terrain'] !== 'sea') {
                    $perimeter[$edge['hex']] = true;
                }
            }
        }
        // Follow connected coastal road edges behind each port, including bends across sheet seams.
        $roadCuts = [];
        foreach ($enemyPortHexes as $port) {
            $tobruk = $siege && $port === 'C4807';
            if (!$tobruk && $axis !== 'flank_encircle') {
                continue;
            }
            $column = $map->hex($port)['global_col'];
            $front = [$port => true];
            $seen = $front;
            for ($step = 1; $step <= 4; ++$step) {
                $next = [];
                foreach ($front as $hex => $_) {
                    foreach ($map->neighbors($hex) as $edge) {
                        $h = $edge['hex'];
                        if (isset($seen[$h]) || !in_array('road', $edge['features'], true)) {
                            continue;
                        }
                        $seen[$h] = $next[$h] = true;
                        $delta = $map->hex($h)['global_col'] - $column;
                        if (($side === 'axis' ? $delta > 0 : $delta < 0)
                            && ($tobruk || $map->distance($port, $h) >= 2)) {
                            $roadCuts[$port][$h] = true;
                        }
                    }
                }
                $front = $next;
            }
        }

        // Partition objectives into ENEMY-HELD objectives vs already-owned cities so armies never freeze in own rear ports!
        $enemyObjectives = [];
        $friendlyPortHexSet = [];
        foreach (($state->logistics()['ports'] ?? []) as $pid => $p) {
            if (($p['side'] ?? '') === $side && !empty($p['hex']) && $map->hasHex((string) $p['hex'])) {
                $friendlyPortHexSet[(string) $p['hex']] = true;
            }
        }
        foreach ($objectiveHexes as $oh) {
            $ownedByUs = ($state->hexOwner($oh) === $side || $state->unitsInHex($oh, $side, true) !== [])
                && $state->enemyUnitsInHex($oh, $side) === [];
            if (!$ownedByUs) {
                $enemyObjectives[] = $oh;
            }
        }
        // Fallback: if all scenario objectives in priority_hexes are owned, scan full scenarioObjectiveHexes for uncaptured VP cities
        if ($enemyObjectives === []) {
            foreach (CommandStaff::scenarioObjectiveHexes($data, $state->scenarioId(), $side, $state) as $oh) {
                $ownedByUs = ($state->hexOwner($oh) === $side || $state->unitsInHex($oh, $side, true) !== [])
                    && $state->enemyUnitsInHex($oh, $side) === [];
                if (!$ownedByUs) {
                    $enemyObjectives[] = $oh;
                }
            }
        }

        $spottedEnemyHexes = [];
        foreach (($filtered['units'] ?? []) as $eu) {
            if (($eu['side'] ?? '') !== $side && !empty($eu['hex'])) {
                $spottedEnemyHexes[] = (string) $eu['hex'];
            }
        }
        $spottedEnemyHexes = array_values(array_unique($spottedEnemyHexes));
        sort($spottedEnemyHexes);

        // Rear fallback anchor for 'withdraw' posture
        $rearAnchor = $side === 'axis' ? 'C4807' : 'D3714'; // Tobruk / Mersa Matruh

        // Gather movable units for $side (prioritizing formation HQs & independent combat units)
        $units = $state->units();
        ksort($units);
        $movableIds = [];
        foreach ($units as $uid => $u) {
            if (($u['side'] ?? '') !== $side || empty($u['hex'])) {
                continue;
            }
            if (($u['status'] ?? 'active') !== 'active') {
                continue;
            }
            if (!empty($u['dehydrated']) && (!empty($u['motorized']) || in_array((string) ($u['unit_class'] ?? ''), ['armor', 'gun', 'truck'], true))) {
                continue;
            }
            if ((int) ($u['cohesion'] ?? 0) <= -15) {
                continue; // Let badly disorganized units rest
            }
            if (!$state->isCombatUnit($u)) {
                continue;
            }
            // Skip attached subordinates whose active healthy mobile parent HQ is in the same hex (parent HQ moves the whole formation!)
            $parentId = $u['parent_id'] ?? null;
            if (is_string($parentId) && $parentId !== '' && isset($units[$parentId])) {
                $parent = $units[$parentId];
                if (
                    ($parent['status'] ?? '') === 'active'
                    && ($parent['hex'] ?? null) === ($u['hex'] ?? null)
                    && empty($parent['dehydrated'])
                    && (int) ($parent['cohesion'] ?? 0) > -15
                    && $state->unitEffectiveCpa($parent, true) > 0
                ) {
                    continue;
                }
            }
            // Skip static garrisons (CPA 0)
            if ($state->unitEffectiveCpa($u, true) <= 0) {
                continue;
            }
            $movableIds[] = $uid;
        }

        // Prioritize front-line combat units & HQs closest to enemy objectives / spotted enemies
        $advanceTargets = $enemyObjectives !== [] ? $enemyObjectives : $objectiveHexes;
        $priorityTargets = ($posture === 'offensive' && $spottedEnemyHexes !== [])
            ? array_values(array_unique(array_merge($advanceTargets, $spottedEnemyHexes)))
            : $advanceTargets;
        usort($movableIds, function (string $a, string $b) use ($state, $map, $priorityTargets): int {
            $ua = $state->unit($a);
            $ub = $state->unit($b);
            $ha = (string) ($ua['hex'] ?? '');
            $hb = (string) ($ub['hex'] ?? '');
            $da = $this->minDistanceToAny($map, $ha, $priorityTargets);
            $db = $this->minDistanceToAny($map, $hb, $priorityTargets);
            // Slightly prefer HQs so divisional moves advance whole stacks at once
            $aHqBonus = (($ua['unit_type'] ?? '') === 'hq') ? -2 : 0;
            $bHqBonus = (($ub['unit_type'] ?? '') === 'hq') ? -2 : 0;
            if (($da + $aHqBonus) !== ($db + $bHqBonus)) {
                return ($da + $aHqBonus) <=> ($db + $bHqBonus);
            }
            $sa = (int) ($ua['strength_points'] ?? 0);
            $sb = (int) ($ub['strength_points'] ?? 0);
            if ($sa !== $sb) {
                return $sb <=> $sa;
            }
            return strcmp($a, $b);
        });

        // Preserve front-to-back movement order. Only promote missing formations at the phase cutoff.
        if ($phase === 'stockpile' && count($movableIds) > self::MAX_UNIT_MOVES_PER_PHASE && !empty($dir['schwerpunkt_hex'])) {
            $quota = ['division' => 3, 'artillery' => 1];
            $reinforcements = [];
            foreach ($movableIds as $rank => $id) {
                $unit = $units[$id];
                $kind = $unit['unit_type'] === 'artillery' ? 'artillery' : ($unit['echelon'] ?? '');
                if (($quota[$kind] ?? 0) <= 0 || $map->distance($unit['hex'], $dir['schwerpunkt_hex']) > 12) {
                    continue;
                }
                --$quota[$kind];
                if ($rank >= self::MAX_UNIT_MOVES_PER_PHASE) {
                    $reinforcements[$id] = true;
                }
            }
            if ($reinforcements) {
                $movableIds = array_values(array_diff($movableIds, array_keys($reinforcements)));
                array_splice($movableIds, self::MAX_UNIT_MOVES_PER_PHASE - count($reinforcements), 0, array_keys($reinforcements));
            }
        }

        // Hold two independent combat elements, including their parent HQs if attached.
        $guard = [];
        foreach ($friendlyPortHexSet as $hex => $_) {
            $stack = array_filter($state->unitsInHex($hex, $side), $state->isCombatUnit(...));
            uasort($stack, static fn ($a, $b) => [!empty($a['motorized']), -$a['strength_points']]
                <=> [!empty($b['motorized']), -$b['strength_points']]);
            foreach (array_slice($stack, 0, 2, true) as $id => $unit) {
                while ($id && !isset($guard[$id])) {
                    $guard[$id] = true;
                    $id = $units[$id]['parent_id'] ?? null;
                }
            }
        }

        // Build nearby friendly water source hex list for Water-Survival Retreat Doctrine (§52.5)
        $waterSourceHexSet = [];
        foreach (($state->logistics()['dumps'] ?? []) as $d) {
            if (($d['side'] ?? '') === $side && ($d['type'] ?? 'real') !== 'dummy' && !empty($d['hex']) && $map->hasHex((string) $d['hex'])) {
                if ((float) ($d['water'] ?? 0.0) >= 4.0 || $this->isUnlimitedHub($state, (string) $d['hex'], $side)) {
                    $waterSourceHexSet[(string) $d['hex']] = true;
                }
            }
        }
        foreach ($friendlyPortHexSet as $ph => $_) {
            $waterSourceHexSet[$ph] = true;
        }
        foreach (($state->logistics()['wells'] ?? []) as $wh => $w) {
            if (($w['status'] ?? 'working') === 'working' && $map->hasHex((string) $wh) && $state->enemyUnitsInHex((string) $wh, $side) === []) {
                $waterSourceHexSet[(string) $wh] = true;
            }
        }
        if ($side === 'cw') {
            foreach (($state->logistics()['pipeline']['hexes'] ?? []) as $pwh) {
                if (is_string($pwh) && $map->hasHex($pwh) && $state->enemyUnitsInHex($pwh, 'cw') === []) {
                    $waterSourceHexSet[$pwh] = true;
                }
            }
        }
        $waterSourceHexes = array_keys($waterSourceHexSet);

        // Step 1: Land Movement
        $movedCount = 0;
        $poisoned = [];
        foreach ($movableIds as $uid) {
            if ($movedCount >= self::MAX_UNIT_MOVES_PER_PHASE) {
                break;
            }
            $u = $state->unit($uid);
            if ($u === null || empty($u['hex']) || ($u['status'] ?? '') !== 'active') {
                continue;
            }

            $curHex = (string) $u['hex'];
            if (isset($guard[$uid])) {
                continue;
            }
            // Water-Survival Retreat Doctrine (§52.5): thirsty foot units march to nearest oasis/well/water-dump to survive!
            $isThirstyFoot = empty($u['motorized'])
                && (!empty($u['dehydrated']) || (int) ($u['water_shortage_stages'] ?? 0) >= 1)
                && !isset($waterSourceHexSet[$curHex])
                && $waterSourceHexes !== [];
            $curInfo = $map->hex($curHex);
            $curTerr = strtolower((string) ($curInfo['terrain'] ?? ''));
            $curSett = strtolower((string) ($curInfo['settlement'] ?? ''));
            if ($curTerr === 'oasis' || $curSett === 'major-city') {
                $isThirstyFoot = false;
            }

            $adjEnemies = $state->adjacentEnemyUnits($map, $curHex, $side);
            if ($adjEnemies && $posture !== 'withdraw' && !($hold && $isThirstyFoot)) {
                continue;
            }
            if ($hold && !$isThirstyFoot && (($u['cohesion'] ?? 0) < -2
                || $this->minDistanceToAny($map, $curHex, $spottedEnemyHexes) <= 2)) {
                continue;
            }

            $isFastFlanker = ($phase === 'exploit' && !empty($u['motorized'])) || in_array($u['unit_type'] ?? '', ['tank', 'recce', 'armor'], true) || ($u['unit_class'] ?? '') === 'armor';
            $cutoffs = [];
            $besieging = $siege && !$isThirstyFoot && $map->distance($curHex, 'C4807') <= 18;
            $pressPerimeter = $besieging && !$isFastFlanker && in_array($u['unit_type'], ['infantry', 'artillery'], true);
            if ($isFastFlanker && !$isThirstyFoot && $posture !== 'withdraw' && $roadCuts) {
                if ($besieging) {
                    $cutoffs = $roadCuts['C4807'] ?? [];
                } elseif ($axis === 'flank_encircle') {
                    $nearest = $this->minDistanceToAny($map, $curHex, $enemyPortHexes);
                    foreach ($enemyPortHexes as $port) {
                        if ($map->distance($curHex, $port) === $nearest) {
                            $cutoffs = $roadCuts[$port] ?? [];
                            break;
                        }
                    }
                }
            }
            // Choose movement goal: thirsty foot units seek water first; otherwise offensive drives on spotted enemies or enemy-held VP objectives!
            if ($isThirstyFoot) {
                $goalHexes = $waterSourceHexes;
            } elseif ($posture === 'withdraw') {
                $goalHexes = [$rearAnchor];
            } elseif (in_array($phase, ['stockpile', 'breakthrough'], true) && !empty($dir['schwerpunkt_hex'])) {
                $goalHexes = [$dir['schwerpunkt_hex']];
                $cutoffs = $pressPerimeter = false;
                if ($phase === 'stockpile' && $map->distance($curHex, $goalHexes[0]) <= 2) {
                    continue;
                }
            } elseif ($pressPerimeter && $perimeter) {
                $goalHexes = array_keys($perimeter);
            } elseif ($cutoffs) {
                $goalHexes = array_keys($cutoffs);
            } elseif ($posture === 'offensive') {
                $goalHexes = ($spottedEnemyHexes !== [] && $this->minDistanceToAny($map, $curHex, $spottedEnemyHexes) <= 22)
                    ? $spottedEnemyHexes
                    : $advanceTargets;
            } else {
                $goalHexes = ($spottedEnemyHexes !== [] && $this->minDistanceToAny($map, $curHex, $spottedEnemyHexes) <= 14)
                    ? $spottedEnemyHexes
                    : $advanceTargets;
            }
            if ($goalHexes === []) {
                continue;
            }

            $currentDist = $this->minDistanceToAny($map, $curHex, $goalHexes);
            $openPort = isset($enemyPortHexSet[$goalHexes[0]]) && !isset($visibleEnemies[$goalHexes[0]]);
            if ($currentDist <= (($cutoffs || $pressPerimeter || $openPort) ? 0 : 1) && $posture !== 'withdraw' && !$isThirstyFoot) {
                continue;
            }

            // Spend the poisoning CP before computing legal paths.
            if ($posture === 'withdraw' && count($poisoned) < 2 && !isset($poisoned[$curHex])
                && in_array($curSett, ['village', 'town', 'bir'], true) && !in_array($curTerr, ['oasis', 'major-city'], true)
                && ($state->logistics()['wells'][$curHex]['status'] ?? '') !== 'poisoned'
                && ($u['cpa_used'] ?? 0) + 1 <= ($u['cpa_base'] ?? 10)) {
                $run(['type' => 'poison_well', 'side' => $side, 'unit_id' => $uid, 'hex' => $curHex]);
                $poisoned[$curHex] = true;
            }
            $legal = $this->movement->legalMoves($state, $map, $data, $uid);
            if ($legal === []) {
                continue;
            }

            $bestDest = null;
            $bestScore = -1e9;
            $unitFuel = (float) ($u['supplies']['fuel'] ?? 0.0);
            $fullLog = !empty($state->rulesOptions()['full_logistics']);

            foreach ($legal as $destHex => $moveInfo) {
                // Respect excess-CP discipline unless high risk tolerance
                if (!$allowExcessCp && (int) ($moveInfo['excess_cp'] ?? 0) > 0) {
                    continue;
                }
                if ((int) ($moveInfo['excess_cp'] ?? 0) > 4) {
                    continue;
                }
                // Avoid fuel-short moves in full logistics
                if ($fullLog && in_array('fuel_needed', $moveInfo['warnings'] ?? [], true)) {
                    $dumpFuel = $this->hexDumpFuel($state, $curHex);
                    if (($unitFuel + $dumpFuel) < (float) ($moveInfo['fuel_needed'] ?? 0.0)) {
                        continue;
                    }
                }
                // Avoid minefield risk unless high risk
                if ($risk !== 'high' && in_array('minefield_risk', $moveInfo['warnings'] ?? [], true)) {
                    continue;
                }
                // Avoid salt-marsh off-road
                $destInfo = $map->hex($destHex);
                if (($destInfo['terrain'] ?? '') === 'salt-marsh') {
                    continue;
                }

                $destDist = $this->minDistanceToAny($map, $destHex, $goalHexes);
                if ($phase === 'stockpile' && $destDist < 2 && !$isThirstyFoot && !$openPort) {
                    continue;
                }
                $progress = $currentDist - $destDist;
                if ($progress <= 0) {
                    continue;
                }

                $score = ($progress * 10.0) - ((float) ($moveInfo['cp_cost'] ?? 0.0) * 0.25) - ((float) ($moveInfo['breakdown_points'] ?? 0.0) * 0.15);

                // Anti-piecemeal & force concentration: penalize weak lone units charging unsupported into enemy ZOC,
                // and reward advancing with / adjacent to friendly combat support!
                $unitSpVal = $state->unitStrength($uid);
                $friendlyInDest = $state->unitsInHex($destHex, $side, true);
                $hasFriendlySupport = $friendlyInDest !== [];
                $destAdjFriendly = 0;
                $destAdjEnemy = 0;
                $destOnRoad = false;
                foreach ($map->neighbors($destHex) as $nb) {
                    $nh = (string) ($nb['hex'] ?? '');
                    if ($nh === '') {
                        continue;
                    }
                    if (!$destOnRoad && in_array('road', $nb['features'] ?? [], true)) {
                        $destOnRoad = true;
                    }
                    if ($nh !== $curHex && $state->unitsInHex($nh, $side, true) !== []) {
                        $hasFriendlySupport = true;
                        $destAdjFriendly++;
                    }
                    if ($state->enemyUnitsInHex($nh, $side) !== []) {
                        $destAdjEnemy++;
                    }
                }
                if ($hasFriendlySupport) {
                    $score += 3.0;
                }
                // Via Balbia road march bonus for long-range operational redeployment (>8 hexes from target)
                if ($destOnRoad && ($currentDist > 8 || $axis === 'coastal_push')) {
                    $score += $axis === 'coastal_push' ? 4.0 : 2.5;
                }
                if ($pressPerimeter && isset($perimeter[$destHex])) {
                    $score += 9.5;
                }
                // Armored/recce desert flanking & encirclement bonus when attacking
                if ($isFastFlanker && !$isThirstyFoot && $posture !== 'withdraw' && !$hold) {
                    if ($besieging && $cutoffs && ($destDist === 0 || $map->hex($destHex)['global_col'] < $curInfo['global_col'])) {
                        $score += 10.5;
                    } elseif (isset($cutoffs[$destHex])) {
                        $score += 10.0;
                    }
                    $dTerr = strtolower((string) ($destInfo['terrain'] ?? 'clear'));
                    if (in_array($dTerr, ['clear', 'gravel', 'desert'], true)) {
                        $score += $axis === 'flank_encircle' ? 7.5 : 1.5;
                    }
                    // Double-envelopment bonus: hex adjacent to enemy AND supported by another friendly angle
                    if ($destAdjEnemy > 0 && $destAdjFriendly > 0) {
                        $score += $axis === 'flank_encircle' ? 7.5 : 5.0;
                    }
                }
                if ($hold && !$isThirstyFoot && !empty($moveInfo['enters_zoc'])) {
                    continue;
                }
                if (!empty($moveInfo['enters_zoc'])) {
                    if ($posture === 'defensive') {
                        $score -= 4.5;
                    }
                    if (!$hasFriendlySupport && $unitSpVal <= 5) {
                        $score -= 14.0; // Avoid piecemeal suicide into enemy ZOC without support
                    }
                }
                if (($destInfo['settlement'] ?? null) === 'major-city' || ($destInfo['terrain'] ?? '') === 'rough') {
                    $score += 1.5;
                }
                $focusHex = $dir['schwerpunkt_hex'] ?? null;
                if ($focusHex && !$hold && !$isThirstyFoot && $posture !== 'withdraw') {
                    $score += 2.5 * ($map->distance($curHex, $focusHex) - $map->distance($destHex, $focusHex));
                }
                // Coordinated Coastal Siege & Port Capture Bonus when attacking: focus on nearest enemy VP port (e.g., Tobruk C4807!)
                if (!$isThirstyFoot && $posture !== 'withdraw' && $axis === 'fortress_storm' && $enemyPortHexes !== []) {
                    if (isset($enemyPortHexSet[$destHex])) {
                        $score += 12.0; // Seize undefended/vacated VP port immediately!
                    } else {
                        $curPortDist = $this->minDistanceToAny($map, $curHex, $enemyPortHexes);
                        $destPortDist = $this->minDistanceToAny($map, $destHex, $enemyPortHexes);
                        if ($curPortDist <= 14 && $destPortDist < $curPortDist) {
                            $score += ($destPortDist <= 1) ? 10.0 : 4.5;
                        }
                    }
                }

                if ($score > $bestScore || ($score === $bestScore && ($bestDest === null || strcmp($destHex, $bestDest) < 0))) {
                    $bestScore = $score;
                    $bestDest = $destHex;
                }
            }

            if ($bestDest !== null) {
                $path = $legal[$bestDest]['path'] ?? [$curHex, $bestDest];
                $res = $run([
                    'type' => 'move_unit',
                    'side' => $side,
                    'unit_id' => $uid,
                    'path' => $path,
                ]);
                if (!empty($res['ok'])) {
                    $movedCount++;
                }
            }
        }

        // Step 1b: Escort Rommel (unit:de:rommel) onto the leading active German armored/panzer HQ
        if ($side === 'axis') {
            $this->escortRommel($state, $data, $map, $objectiveHexes, $run);
        }

        // Refresh FoW spotting after movement
        FogOfWar::refreshSpotting($state, $map);

        // Step 2: Combat Resolution (Barrage -> Anti-Armor -> Close Assault)
        $this->planCombatForSide($state, $data, $map, $side, $posture, $dir, $axis, $run);
    }

    private function planCombatForSide(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        string $posture,
        array $dir,
        string $axis,
        callable $run
    ): void {
        // Group adjacent legal targets across all active combat units of $side
        $barrageByHex = [];
        $aaByHex = [];
        $assaultByHex = [];

        $units = $state->units();
        ksort($units);
        foreach ($units as $uid => $u) {
            if (($u['side'] ?? '') !== $side || empty($u['hex']) || ($u['status'] ?? '') !== 'active') {
                continue;
            }
            if (!$state->isCombatUnit($u)) {
                continue;
            }
            if ($axis === 'consolidate_front' && ($u['cohesion'] ?? 0) < -2) {
                continue;
            }
            $targets = $this->combat->legalTargets($state, $map, $data, $uid);
            foreach ($targets['barrage'] as $t) {
                $barrageByHex[$t['hex']][] = $uid;
            }
            foreach ($targets['anti_armour'] as $t) {
                $aaByHex[$t['hex']][] = $uid;
            }
            foreach ($targets['close_assault'] as $t) {
                if (empty($u['dehydrated'])) {
                    $assaultByHex[$t['hex']][] = $uid;
                }
            }
        }

        // 2a. Preparatory Artillery Barrages (§12): prioritize hexes we are about to Close Assault (combined arms!) & enemy ports
        $enemyPortSet = [];
        foreach (($state->logistics()['ports'] ?? []) as $p) {
            if (($p['side'] ?? '') !== $side && !empty($p['hex'])) {
                $enemyPortSet[(string) $p['hex']] = true;
            }
        }
        $barrageKeys = array_keys($barrageByHex);
        usort($barrageKeys, static function (string $a, string $b) use ($assaultByHex, $barrageByHex, $enemyPortSet): int {
            $sa = (isset($assaultByHex[$a]) ? 100 : 0) + (isset($enemyPortSet[$a]) ? 50 : 0) + count($barrageByHex[$a]);
            $sb = (isset($assaultByHex[$b]) ? 100 : 0) + (isset($enemyPortSet[$b]) ? 50 : 0) + count($barrageByHex[$b]);
            return ($sb <=> $sa) ?: strcmp($a, $b);
        });
        $focusHex = $dir['schwerpunkt_hex'] ?? '';
        if (isset($barrageByHex[$focusHex])) {
            $barrageKeys = array_unique([$focusHex, ...$barrageKeys]);
        }
        $barragedHexes = [];
        foreach ($barrageKeys as $targetHex) {
            $firerIds = $barrageByHex[$targetHex];
            $enemies = $state->enemyUnitsInHex($targetHex, $side);
            if ($enemies === []) {
                continue;
            }
            $validFirers = array_values(array_filter(
                $firerIds,
                static fn (string $id): bool => ($state->unit($id)['status'] ?? '') === 'active'
            ));
            if ($validFirers === []) {
                continue;
            }
            $res = $run([
                'type' => 'attack_barrage',
                'side' => $side,
                'unit_ids' => array_slice($validFirers, 0, 5),
                'target_hex' => $targetHex,
            ]);
            if (!empty($res['ok'])) {
                $barragedHexes[$targetHex] = true;
            }
        }

        // 2b. Anti-Armour Fire (§14) against hexes containing enemy armor/mechanized targets
        ksort($aaByHex);
        foreach ($aaByHex as $targetHex => $attIds) {
            $enemies = $state->enemyUnitsInHex($targetHex, $side);
            if ($enemies === []) {
                continue;
            }
            $hasArmoredTarget = false;
            foreach ($enemies as $eu) {
                if (($eu['unit_class'] ?? '') === 'armor' || ($eu['unit_type'] ?? '') === 'tank' || ($eu['unit_type'] ?? '') === 'recce') {
                    $hasArmoredTarget = true;
                    break;
                }
            }
            if (!$hasArmoredTarget) {
                continue;
            }
            $validAtt = array_values(array_filter(
                $attIds,
                static fn (string $id): bool => ($state->unit($id)['status'] ?? '') === 'active'
            ));
            if ($validAtt === []) {
                continue;
            }
            $run([
                'type' => 'attack_anti_armor',
                'side' => $side,
                'unit_ids' => array_slice($validAtt, 0, 4),
                'target_hex' => $targetHex,
            ]);
        }

        // 2c. Close Assaults (§15): prioritize barraged targets, enemy ports, and strongest odds (up to 8 assaults/phase)
        if ($posture === 'withdraw') {
            return;
        }
        $assaultKeys = array_keys($assaultByHex);
        usort($assaultKeys, static function (string $a, string $b) use ($barragedHexes, $enemyPortSet, $assaultByHex): int {
            $sa = (isset($barragedHexes[$a]) ? 100 : 0) + (isset($enemyPortSet[$a]) ? 60 : 0) + (count($assaultByHex[$a]) * 5);
            $sb = (isset($barragedHexes[$b]) ? 100 : 0) + (isset($enemyPortSet[$b]) ? 60 : 0) + (count($assaultByHex[$b]) * 5);
            return ($sb <=> $sa) ?: strcmp($a, $b);
        });
        if (isset($assaultByHex[$focusHex])) {
            $assaultKeys = array_unique([$focusHex, ...$assaultKeys]);
        }
        $assaultsDone = 0;
        foreach ($assaultKeys as $targetHex) {
            $attIds = $assaultByHex[$targetHex];
            if ($assaultsDone >= 8) {
                break;
            }
            $enemies = $state->enemyUnitsInHex($targetHex, $side);
            if ($enemies === []) {
                continue;
            }

            $storm = ($axis === 'fortress_storm' || $dir['assault_doctrine'] === 'fortress_storm' || ($side === 'cw' && $posture === 'offensive' && $targetHex === 'C4807'))
                && isset($enemyPortSet[$targetHex], $barragedHexes[$targetHex]);
            $validAtt = [];
            $attRaw = 0;
            foreach ($attIds as $aid) {
                $au = $state->unit($aid);
                if ($au === null || ($au['status'] ?? '') !== 'active' || !empty($au['dehydrated'])) {
                    continue;
                }
                if ((float) ($au['supplies']['ammo'] ?? 0.0) <= 0.0 && !empty($state->rulesOptions()['full_logistics'])) {
                    continue;
                }
                $sp = $state->unitStrength($aid);
                $off = (int) ($au['ratings']['close_assault_offence'] ?? 0);
                if ($sp > 0 && $off > 0) {
                    $validAtt[] = $aid;
                    $attRaw += $sp * $off;
                    if (count($validAtt) >= ($storm ? 8 : 5)) {
                        break;
                    }
                }
            }
            if ($validAtt === [] || $attRaw <= 0) {
                continue;
            }

            // Estimate defender strength using FoW-visible info (pinned status / spotted class)
            $defEst = 0;
            $allPinned = true;
            foreach ($enemies as $eu) {
                if (($eu['status'] ?? 'active') !== 'pinned') {
                    $allPinned = false;
                }
                $estSp = (int) ($eu['strength_points'] ?? 4);
                $estDef = (int) ($eu['ratings']['close_assault_defence'] ?? 2);
                $defEst += max(2, $estSp * max(1, $estDef));
            }

            $isEnemyPort = isset($enemyPortSet[$targetHex]);
            $wasBarraged = isset($barragedHexes[$targetHex]);
            $actualRatio = $defEst > 0 ? ($attRaw / $defEst) : 99.0;
            $effectiveMinRatio = $dir['min_attack_odds'];
            if ($dir['frontline_aggression'] < 50 && !$allPinned) {
                $effectiveMinRatio = min(3.0, $effectiveMinRatio + (50 - $dir['frontline_aggression']) / 100);
            }
            if ($dir['assault_doctrine'] === 'attrition_barrage' && !$wasBarraged && !$allPinned) {
                $effectiveMinRatio = min(3.0, $effectiveMinRatio + 0.4);
            }
            if ($dir['assault_doctrine'] === 'armored_flank' && $isEnemyPort && !$wasBarraged) {
                $effectiveMinRatio = max(2.5, $effectiveMinRatio);
            }

            if ($isEnemyPort && ($dir['sector_threats'][$targetHex] ?? 0) >= 8 && !$wasBarraged) {
                continue;
            }
            if (($dir['campaign_phase'] ?? '') === 'breakthrough' && $isEnemyPort && $targetHex !== $focusHex) {
                continue;
            }
            if ($actualRatio >= $effectiveMinRatio) {
                $isProbe = ($posture !== 'offensive' && !$isEnemyPort && $attRaw < ($defEst * 1.5));
                $res = $run([
                    'type' => 'attack_close_assault',
                    'side' => $side,
                    'unit_ids' => $validAtt,
                    'target_hex' => $targetHex,
                    'options' => [
                        'probe' => $isProbe,
                        'advance_after_combat' => $axis !== 'consolidate_front' && ($posture === 'offensive' || $isEnemyPort || $actualRatio >= 1.5),
                        'barraged_this_segment' => $wasBarraged,
                    ],
                ]);
                if (!empty($res['ok'])) {
                    $assaultsDone++;
                }
            }
        }
    }

    private function planAxisCoastalShipping(GameState $state, DataLoader $data, MapGraph $map, callable $run): void
    {
        if (!CommandDispatcher::isCommandAllowedInPhase('coastal_ship_move', $state->phase())) {
            return;
        }
        $ports = $state->logistics()['ports'] ?? [];
        $ships = $data->table('axis-coastal-ships')['rows'];
        $weights = $data->table('equivalent-weights')['supply_tons'];
        $voyages = 0;
        foreach (['tobruk', 'bardia', 'derna', 'benghazi'] as $to) {
            $port = $ports[$to] ?? [];
            if (($port['side'] ?? '') !== 'axis' || $this->logistics->effectivePortTonnage($port, $data) <= 0) {
                continue;
            }
            foreach (['fuel' => 600, 'stores' => 150] as $type => $target) {
                $dumps = $state->logistics()['dumps'] ?? [];
                $need = $target - ($dumps['port:' . $to][$type] ?? 0);
                if ($need <= 0 || !isset($ships[$voyages])) {
                    continue;
                }
                $ship = $ships[$voyages];
                [$num, $den] = array_pad(explode('/', (string) $weights[$type]), 2, 1);
                foreach (['tripoli', 'benghazi', 'derna'] as $from) {
                    if ($from === $to || ($ports[$from]['side'] ?? '') !== 'axis'
                        || ($from === 'derna' && $to === 'benghazi')) {
                        continue;
                    }
                    $hex = $ports[$from]['hex'];
                    $distance = $hex === 'tripoli' ? 25 : $map->distance($hex, $port['hex']);
                    if (5 + $distance + 5 > 50) {
                        continue;
                    }
                    $stock = $hex === 'tripoli' ? INF : 0;
                    foreach ($dumps as $dump) {
                        if (($dump['hex'] ?? '') === $hex && ($dump['side'] ?? '') === 'axis'
                            && ($dump['type'] ?? 'real') !== 'dummy') {
                            $stock += $dump[$type] ?? 0;
                        }
                    }
                    $points = min($need, $stock, floor($ship['capacity_tons'] * $den / $num));
                    if ($points <= 0) {
                        continue;
                    }
                    $run(['type' => 'coastal_ship_move', 'side' => 'axis', 'ship_id' => $ship['id'],
                        'from_port' => $from, 'to_port' => $to, 'supply_type' => $type, 'points' => $points]);
                    if (++$voyages === 2) {
                        return;
                    }
                    break;
                }
            }
        }
    }

    private function planEngineeringAndWells(GameState $state, DataLoader $data, MapGraph $map, string $side, string $posture, callable $run): void
    {
        $stage = $state->turn() . ':' . $state->opstage();
        $table = $data->table('construction', true);
        $mine = array_column($table['rows'], null, 'item')['real-minefield'];
        $cost = $mine['supplies'];
        if (($state->weather()['condition'] ?? '') === 'hot') {
            $cost['water'] = ($cost['water'] ?? 0) + ($table['hot_weather_extra_water'] ?? 10);
        }
        $recent = array_keys($state->toArray()['ai_directives'][$side]['recent_port_captures'] ?? []);
        $layMines = $recent || in_array($posture, ['defensive', 'consolidate'], true);
        $occupied = $state->markers()['minefields'] ?? [];
        foreach ($state->markers()['construction'] ?? [] as $project) {
            if (str_ends_with($project['item'] ?? '', 'minefield')) {
                $occupied[$project['hex']] = true;
            }
        }
        $units = $state->units();
        if ($recent) {
            $near = [];
            foreach ($recent as $hex) {
                foreach ($map->neighbors($hex) as $edge) {
                    $near[$edge['hex']] = true;
                }
            }
            uasort($units, static fn ($a, $b) => isset($near[$b['hex']]) <=> isset($near[$a['hex']]));
        }
        foreach ($units as $uid => $u) {
            $hex = $u['hex'] ?? '';
            if (($u['side'] ?? '') !== $side || ($u['status'] ?? '') !== 'active' || !$map->hasHex($hex)) {
                continue;
            }
            $base = ['side' => $side, 'unit_id' => $uid, 'hex' => $hex];
            $well = $state->logistics()['wells'][$hex] ?? [];
            if (($well['status'] ?? '') === 'poisoned' && ($well['sweeten_stage'] ?? '') !== $stage
                && ($u['cpa_used'] ?? 0) + 5 <= ($u['cpa_base'] ?? 10)) {
                $run(['type' => 'sweeten_well'] + $base);
            }
            if (($u['unit_type'] ?? '') !== 'engineer') {
                continue;
            }
            foreach ($state->logistics()['ports'] ?? [] as $id => $port) {
                if ($port['hex'] === $hex && $port['side'] === $side && ($port['blockship_penalty'] ?? 0) > 0) {
                    $run(['type' => 'build_engineering', 'kind' => 'clear_harbour', 'port_id' => $id] + $base);
                    continue 2;
                }
            }
            $info = $map->hex($hex);
            if (!$layMines || !empty($u['constructing']) || isset($occupied[$hex])
                || !in_array($info['terrain'], ['clear', 'gravel', 'rough'], true)
                || ($info['settlement'] ?? '') === 'major-city' || $state->isInEnemyZoc($map, $hex, $side, true)
                || !$state->hasEngineerInHex($hex, $side, false)) {
                continue;
            }
            if (!empty($state->rulesOptions()['full_logistics'])) {
                foreach ($cost as $resource => $amount) {
                    if (($u['supplies'][$resource] ?? 0) < $amount) {
                        continue 2;
                    }
                }
            }
            $run(['type' => 'build_engineering', 'side' => $side, 'unit_id' => $uid, 'item' => 'real-minefield']);
            $layMines = false;
        }
    }

    // Pool names include both generic scenario stocks and individual production chart items.
    private const array REPLACEMENT_POOLS = [
        'infantry' => ['infantry'],
        'tank' => ['tank', 'armor', 'armour', 'sherman', 'grant', 'churchill', 'stuart', 'valentine', 'matilda',
            'crusader-3', 'crusader-2', 'crusader-1', 'a13-cruiser', 'a10-cruiser', 'a9-cruiser', 'mark-vi-light',
            'pziv-f2-special', 'pziii-j-special', 'pziv-e', 'pziv-d', 'pziii-h', 'pziii-e', 'pzii',
            'ca-m-14-41', 'ca-m-13-40', 'ca-l6-40', 'cv-l3-or-cv-33-35'],
        'artillery' => ['artillery', '25-pounder', '4-5-inch-gun', '5-5-inch-howitzer', '155mm-howitzer',
            '7-5cm-ig18', '10-5cm-k18', '15cm-sfh18', '15cm-sig33', '15cm-k18', '17cm-k18', '21cm-mrs18',
            'sp-10-5cm', '65-17-gun', '75-27-gun', '75-18-howitzer', '100-17-howitzer', '105-28-gun',
            'semovente-75-18', '149-13-howitzer', 'para-art', '149mm-fr', '155mm-rimailho-fr'],
        'anti-tank' => ['anti-tank', '6-pounder', '2-pounder', '17-pounder', 'sp-6-pounder', '5cm-pak38',
            '2-8cm-spzb41', '7-62cm-pak-r', 'marder-iii', '47-32-mod-37'],
        'recce' => ['recce', 'armoured-recce', 'armed-recce'],
    ];

    private function planStrategicProductionOrders(GameState $state, DataLoader $data, string $side, string $focus, callable $run): void
    {
        $turn = $state->turn();
        $prod = $state->logistics()['production'][$side] ?? [];
        if ($state->opstage() !== 1 || !empty($prod['turn_orders'][$turn])
            || !CommandDispatcher::isCommandAllowedInPhase('plan_production', $state->phase())) {
            return;
        }
        $table = $data->table($side === 'cw' ? 'cw-production' : 'axis-replacement-pool', true);
        $rows = [];
        foreach ($side === 'cw' ? ['chart'] : ['trucks', 'german', 'italian'] as $group) {
            foreach ($table[$group]['rows'] as $row) {
                // Dispatcher selects the first matching key, including duplicate infantry rows.
                $rows[$row['item']] ??= $row;
            }
        }
        $forbidden = $table['italian']['no_replacements_for'] ?? [];
        $trucks = $turn % 2 ? ['medium', 'light'] : ['light', 'medium'];
        $priorities = $side === 'cw'
            ? [['25-pounder'], ['armoured-recce'], ['6-pounder', '2-pounder', '17-pounder'], self::REPLACEMENT_POOLS['tank']]
            : [['infantry'], self::REPLACEMENT_POOLS['tank'], $trucks, ['75-27-gun', '100-17-howitzer', '75-18-howitzer']];
        // Rotate the lead requirement so three slots also cover armour and transport over time.
        $offset = $turn % count($priorities);
        $preferred = match ($focus) {
            'heavy_armour' => self::REPLACEMENT_POOLS['tank'],
            'anti_tank_artillery' => array_merge(self::REPLACEMENT_POOLS['anti-tank'], self::REPLACEMENT_POOLS['artillery']),
            'trucks' => $trucks,
            default => ['infantry'],
        };
        // Only chart entries are orderable. CW trucks and infantry remain automatic rolls.
        $orders = [];
        foreach (array_merge([$preferred], array_slice($priorities, $offset), array_slice($priorities, 0, $offset)) as $items) {
            foreach ($items as $key) {
                if (!isset($rows[$key]) || in_array($key, $forbidden, true)) {
                    continue;
                }
                $row = $rows[$key];
                $period = array_find($row['periods'] ?? [$row], static fn ($p) =>
                    $turn >= ($p['from_turn'] ?? 1) && $turn <= ($p['to_turn'] ?? 999));
                if ($period === null) {
                    continue;
                }
                $remaining = ($row['total'] ?? $period['total'] ?? 9999) - ($prod['lifetime_used'][$key] ?? 0);
                $limit = $remaining;
                if (($period['max'] ?? 0) > 0) {
                    $limit = $period['max'];
                    $window = match ($period['max_per'] ?? 'turn') {
                        'month' => 4, 'fortnight' => 2, default => 1,
                    };
                    for ($t = max(1, $turn - $window + 1); $t <= $turn; ++$t) {
                        $limit -= $prod['turn_orders'][$t][$key] ?? 0;
                    }
                }
                if (min($remaining, $limit) > 0) {
                    $orders[$key] = min($remaining, $limit, 5);
                    break;
                }
            }
            if (count($orders) === 3) {
                break;
            }
        }
        if ($orders) {
            $run(['type' => 'plan_production', 'side' => $side, 'orders' => $orders]);
        }
    }

    /**
     * Plans truck convoy loading, road/track movement toward forward units/dumps, unloading
     * (strictly obeying §53.25 leapfrogging ban & dump capacity), and forward dump creation.
     *
     * @param array<string, mixed> $dir
     */
    private function planTruckConvoys(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        array $dir,
        callable $run,
        array $config,
        array &$decisions
    ): void {
        $filtered = $this->fow->filter($state, $side, $map);
        $decisions[] = $choice = $this->decisionMaker->decideLogisticsFocus(
            $this->decisionSummary($state, $filtered, $side), $dir, $side, $config);
        $focus = $choice['chosen_id'];
        $supplyPriority = match ($focus) {
            'emergency_water_pasta' => 'water',
            'armored_fuel_push' => 'fuel',
            default => $dir['supply_priority'] ?? 'stores',
        };

        if (!empty($dir['human_issued'])) {
            $supplyPriority = $dir['supply_priority'];
        }
        // 0. Form additional convoys (up to 3 active per side) if rear hubs have supplies
        $this->ensureActiveConvoys($state, $data, $map, $side, $run);

        // 1. Load empty convoys sitting at friendly rear dumps / ports (skip leapfrog-locked dumps!)
        $this->loadIdleConvoys($state, $data, $map, $side, $supplyPriority, false, $run, $focus);

        // 2. Active multi-convoy shuttles: empty convoys return to rear hubs to reload; loaded convoys deliver to frontline!
        $convoys = $state->logistics()['convoys'] ?? [];
        ksort($convoys);
        $stageKey = $state->turn() . ':' . $state->opstage();

        // Find forward friendly combat unit hexes needing supply (strongly prioritize dehydrated / Italian pasta §52.6!)
        $needyHexes = [];
        foreach ($state->units() as $u) {
            if (($u['side'] ?? '') !== $side || empty($u['hex']) || ($u['status'] ?? '') !== 'active') {
                continue;
            }
            $need = 0.0;
            $water = (float) ($u['supplies']['water'] ?? 0.0);
            $fuel = (float) ($u['supplies']['fuel'] ?? 0.0);
            $stores = (float) ($u['supplies']['stores'] ?? 0.0);
            $ammo = (float) ($u['supplies']['ammo'] ?? 0.0);
            if (!empty($u['dehydrated'])) {
                $need += $focus === 'emergency_water_pasta' ? 75.0 : 35.0;
            }
            if (($u['nation'] ?? '') === 'it' && ($u['pasta_fed'] ?? true) === false) {
                $need += $focus === 'emergency_water_pasta' ? 70.0 : 30.0;
            }
            if ($focus === 'armored_fuel_push' && $fuel < 12 && (($u['unit_class'] ?? '') === 'armor'
                || in_array($u['unit_type'] ?? '', ['tank', 'recce'], true))) {
                $need += 45.0;
            }
            if ($water < 10.0) {
                $need += 14.0;
            }
            if (!empty($u['motorized']) && $fuel < 10.0) {
                $need += 14.0;
            }
            if ($stores < 10.0 || (int) ($u['unfed_turns'] ?? 0) > 0) {
                $need += 10.0;
            }
            if ((float) ($u['supplies'][$supplyPriority] ?? 0.0) < 12.0) {
                $need += 8.0;
            }
            if ($ammo < 4.0 && $state->isCombatUnit($u)) {
                $need += 6.0;
            }
            if ($need > 0.0) {
                $h = (string) $u['hex'];
                $needyHexes[$h] = max($needyHexes[$h] ?? 0.0, $need);
            }
        }
        if ($focus === 'armored_fuel_push') {
            foreach ($filtered['logistics']['ports'] ?? [] as $port) {
                $hex = $port['hex'] ?? '';
                if (($port['side'] ?? '') === $side && $map->hasHex($hex) && !str_starts_with($hex, 'M')
                    && !$this->isUnlimitedHub($state, $hex, $side) && $this->hexDumpFuel($state, $hex) < 12) {
                    $needyHexes[$hex] = ($needyHexes[$hex] ?? 0) + 32.0;
                }
            }
        }
        foreach ($dir['recent_port_captures'] ?? [] as $hex => $_) {
            if ($state->unitsInHex($hex, $side) && $this->hexDumpFuel($state, $hex) < 20) {
                $needyHexes[$hex] = 90;
            }
        }
        if (($dir['campaign_phase'] ?? '') === 'stockpile' && !empty($dir['schwerpunkt_hex'])) {
            foreach ($filtered['units'] as $u) {
                $hex = $u['hex'] ?? '';
                if ($u['side'] === $side && $map->hasHex($hex) && $map->distance($hex, $dir['schwerpunkt_hex']) <= 3) {
                    $needyHexes[$hex] = max(60, $needyHexes[$hex] ?? 0);
                }
            }
        }
        $unsafe = array_filter($dir['sector_threats'] ?? [], static fn ($heat) => $heat >= 8);
        arsort($needyHexes);
        $targetHexList = array_keys($needyHexes);

        // Identify stocked rear source hubs (ports / railhead / dumps with >= 40 total supplies and not leapfrog-locked)
        $rearHubHexes = $this->findStockedSupplyHubHexes($state, $map, $side, $stageKey);

        $truckSpecs = $this->indexTruckSpecs($data);
        $weather = $state->weather();

        foreach ($convoys as $cid => $convoy) {
            $convoy = $state->logistics()['convoys'][$cid] ?? $convoy;
            if (($convoy['side'] ?? '') !== $side || ($convoy['status'] ?? 'active') === 'abandoned') {
                continue;
            }
            $avoid = empty($convoy['escort']) ? $unsafe : [];
            $curHex = (string) ($convoy['hex'] ?? '');
            if ($curHex === '' || !$map->hasHex($curHex)) {
                continue;
            }

            $cargo = $convoy['cargo'] ?? ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0];
            $totalCargo = (float) ($cargo['fuel'] ?? 0) + (float) ($cargo['water'] ?? 0) + (float) ($cargo['ammo'] ?? 0) + (float) ($cargo['stores'] ?? 0);

            $extendedCpa = $this->convoyExtendedCpa($convoy);
            $cpaUsed = (float) ($convoy['cpa_used'] ?? 0.0);
            $remCpa = $extendedCpa - $cpaUsed;

            // Compute fuel burn rate & round-trip fuel reserve (6 movement blocks = 30 CP!) so convoys never strand dry in the desert
            $fuelRate = 0.0;
            foreach (['light', 'medium', 'heavy'] as $cls) {
                $fuelRate += (int) ($convoy['trucks'][$cls] ?? 0) * (float) ($truckSpecs[$cls]['fuel_consumption'] ?? 1.0);
            }
            $returnFuelReserve = $fuelRate > 0.0 ? max(10.0, ceil($fuelRate * 6.0)) : 0.0;
            $nonFuelCargo = (float) ($cargo['water'] ?? 0.0) + (float) ($cargo['ammo'] ?? 0.0) + (float) ($cargo['stores'] ?? 0.0);
            $deliverableFuel = max(0.0, (float) ($cargo['fuel'] ?? 0.0) - $returnFuelReserve);
            $needsReturnToHub = ($nonFuelCargo < 1.0 && $deliverableFuel < 1.0);

            // 2a. EMPTY / RETURNING CONVOY SHUTTLE: drive back to nearest stocked rear hub using reserved return fuel and reload!
            if ($needsReturnToHub) {
                if ($remCpa < 4.0 || $rearHubHexes === []) {
                    continue;
                }
                $nearestHub = null;
                $bestHubDist = MapGraph::DISCONNECTED_DISTANCE;
                foreach ($rearHubHexes as $hubHex) {
                    if ($hubHex === $curHex) {
                        $nearestHub = null; // Already at a hub
                        break;
                    }
                    $d = $map->distance($curHex, $hubHex);
                    if ($d < $bestHubDist) {
                        $bestHubDist = $d;
                        $nearestHub = $hubHex;
                    }
                }
                if ($nearestHub !== null) {
                    $moveBudget = max(2.0, $remCpa - 2.0);
                    $availFuel = (float) ($cargo['fuel'] ?? 0.0) + $this->hexDumpFuel($state, $curHex);
                    if ($fuelRate > 0.0 && !empty($state->rulesOptions()['full_logistics']) && !$this->isUnlimitedHub($state, $curHex, $side)) {
                        $maxFuelBlocks = (int) floor($availFuel / $fuelRate);
                        $moveBudget = min($moveBudget, max(0.0, $maxFuelBlocks * 5.0));
                    }
                    if ($moveBudget >= 1.0) {
                        $path = $this->findSafeConvoyStepPath($map, $curHex, $nearestHub, $moveBudget, $weather, $avoid);
                        if (count($path) >= 2) {
                            $moveRes = $run([
                                'type' => 'convoy_move',
                                'side' => $side,
                                'convoy_id' => $cid,
                                'path' => $path,
                            ]);
                            if (!empty($moveRes['ok'])) {
                                // Try loading right away if we reached the hub with >= 2 CP left
                                $this->loadIdleConvoys($state, $data, $map, $side, $supplyPriority, false, $run, $focus);
                            }
                        }
                    }
                }
                continue;
            }

            // 2b. LOADED CONVOY DELIVERY: drive toward nearest needy frontline hex
            $destGoal = null;
            $bestGoalScore = -1e9;
            foreach (array_slice($targetHexList, 0, 12) as $tHex) {
                if ($tHex === $curHex || !$map->hasHex($tHex)) {
                    continue;
                }
                $d = $map->distance($curHex, $tHex);
                if ($d >= MapGraph::DISCONNECTED_DISTANCE) {
                    continue;
                }
                $score = ($needyHexes[$tHex] ?? 10.0) - ($d * 1.2);
                if ($score > $bestGoalScore) {
                    $bestGoalScore = $score;
                    $destGoal = $tHex;
                }
            }

            if ($destGoal !== null && $remCpa >= 4.0) {
                $moveBudget = max(2.0, $remCpa - 2.0);
                $availFuel = (float) ($cargo['fuel'] ?? 0.0) + $this->hexDumpFuel($state, $curHex);
                if ($fuelRate > 0.0 && !empty($state->rulesOptions()['full_logistics']) && !$this->isUnlimitedHub($state, $curHex, $side)) {
                    $maxFuelBlocks = (int) floor($availFuel / $fuelRate);
                    $moveBudget = min($moveBudget, max(0.0, $maxFuelBlocks * 5.0));
                }

                if ($moveBudget >= 1.0) {
                    $path = $this->findSafeConvoyStepPath($map, $curHex, $destGoal, $moveBudget, $weather, $avoid);
                    if (count($path) >= 2) {
                        $moveRes = $run([
                            'type' => 'convoy_move',
                            'side' => $side,
                            'convoy_id' => $cid,
                            'path' => $path,
                        ]);
                        if (!empty($moveRes['ok'])) {
                            $convoy = $state->logistics()['convoys'][$cid] ?? $convoy;
                            $curHex = (string) ($convoy['hex'] ?? $curHex);
                            $cpaUsed = (float) ($convoy['cpa_used'] ?? $cpaUsed);
                            $remCpa = $extendedCpa - $cpaUsed;
                            $cargo = $convoy['cargo'] ?? $cargo;
                        }
                    }
                }
            }

            // 2c. UNLOAD AT FORWARD CONSTRUCTED DUMP (creating a constructed dump first if needed so fuel/water aren't blocked by loose-dump 0 caps!)
            if ($remCpa >= 2.0) {
                $dumpId = $this->findConstructedDumpInHex($state, $side, $curHex);
                $isNearNeedy = isset($needyHexes[$curHex]) || ($targetHexList !== [] && $this->minDistanceToAny($map, $curHex, array_slice($targetHexList, 0, 8)) <= 2);
                $carryingFuelOrWater = ((float) ($cargo['fuel'] ?? 0.0) >= 1.0) || ((float) ($cargo['water'] ?? 0.0) >= 1.0);

                if ($dumpId === null && $isNearNeedy && $carryingFuelOrWater) {
                    $dumpId = $this->ensureConstructedDumpForConvoy($state, $data, $map, $side, $cid, $curHex, $cargo, $remCpa, $run);
                    // Refresh convoy state after possible loose stores drop
                    $convoy = $state->logistics()['convoys'][$cid] ?? $convoy;
                    $cpaUsed = (float) ($convoy['cpa_used'] ?? $cpaUsed);
                    $remCpa = $extendedCpa - $cpaUsed;
                    $cargo = $convoy['cargo'] ?? $cargo;
                }

                if ($remCpa >= 2.0) {
                    $unloadCargo = ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0];
                    $hasUnload = false;

                    if ($dumpId !== null) {
                        $dump = $state->logistics()['dumps'][$dumpId] ?? null;
                        if ($dump !== null && ($dump['unloaded_stage'] ?? '') !== $stageKey) {
                            $caps = $this->effectiveDumpCaps($data, $map, $dump, $curHex, true);
                            foreach (['fuel', 'water', 'ammo', 'stores'] as $k) {
                                $amt = (float) ($cargo[$k] ?? 0.0);
                                $room = max(0.0, (float) ($caps[$k] ?? 0.0) - (float) ($dump[$k] ?? 0.0));
                                // Always keep full round-trip return fuel reserve onboard if hex dump lacks fuel so convoy can shuttle back!
                                if ($k === 'fuel' && $returnFuelReserve > 0.0 && !$this->isUnlimitedHub($state, $curHex, $side) && $this->hexDumpFuel($state, $curHex) < $returnFuelReserve) {
                                    $amt = max(0.0, $amt - $returnFuelReserve);
                                }
                                $drop = floor(min($amt, $room));
                                if ($drop >= 1.0) {
                                    $unloadCargo[$k] = $drop;
                                    $hasUnload = true;
                                }
                            }
                        }
                    } elseif ($isNearNeedy) {
                        // Loose dump only holds ammo (<=50) and stores (<=50) per supply-dump-capacity.json
                        $looseId = 'loose:' . $side . ':' . $curHex;
                        $existingLoose = $state->logistics()['dumps'][$looseId] ?? ['ammo' => 0.0, 'stores' => 0.0];
                        foreach (['ammo', 'stores'] as $k) {
                            $room = max(0.0, 50.0 - (float) ($existingLoose[$k] ?? 0.0));
                            $amt = floor(min($room, (float) ($cargo[$k] ?? 0.0)));
                            if ($amt >= 1.0) {
                                $unloadCargo[$k] = $amt;
                                $hasUnload = true;
                            }
                        }
                    }

                    if ($hasUnload) {
                        $run([
                            'type' => 'convoy_unload',
                            'side' => $side,
                            'convoy_id' => $cid,
                            'dump_id' => $dumpId,
                            'cargo' => $unloadCargo,
                        ]);
                    }
                }
            }
        }

        // 3. Create a forward constructed dump if a front-line unit has >= 10 stores and no real dump within 5 hexes
        $this->maybeCreateForwardDump($state, $map, $side, $run);

        // 4. Resupply needy units stacked with or adjacent to friendly dumps (guarded for CommandDispatcher support)
        $this->resupplyNeedyUnits($state, $data, $map, $side, $run, 50);

        if ($side === 'axis') {
            $this->planAxisCoastalShipping($state, $data, $map, $run);
        }
    }

    /**
     * @param array<string, mixed> $dir
     */
    private function planRailAndPipeline(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        array $dir,
        callable $run
    ): void {
        $rr = $state->logistics()['railroad'] ?? [];
        $damaged = array_flip($rr['damaged_hexes'] ?? []);

        if ($side === 'cw') {
            if (!empty($rr['cw_water_hauling_stage'])) {
                return;
            }
            $railhead = (string) ($rr['cw_railhead'] ?? 'D3714');
            $origin = 'E1830'; // Cairo (unlimited Commonwealth supply base per R-026)
            if (!$map->hasHex($railhead) || !$this->logistics->isRailLineIntact($state, $map, $origin, $railhead, 'cw')) {
                return;
            }
            // §54.32: rail never carries water (acts as pipeline); dynamically pick lowest-stock supply at railhead!
            $rhFuel = 0.0;
            $rhStores = 0.0;
            $rhAmmo = 0.0;
            foreach (($state->logistics()['dumps'] ?? []) as $dm) {
                if (($dm['side'] ?? '') === 'cw' && ($dm['hex'] ?? '') === $railhead && ($dm['type'] ?? '') !== 'dummy') {
                    $rhFuel += (float) ($dm['fuel'] ?? 0.0);
                    $rhStores += (float) ($dm['stores'] ?? 0.0);
                    $rhAmmo += (float) ($dm['ammo'] ?? 0.0);
                }
            }
            if ($rhStores < 150.0) {
                $supplyType = 'stores';
            } elseif ($rhAmmo < 80.0) {
                $supplyType = 'ammo';
            } elseif ($rhFuel < 600.0) {
                $supplyType = 'fuel';
            } else {
                $supplyType = (string) ($dir['supply_priority'] ?? 'fuel');
                if ($supplyType === 'water') {
                    $supplyType = 'stores';
                }
            }
            // Respect 1,500-ton CW rail capacity: fuel=0.125t/pt, stores=1t/pt, ammo=4t/pt
            $points = match ($supplyType) {
                'fuel' => 600.0,   // 75t
                'ammo' => 80.0,    // 320t
                default => 200.0,  // 200t stores
            };
            $run([
                'type' => 'rail_transport',
                'side' => 'cw',
                'from_hex' => $origin,
                'to_hex' => $railhead,
                'supply_type' => $supplyType,
                'points' => $points,
            ]);
        } else {
            // Axis rail only if >= 5 controlled rail hexes and active rolling stock lots
            $axisHexes = $rr['axis_controlled_hexes'] ?? [];
            $lots = (int) ($rr['axis_rolling_stock_lots'] ?? 0);
            if (count($axisHexes) >= 5 && $lots > 0) {
                $from = (string) $axisHexes[0];
                $to = (string) $axisHexes[count($axisHexes) - 1];
                if (!isset($damaged[$from]) && !isset($damaged[$to]) && $this->hexDumpFuel($state, $from) >= 50.0) {
                    $run([
                        'type' => 'rail_transport',
                        'side' => 'axis',
                        'from_hex' => $from,
                        'to_hex' => $to,
                        'supply_type' => 'fuel',
                        'points' => 50.0,
                    ]);
                }
            }
        }
    }

    private function planPatrols(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        callable $run
    ): void {
        $weather = $state->weather();
        $cond = (string) ($weather['condition'] ?? 'normal');
        $stormSheets = in_array($cond, ['sandstorm', 'rainstorm'], true) ? ($weather['affected_sheets'] ?? []) : [];

        $units = $state->units();
        ksort($units);
        $usedHexPoints = [];
        $patrolledTargets = [];
        $patrolsSent = 0;

        foreach ($units as $uid => $u) {
            if ($patrolsSent >= 3) {
                break;
            }
            if (($u['side'] ?? '') !== $side || empty($u['hex']) || ($u['status'] ?? '') !== 'active') {
                continue;
            }
            if ((int) ($u['cohesion'] ?? 0) <= -8 || $state->unitStrength($uid) < 1) {
                continue;
            }
            if ((float) ($u['supplies']['ammo'] ?? 0.0) < 1.0 || (float) ($u['supplies']['fuel'] ?? 0.0) < 2.0) {
                continue;
            }

            $uHex = (string) $u['hex'];
            if (($usedHexPoints[$uHex] ?? 0) >= 2) {
                continue;
            }

            $targets = $this->combat->legalTargets($state, $map, $data, $uid)['patrol'] ?? [];
            foreach ($targets as $t) {
                $tHex = (string) ($t['hex'] ?? '');
                if ($tHex === '' || isset($patrolledTargets[$tHex])) {
                    continue;
                }
                if (in_array(substr($tHex, 0, 1), $stormSheets, true)) {
                    continue;
                }
                $res = $run([
                    'type' => 'patrol',
                    'side' => $side,
                    'unit_id' => $uid,
                    'points' => 1,
                    'target_hex' => $tHex,
                ]);
                if (!empty($res['ok'])) {
                    $usedHexPoints[$uHex] = ($usedHexPoints[$uHex] ?? 0) + 1;
                    $patrolledTargets[$tHex] = true;
                    $patrolsSent++;
                    break;
                }
            }
        }
    }

    // =========================================================================
    // INTERNAL LOGISTICS & AIR HELPERS
    // =========================================================================

    private function loadIdleConvoys(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        string $supplyPriority,
        bool $orgPhase,
        callable $run,
        ?string $focus = null
    ): void {
        $convoys = $state->logistics()['convoys'] ?? [];
        $stageKey = $state->turn() . ':' . $state->opstage();
        $truckSpecs = $this->indexTruckSpecs($data);
        ksort($convoys);

        foreach ($convoys as $cid => $convoy) {
            // Re-read dumps on every iteration so earlier convoy loads are reflected immediately
            $dumps = $state->logistics()['dumps'] ?? [];
            if (($convoy['side'] ?? '') !== $side || ($convoy['status'] ?? 'active') === 'abandoned') {
                continue;
            }
            if (!empty($convoy['leapfrog_locked'])) {
                continue;
            }
            $cargo = $convoy['cargo'] ?? ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0];
            $fuelRate = 0.0;
            foreach (['light', 'medium', 'heavy'] as $cls) {
                $fuelRate += (int) ($convoy['trucks'][$cls] ?? 0) * (float) ($truckSpecs[$cls]['fuel_consumption'] ?? 1.0);
            }
            $returnFuelReserve = $fuelRate > 0.0 ? max(10.0, ceil($fuelRate * 6.0)) : 0.0;
            $curNonFuel = (float) ($cargo['water'] ?? 0) + (float) ($cargo['ammo'] ?? 0) + (float) ($cargo['stores'] ?? 0);
            $curFuel = (float) ($cargo['fuel'] ?? 0);
            // Reload empty convoys OR returning convoys carrying only their return fuel buffer!
            if ($curNonFuel >= 1.0 || $curFuel > ($returnFuelReserve + 1.0)) {
                continue;
            }

            $extendedCpa = $this->convoyExtendedCpa($convoy);
            $cpNeeded = $orgPhase ? 0.0 : 2.0;
            if (((float) ($convoy['cpa_used'] ?? 0.0) + $cpNeeded) > $extendedCpa) {
                continue;
            }

            $hex = (string) ($convoy['hex'] ?? '');
            // Find a non-leapfrogged dump in the same hex with supplies
            $sourceDumpId = null;
            $sourceDump = null;
            foreach ($dumps as $did => $dump) {
                if (($dump['side'] ?? '') !== $side || ($dump['hex'] ?? '') !== $hex || ($dump['type'] ?? '') === 'dummy') {
                    continue;
                }
                // §53.25: never load cargo unloaded earlier this OpStage!
                if (($dump['unloaded_stage'] ?? '') === $stageKey && (float) ($dump['unloaded_cp_used'] ?? 0.0) > 0.0) {
                    continue;
                }
                $avail = (float) ($dump['fuel'] ?? 0) + (float) ($dump['water'] ?? 0) + (float) ($dump['ammo'] ?? 0) + (float) ($dump['stores'] ?? 0);
                if ($avail > 0.0) {
                    $sourceDumpId = (string) $did;
                    $sourceDump = $dump;
                    break;
                }
            }

            $unlimited = $this->isUnlimitedHub($state, $hex, $side);
            // §52.23: Major cities, oases, friendly ports, and CW pipeline/railhead provide unlimited water for convoy loading
            $hexInfo = $map->hex($hex);
            $isFriendlyPort = false;
            foreach (($state->logistics()['ports'] ?? []) as $pt) {
                if (($pt['side'] ?? '') === $side && ($pt['hex'] ?? '') === $hex) {
                    $isFriendlyPort = true;
                    break;
                }
            }
            $unlimitedWater = $unlimited
                || strtolower((string) ($hexInfo['terrain'] ?? '')) === 'oasis'
                || strtolower((string) ($hexInfo['settlement'] ?? '')) === 'major-city'
                || $isFriendlyPort
                || $this->logistics->isHexPipelineSupplied($state, $map, $hex, $side);

            if ($sourceDumpId === null || $sourceDump === null) {
                if (!$unlimited && !$unlimitedWater) {
                    continue;
                }
                $sourceDumpId = 'unlimited:' . $hex;
                $sourceDump = [];
            }

            // Compute safe load within 80% of truck lift capacity split across priority & fuel
            $caps = ['ammo' => 0.0, 'fuel' => 0.0, 'stores' => 0.0, 'water' => 0.0];
            foreach (['light', 'medium', 'heavy'] as $cls) {
                $cnt = (int) ($convoy['trucks'][$cls] ?? 0);
                if ($cnt <= 0) {
                    continue;
                }
                $sp = $truckSpecs[$cls]['supply_points'] ?? match ($cls) {
                    'light' => ['ammo' => 2, 'fuel' => 50, 'stores' => 6, 'water' => 40],
                    'medium' => ['ammo' => 4, 'fuel' => 120, 'stores' => 15, 'water' => 100],
                    default => ['ammo' => 8, 'fuel' => 250, 'stores' => 30, 'water' => 200],
                };
                foreach (['ammo', 'fuel', 'stores', 'water'] as $k) {
                    $caps[$k] += $cnt * (float) ($sp[$k] ?? 0.0);
                }
            }

            // Prioritize water (especially for Italian pasta §52.6 & dehydrated units!) + fuel + stores + ammo
            $waterUrgent = ($supplyPriority === 'water');
            if ($focus === null && !$waterUrgent) {
                foreach ($state->units() as $u) {
                    if (($u['side'] ?? '') === $side && ($u['status'] ?? '') === 'active') {
                        if (!empty($u['dehydrated']) || ($u['water_shortage_stages'] ?? 0) > 0
                            || (($u['nation'] ?? '') === 'it' && ($u['pasta_fed'] ?? true) === false)) {
                            $waterUrgent = true;
                            break;
                        }
                    }
                }
            }
            // Organisation preloads before the truck decision. Use the standing supply order until then.
            $loadFocus = $focus ?? ($waterUrgent ? 'emergency_water_pasta'
                : ($supplyPriority === 'fuel' ? 'armored_fuel_push' : 'balanced_sustainment'));
            $shares = match ($loadFocus) {
                'emergency_water_pasta' => ['water' => 0.50, 'fuel' => 0.22, 'stores' => 0.10, 'ammo' => 0.06],
                'armored_fuel_push' => ['fuel' => 0.48, 'water' => 0.20, 'stores' => 0.12, 'ammo' => 0.08],
                default => ['fuel' => 0.30, 'water' => 0.26, 'stores' => 0.18, 'ammo' => 0.14],
            };

            $load = ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0];
            // Account for any existing return fuel already onboard so we never exceed lift capacity (§54.2)
            $usedFrac = ($caps['fuel'] > 0.0 && $curFuel > 0.0) ? min(0.85, $curFuel / $caps['fuel']) : 0.0;
            $fracRemaining = max(0.0, 0.88 - $usedFrac);
            $order = $waterUrgent
                ? ['water', 'fuel', 'stores', 'ammo']
                : array_values(array_unique([$supplyPriority, 'fuel', 'water', 'stores', 'ammo']));
            foreach ($order as $k) {
                if ($fracRemaining <= 0.04 || $caps[$k] <= 0.0) {
                    continue;
                }
                if ($k === 'water' && $unlimitedWater) {
                    $avail = $caps['water'];
                } else {
                    $avail = $unlimited ? $caps[$k] : (float) ($sourceDump[$k] ?? 0.0);
                }
                if ($avail <= 0.0) {
                    continue;
                }
                $share = min($fracRemaining, (float) ($shares[$k] ?? 0.20));
                $want = floor(min($avail, $caps[$k] * $share));
                // Ensure convoy always departs with at least enough fuel for round-trip shuttle!
                if ($k === 'fuel' && $returnFuelReserve > 0.0 && ($curFuel + $want) < ($returnFuelReserve * 1.5)) {
                    $needExtra = ceil(($returnFuelReserve * 1.5) - $curFuel);
                    $maxByFrac = floor($caps['fuel'] * min($fracRemaining, 0.45));
                    $want = floor(min($avail, max($want, min($needExtra, $maxByFrac))));
                }
                if ($want >= 1.0) {
                    $load[$k] = $want;
                    $fracRemaining -= ($want / $caps[$k]);
                }
            }

            if (array_sum($load) >= 1.0) {
                $run([
                    'type' => 'convoy_load',
                    'side' => $side,
                    'convoy_id' => $cid,
                    'dump_id' => $sourceDumpId,
                    'cargo' => $load,
                ]);
            }
        }
    }

    private function maybeCreateForwardDump(GameState $state, MapGraph $map, string $side, callable $run): void
    {
        $realDumpHexes = [];
        $realDumpHexSet = [];
        foreach (($state->logistics()['dumps'] ?? []) as $dump) {
            if (($dump['side'] ?? '') === $side && ($dump['type'] ?? '') === 'real' && !empty($dump['hex'])) {
                $dh = (string) $dump['hex'];
                $realDumpHexes[] = $dh;
                $realDumpHexSet[$dh] = true;
            }
        }
        $friendlyPortHexSet = [];
        foreach (($state->logistics()['ports'] ?? []) as $p) {
            if (($p['side'] ?? '') === $side && !empty($p['hex']) && $map->hasHex((string) $p['hex'])) {
                $friendlyPortHexSet[(string) $p['hex']] = true;
            }
        }

        // Only create at most 1 forward dump per OpStage if needed (prioritize newly captured ports/settlements!)
        $units = $state->units();
        $candidates = [];
        foreach ($units as $uid => $u) {
            if (($u['side'] ?? '') !== $side || ($u['status'] ?? '') !== 'active' || empty($u['hex'])) {
                continue;
            }
            $hex = (string) $u['hex'];
            if (in_array(strtolower($hex), ['tunis', 'gabes', 'tripoli', 'tripolitania'], true) || isset($realDumpHexSet[$hex])) {
                continue;
            }
            if ((float) ($u['supplies']['stores'] ?? 0.0) < 10.0) {
                continue;
            }
            $isPort = isset($friendlyPortHexSet[$hex]);
            $nearestDump = $this->minDistanceToAny($map, $hex, $realDumpHexes);
            if ($isPort || ($nearestDump >= 4 && $nearestDump < MapGraph::DISCONNECTED_DISTANCE)) {
                $candidates[] = ['uid' => (string) $uid, 'hex' => $hex, 'prio' => ($isPort ? 1000 : 0) + min(50, $nearestDump)];
            }
        }
        usort($candidates, static fn (array $a, array $b): int => ($b['prio'] <=> $a['prio']) ?: strcmp($a['uid'], $b['uid']));
        foreach ($candidates as $c) {
            $res = $run([
                'type' => 'create_dump',
                'side' => $side,
                'unit_id' => $c['uid'],
                'hex' => $c['hex'],
                'dummy' => false,
            ]);
            if (!empty($res['ok'])) {
                return;
            }
        }
    }

    /**
     * Computes a safe multi-hex convoy path avoiding salt-marsh off-road and staying within $maxCp.
     *
     * @param array<string, mixed> $weather
     * @return string[]
     */
    private function findSafeConvoyStepPath(MapGraph $map, string $from, string $to, float $maxCp, array $weather, array $unsafe = []): array
    {
        $condition = strtolower((string) ($weather['condition'] ?? 'normal'));
        $affected = $weather['affected_sheets'] ?? [];

        $stepCostFn = static function (string $cur, string $next, array $edge, array $hexInfo) use ($condition, $affected, $unsafe): ?float {
            if (isset($unsafe[$next])) {
                return null;
            }
            $terrain = strtolower((string) ($hexInfo['terrain'] ?? 'clear'));
            $features = $edge['features'] ?? [];
            $hasRoad = in_array('road', $features, true);
            $hasTrack = in_array('track', $features, true);
            $hasRail = in_array('railroad', $features, true);

            // Never enter off-road salt-marsh (§53.31 abandonment!) or impassable terrain
            if ($terrain === 'salt-marsh' && !$hasRoad && !$hasTrack) {
                return null;
            }
            if (in_array($terrain, ['sea', 'all-sea', 'lake', 'impassable', 'deep-sand'], true) && !$hasRoad && !$hasTrack) {
                return null;
            }
            if (in_array('escarpment', $features, true) && !$hasRoad && !$hasTrack) {
                return null;
            }

            $base = match ($terrain) {
                'clear', 'gravel', 'oasis', 'desert' => 1.0,
                'broken', 'rough', 'scrub', 'delta' => 2.0,
                'rocky', 'mountain', 'swamp', 'salt-marsh' => 4.0,
                default => 1.0,
            };

            $sheet = (string) ($hexInfo['sheet'] ?? '');
            $inStorm = in_array($sheet, $affected, true);

            if ($hasRoad) {
                $cost = ($condition === 'rainstorm' && $inStorm) ? ($base * 0.5) : 0.5;
            } elseif ($hasTrack) {
                $cost = $base * 0.5;
            } else {
                if ($terrain === 'delta' && $condition === 'rainstorm' && $inStorm && !$hasRail) {
                    return null;
                }
                $cost = $base;
            }
            if (in_array('wadi', $features, true) && !$hasRoad) {
                if ($condition === 'rainstorm' && $inStorm) {
                    return null;
                }
                $cost += 1.0;
            }
            if ($condition === 'sandstorm' && $inStorm && $terrain !== 'delta') {
                $cost *= 2.0;
            }
            return $cost;
        };

        // Try full shortest path up to a generous bound, then truncate prefix to $maxCp
        $full = $map->shortestPath($from, $to, $stepCostFn, 120.0, 0.5);
        if ($full === null || count($full['path']) < 2) {
            return [$from];
        }

        $prefix = [$from];
        $spent = 0.0;
        for ($i = 0; $i < count($full['path']) - 1; $i++) {
            $a = $full['path'][$i];
            $b = $full['path'][$i + 1];
            $edge = $map->hexsideFeatures($a, $b);
            $bInfo = $map->hex($b);
            if ($bInfo === null) {
                break;
            }
            $c = $stepCostFn($a, $b, $edge, $bInfo);
            if ($c === null || ($spent + $c) > $maxCp + 1e-6) {
                break;
            }
            $spent += $c;
            $prefix[] = $b;
        }
        return $prefix;
    }

    private function canAxisRaidMalta(GameState $state, DataLoader $data, int $level): bool
    {
        $arr = $state->toArray();
        $scenarioId = (string) ($arr['scenario_id'] ?? 'scenario:campaign-game');
        $lookupIds = [$scenarioId];
        // Map extended scenarios (italian-campaign -> grazianis-offensive, desert-fox-campaign -> rommels-arrival)
        try {
            $sc = $data->scenario($scenarioId, false);
            if (!empty($sc['extends']) && is_string($sc['extends'])) {
                $lookupIds[] = $sc['extends'];
            }
        } catch (\Throwable) {
            // Fall through
        }
        if ($scenarioId === 'scenario:italian-campaign') {
            $lookupIds[] = 'scenario:grazianis-offensive';
        } elseif ($scenarioId === 'scenario:desert-fox-campaign') {
            $lookupIds[] = 'scenario:rommels-arrival';
        }

        $commitTable = $data->table('axis-malta-commitment');
        $matched = false;
        $allowed = null;
        foreach ($lookupIds as $candId) {
            foreach (($commitTable['rows'] ?? []) as $row) {
                if (in_array($candId, $row['scenarios'] ?? [], true)) {
                    $allowed = $row['levels'][max(0, min(3, $level - 1))] ?? null;
                    $matched = true;
                    break 2;
                }
            }
        }
        if (!$matched) {
            // Matches AirEngine::resolveMaltaRaids default ('unlimited' when scenario has no explicit null row)
            $allowed = 'unlimited';
        }
        if ($allowed === null) {
            return false;
        }
        $used = (int) ($arr['air']['malta']['commitment_uses'][$level] ?? 0);
        if (is_int($allowed) && $used >= $allowed) {
            return false;
        }
        return true;
    }

    /**
     * Releases reserved units whenever posture is offensive, an enemy is within 5 hexes,
     * friendly frontline is outnumbered, or reserved count exceeds MAX_RESERVES_PER_SIDE.
     *
     * @param array<string, mixed> $dir
     */
    private function releaseReservesIfNeeded(
        GameState $state,
        MapGraph $map,
        string $side,
        array $dir,
        callable $run
    ): void {
        if (!CommandDispatcher::isCommandAllowedInPhase('release_reserve', $state->phase())) {
            return;
        }

        $posture = (string) ($dir['posture'] ?? 'consolidate');
        $filtered = $this->fow->filter($state, $side, $map);
        $spottedEnemyHexes = [];
        $spottedEnemySp = 0;
        foreach (($filtered['units'] ?? []) as $eu) {
            if (($eu['side'] ?? '') !== $side && !empty($eu['hex'])) {
                $spottedEnemyHexes[] = (string) $eu['hex'];
                $spottedEnemySp += (int) ($eu['strength_points'] ?? 4);
            }
        }

        $reservedIds = [];
        $friendlyActiveSp = 0;
        $units = $state->units();
        ksort($units);
        foreach ($units as $uid => $u) {
            if (($u['side'] ?? '') !== $side || empty($u['hex'])) {
                continue;
            }
            if (($u['status'] ?? '') === 'reserve') {
                $reservedIds[] = (string) $uid;
            } elseif (($u['status'] ?? 'active') === 'active' && $state->isCombatUnit($u)) {
                $friendlyActiveSp += (int) ($u['strength_points'] ?? 0);
            }
        }
        if ($reservedIds === []) {
            return;
        }

        $outnumbered = ($spottedEnemySp > 0 && $friendlyActiveSp < $spottedEnemySp);
        $remainingReserved = count($reservedIds);

        foreach ($reservedIds as $uid) {
            $u = $state->unit($uid);
            if ($u === null || ($u['status'] ?? '') !== 'reserve') {
                continue;
            }
            $uHex = (string) ($u['hex'] ?? '');
            $nearEnemy = ($spottedEnemyHexes !== [] && $uHex !== '' && $this->minDistanceToAny($map, $uHex, $spottedEnemyHexes) <= 5);
            $overCap = ($remainingReserved > self::MAX_RESERVES_PER_SIDE);

            if ($posture === 'offensive' || $nearEnemy || $outnumbered || $overCap) {
                $res = $run([
                    'type' => 'release_reserve',
                    'side' => $side,
                    'unit_id' => $uid,
                ]);
                if (!empty($res['ok'])) {
                    $remainingReserved--;
                }
            }
        }
    }

    /**
     * Draws water for needy units on ANY oasis, major-city, village, town, bir, pipeline, or working well hex.
     */
    private function drawWaterForNeedyUnits(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        callable $run,
        int $maxDraws = 16
    ): void {
        if (!CommandDispatcher::isCommandAllowedInPhase('draw_water', $state->phase())) {
            return;
        }

        // Sort units by thirst urgency FIRST (dehydrated > pasta-short > lowest water) so large 1942 armies never starve alphabetically!
        $units = $state->units();
        $waterCandidates = [];
        foreach ($units as $uid => $u) {
            if (($u['side'] ?? '') !== $side || empty($u['hex']) || ($u['status'] ?? 'active') !== 'active') {
                continue;
            }
            $isDehydrated = !empty($u['dehydrated']) || (int) ($u['water_shortage_stages'] ?? 0) > 0;
            $isPastaShort = (($u['nation'] ?? '') === 'it' && array_key_exists('pasta_fed', $u) && $u['pasta_fed'] === false);
            // Don't interrupt resting disorganized units unless they are dehydrated or pasta-short!
            if ((int) ($u['cohesion'] ?? 0) < -3 && !$isDehydrated && !$isPastaShort) {
                continue;
            }
            $water = (float) ($u['supplies']['water'] ?? 0.0);
            $waterCap = (float) ($u['supply_caps']['water'] ?? 15.0);
            if (!$isDehydrated && !$isPastaShort && $water >= max(8.0, $waterCap * 0.6)) {
                continue;
            }
            $urgency = ($isDehydrated ? 1000.0 + ((int) ($u['water_shortage_stages'] ?? 1) * 100.0) : 0.0)
                + ($isPastaShort ? 500.0 : 0.0)
                + max(0.0, 50.0 - $water);
            $waterCandidates[] = ['uid' => (string) $uid, 'u' => $u, 'urgency' => $urgency];
        }
        usort($waterCandidates, static function (array $a, array $b): int {
            if (abs($b['urgency'] - $a['urgency']) > 0.01) {
                return $b['urgency'] <=> $a['urgency'];
            }
            return strcmp($a['uid'], $b['uid']);
        });

        $stageKey = $state->turn() . ':' . $state->opstage();
        $drawnWellHexes = [];
        $waterDraws = 0;

        foreach ($waterCandidates as $cand) {
            if ($waterDraws >= $maxDraws) {
                break;
            }
            $uid = $cand['uid'];
            $u = $cand['u'];

            $hex = (string) $u['hex'];
            $hexInfo = $map->hex($hex);
            if ($hexInfo === null) {
                continue;
            }
            $terrain = strtolower((string) ($hexInfo['terrain'] ?? ''));
            $settlement = strtolower((string) ($hexInfo['settlement'] ?? ''));
            $well = $state->logistics()['wells'][$hex] ?? null;

            $isUnlimited = ($terrain === 'oasis'
                || $settlement === 'major-city'
                || $this->isUnlimitedHub($state, $hex, $side)
                || $this->logistics->isHexPipelineSupplied($state, $map, $hex, $side));

            $hasWell = in_array($settlement, ['village', 'town', 'bir'], true) || is_array($well);
            if (!$isUnlimited && !$hasWell) {
                continue;
            }
            if (!$isUnlimited) {
                if (isset($drawnWellHexes[$hex])) {
                    continue;
                }
                if (is_array($well)) {
                    if (($well['status'] ?? 'working') !== 'working') {
                        continue;
                    }
                    if (($well['last_drawn_stage'] ?? '') === $stageKey) {
                        continue;
                    }
                }
            }

            $res = $run([
                'type' => 'draw_water',
                'side' => $side,
                'unit_id' => $uid,
                'hex' => $hex,
            ]);
            if (!empty($res['ok'])) {
                $waterDraws++;
                if (!$isUnlimited) {
                    $drawnWellHexes[$hex] = true;
                }
            }
        }
    }

    /**
     * Resupplies needy friendly units stacked with or adjacent to a friendly real dump
     * via `resupply_unit` (guarded by CommandDispatcher::isCommandAllowedInPhase).
     */
    private function resupplyNeedyUnits(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        callable $run,
        int $maxUnits = 20
    ): void {
        if (!CommandDispatcher::isCommandAllowedInPhase('resupply_unit', $state->phase())) {
            return;
        }

        $realDumps = [];
        foreach (($state->logistics()['dumps'] ?? []) as $did => $dump) {
            if (($dump['side'] ?? '') !== $side || ($dump['type'] ?? 'real') === 'dummy' || empty($dump['hex'])) {
                continue;
            }
            $avail = (float) ($dump['fuel'] ?? 0) + (float) ($dump['water'] ?? 0) + (float) ($dump['ammo'] ?? 0) + (float) ($dump['stores'] ?? 0);
            if ($avail > 0.0 || $this->isUnlimitedHub($state, (string) $dump['hex'], $side)) {
                $realDumps[(string) $did] = $dump;
            }
        }
        if ($realDumps === []) {
            return;
        }

        // Sort needy units by survival urgency (dehydrated > pasta-short > unfed > 0-fuel > low-ammo) instead of alphabetical order!
        $units = $state->units();
        $resupplyCandidates = [];
        foreach ($units as $uid => $u) {
            if (($u['side'] ?? '') !== $side || empty($u['hex']) || ($u['status'] ?? 'active') !== 'active') {
                continue;
            }
            $sup = $u['supplies'] ?? [];
            $caps = $u['supply_caps'] ?? ['fuel' => 20.0, 'water' => 20.0, 'ammo' => 20.0, 'stores' => 20.0];
            $needsWater = !empty($u['dehydrated'])
                || (($u['nation'] ?? '') === 'it' && array_key_exists('pasta_fed', $u) && $u['pasta_fed'] === false)
                || (float) ($sup['water'] ?? 0.0) < max(8.0, (float) ($caps['water'] ?? 20.0) * 0.55);
            $needsFuel = !empty($u['motorized']) && (float) ($sup['fuel'] ?? 0.0) < max(8.0, (float) ($caps['fuel'] ?? 20.0) * 0.55);
            $needsStores = (int) ($u['unfed_turns'] ?? 0) > 0 || (float) ($sup['stores'] ?? 0.0) < max(8.0, (float) ($caps['stores'] ?? 20.0) * 0.55);
            $needsAmmo = $state->isCombatUnit($u) && (!empty($u['out_of_ammo']) || (float) ($sup['ammo'] ?? 0.0) < max(6.0, (float) ($caps['ammo'] ?? 20.0) * 0.55));
            if (!$needsWater && !$needsFuel && !$needsStores && !$needsAmmo) {
                continue;
            }
            $urgency = (!empty($u['dehydrated']) ? 1000.0 : 0.0)
                + ((($u['nation'] ?? '') === 'it' && array_key_exists('pasta_fed', $u) && $u['pasta_fed'] === false) ? 500.0 : 0.0)
                + ((int) ($u['unfed_turns'] ?? 0) * 200.0)
                + ($needsFuel && (float) ($sup['fuel'] ?? 0.0) <= 1.0 ? 150.0 : 0.0)
                + ($needsWater ? 40.0 : 0.0)
                + ($needsStores ? 30.0 : 0.0)
                + ($needsAmmo ? 20.0 : 0.0);
            $resupplyCandidates[] = [
                'uid' => (string) $uid,
                'u' => $u,
                'sup' => $sup,
                'caps' => $caps,
                'needsWater' => $needsWater,
                'needsFuel' => $needsFuel,
                'needsStores' => $needsStores,
                'needsAmmo' => $needsAmmo,
                'urgency' => $urgency,
            ];
        }
        usort($resupplyCandidates, static function (array $a, array $b): int {
            if (abs($b['urgency'] - $a['urgency']) > 0.01) {
                return $b['urgency'] <=> $a['urgency'];
            }
            return strcmp($a['uid'], $b['uid']);
        });

        $count = 0;

        foreach ($resupplyCandidates as $cand) {
            if ($count >= $maxUnits) {
                break;
            }
            $uid = $cand['uid'];
            $u = $cand['u'];
            $uHex = (string) $u['hex'];
            $sup = $cand['sup'];
            $caps = $cand['caps'];
            $needsWater = $cand['needsWater'];
            $needsFuel = $cand['needsFuel'];
            $needsStores = $cand['needsStores'];
            $needsAmmo = $cand['needsAmmo'];

            // Find stacked or adjacent friendly dump that carries at least one needed commodity
            $bestDumpId = null;
            $bestAmounts = [];
            foreach ($realDumps as $did => $dump) {
                $liveDump = $state->logistics()['dumps'][$did] ?? null;
                if ($liveDump === null) {
                    continue;
                }
                $dHex = (string) ($liveDump['hex'] ?? '');
                if ($dHex !== $uHex && $map->distance($uHex, $dHex) > 1) {
                    continue;
                }
                $unlim = $this->isUnlimitedHub($state, $dHex, $side);
                $want = [];
                foreach (['water' => $needsWater, 'fuel' => $needsFuel, 'stores' => $needsStores, 'ammo' => $needsAmmo] as $k => $flag) {
                    if (!$flag) {
                        continue;
                    }
                    $cap = max(12.0, (float) ($caps[$k] ?? 20.0));
                    $deficit = max(0.0, $cap - (float) ($sup[$k] ?? 0.0));
                    $avail = $unlim ? $deficit : (float) ($liveDump[$k] ?? 0.0);
                    $take = floor(min($deficit, $avail));
                    if ($take >= 1.0) {
                        $want[$k] = $take;
                    }
                }
                if ($want !== []) {
                    $bestDumpId = $did;
                    $bestAmounts = $want;
                    if ($dHex === $uHex) {
                        break; // Prefer same-hex dump
                    }
                }
            }

            if ($bestDumpId !== null && $bestAmounts !== []) {
                $res = $run([
                    'type' => 'resupply_unit',
                    'side' => $side,
                    'unit_id' => $uid,
                    'dump_id' => $bestDumpId,
                    'supplies' => $bestAmounts,
                    'amounts' => $bestAmounts,
                ]);
                if (!empty($res['ok'])) {
                    $count++;
                }
            }
        }
    }

    /**
     * Detaches dehydrated motorized/armor/gun subordinates that are paralyzing an otherwise healthy
     * parent Division/Brigade HQ (§19.4, §52.51), allowing the rest of the formation to keep fighting.
     */
    private function detachParalyzingSubordinates(GameState $state, string $side, callable $run): void
    {
        if (!CommandDispatcher::isCommandAllowedInPhase('reorganise', $state->phase())) {
            return;
        }
        $detached = 0;
        $units = $state->units();
        ksort($units);
        foreach ($units as $uid => $u) {
            if ($detached >= 6) {
                break;
            }
            if (($u['side'] ?? '') !== $side || ($u['status'] ?? '') !== 'active' || empty($u['parent_id'])) {
                continue;
            }
            if (empty($u['dehydrated']) || (int) ($u['water_shortage_stages'] ?? 0) < 2) {
                continue;
            }
            $isMotBlock = !empty($u['motorized']) || in_array((string) ($u['unit_class'] ?? ''), ['armor', 'gun', 'truck'], true);
            if (!$isMotBlock) {
                continue;
            }
            $parentId = (string) $u['parent_id'];
            $parent = $state->unit($parentId);
            if ($parent === null || ($parent['status'] ?? '') !== 'active' || !empty($parent['dehydrated']) || (int) ($parent['cohesion'] ?? 0) <= -15) {
                continue;
            }
            $res = $run([
                'type' => 'reorganise',
                'side' => $side,
                'subaction' => 'detach',
                'unit_id' => (string) $uid,
            ]);
            if (!empty($res['ok'])) {
                $detached++;
            }
        }
    }

    /**
     * Absorbs available replacement points from `$state->logistics()['production'][$side]['pools']`
     * into depleted active combat units (§19.6, §20.3) so monthly replacement pools strengthen the line!
     */
    private function absorbAvailableReplacements(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        callable $run
    ): void {
        if (!CommandDispatcher::isCommandAllowedInPhase('reorganise', $state->phase())) {
            return;
        }
        $pools = $state->logistics()['production'][$side]['pools'] ?? [];
        if (!$pools) {
            return;
        }

        // Preload replacement conversion cost per TOE point to guarantee zero illegal attempts
        $convTable = $data->table('replacement-conversion', true);
        $costByKey = [];
        foreach (($convTable['rows'] ?? []) as $row) {
            if (!empty($row['unit']) && !empty($row['cost'][0][0]['points'])) {
                $costByKey[(string) $row['unit']] = max(1, (int) $row['cost'][0][0]['points']);
            }
        }

        $absorbedCount = 0;
        $units = $state->units();
        ksort($units);
        foreach ($units as $uid => $u) {
            if ($absorbedCount >= 6) {
                break;
            }
            if (($u['side'] ?? '') !== $side || ($u['status'] ?? '') !== 'active' || empty($u['hex'])) {
                continue;
            }
            $type = $u['unit_type'] ?? '';
            $poolKeys = self::REPLACEMENT_POOLS[$type === 'armor' ? 'tank' : $type] ?? [];
            if (!$poolKeys || !empty($u['dehydrated']) || (int) ($u['cohesion'] ?? 0) <= -15) {
                continue;
            }
            $uHex = (string) $u['hex'];
            if ($state->isInEnemyZoc($map, $uHex, $side, true)) {
                continue;
            }
            $maxToe = 0;
            foreach (($u['toe'] ?? []) as $row) {
                $maxToe += (int) ($row['max'] ?? 0);
            }
            $curToe = $state->unitStrength((string) $uid);
            $deficit = max(0, $maxToe - $curToe);
            if ($deficit <= 0) {
                continue;
            }

            $uNameLow = strtolower((string) ($u['name'] ?? ''));
            $cKey = match (true) {
                $type === 'recce' => 'armoured-recce',
                in_array($type, ['tank', 'artillery', 'anti-tank'], true) => $type,
                str_contains($uNameLow, 'sas'), str_contains($uNameLow, 'layforce'), str_contains($uNameLow, 'commando') => 'commando',
                str_contains($uNameLow, 'bersaglieri') => 'italian-bersaglieri',
                str_contains($uNameLow, 'folgore'), str_contains($uNameLow, 'ramcke'), str_contains($uNameLow, 'para') => 'paratroop-infantry',
                default => 'other-infantry',
            };
            $costPerToe = $costByKey[$cKey] ?? 1;
            $pools = $state->logistics()['production'][$side]['pools'];
            $poolKey = array_find($poolKeys, static fn ($key) => ($pools[$key] ?? 0) >= $costPerToe);
            if ($poolKey === null) {
                continue;
            }
            $want = min($deficit, intdiv($pools[$poolKey], $costPerToe), 4);

            $res = $run([
                'type' => 'reorganise',
                'side' => $side,
                'subaction' => 'absorb_replacements',
                'unit_id' => (string) $uid,
                'points' => $want,
                'pool_key' => $poolKey,
            ]);
            if (!empty($res['ok'])) {
                $absorbedCount++;
            }
        }
    }

    /**
     * Forms new truck convoys via `create_convoy` if a side has fewer than 6 active convoys
     * and has a rear dump/port with supplies.
     */
    private function ensureActiveConvoys(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        callable $run
    ): void {
        if (!CommandDispatcher::isCommandAllowedInPhase('create_convoy', $state->phase())) {
            return;
        }

        $activeConvoys = 0;
        $convoysPerHex = [];
        foreach (($state->logistics()['convoys'] ?? []) as $c) {
            if (($c['side'] ?? '') === $side && ($c['status'] ?? 'active') !== 'abandoned') {
                $activeConvoys++;
                $h = (string) ($c['hex'] ?? '');
                if ($h !== '') {
                    $convoysPerHex[$h] = ($convoysPerHex[$h] ?? 0) + 1;
                }
            }
        }
        if ($activeConvoys >= 6) {
            return;
        }

        $stageKey = $state->turn() . ':' . $state->opstage();
        $hubHexes = $this->findStockedSupplyHubHexes($state, $map, $side, $stageKey);
        if ($hubHexes === []) {
            return;
        }

        $toCreate = 6 - $activeConvoys;
        foreach ($hubHexes as $hubHex) {
            if ($toCreate <= 0) {
                break;
            }
            if (($convoysPerHex[$hubHex] ?? 0) >= 2) {
                continue;
            }
            // Nimble 15-truck desert shuttle (low fuel burn, fast turnaround!)
            $res = $run([
                'type' => 'create_convoy',
                'side' => $side,
                'nation' => $side === 'cw' ? 'cw' : ($state->turn() >= 23 ? 'de' : 'it'),
                'hex' => $hubHex,
                'light' => 4,
                'medium' => 8,
                'heavy' => 3,
            ]);
            if (!empty($res['ok'])) {
                $convoysPerHex[$hubHex] = ($convoysPerHex[$hubHex] ?? 0) + 1;
                $toCreate--;
            }
        }
    }

    /**
     * Escorts Rommel (`unit:de:rommel`) so he stays stacked with the leading active German
     * armored/panzer HQ, granting his +5 CPA and +1 morale bonus and staying in supply.
     *
     * @param string[] $objectiveHexes
     */
    private function escortRommel(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        array $objectiveHexes,
        callable $run
    ): void {
        $rommel = $state->findRommel();
        if ($rommel === null || ($rommel['side'] ?? '') !== 'axis' || ($rommel['status'] ?? '') !== 'active') {
            return;
        }
        $rommelId = (string) ($rommel['id'] ?? 'unit:de:rommel');
        $curHex = (string) ($rommel['hex'] ?? '');
        if ($curHex === '' || !$map->hasHex($curHex) || $state->unitEffectiveCpa($rommel, true) <= 0) {
            return;
        }

        // Locate leading active German armored/panzer HQ (fallback: any German armor unit -> any German HQ)
        $bestTargetHex = null;
        $bestRank = -1e9;
        foreach ($state->units() as $uid => $u) {
            if ($uid === $rommelId || ($u['side'] ?? '') !== 'axis' || ($u['nation'] ?? '') !== 'de') {
                continue;
            }
            if (($u['status'] ?? '') !== 'active' || empty($u['hex'])) {
                continue;
            }
            // Never park Rommel on a dehydrated or collapsed rear unit!
            if (!empty($u['dehydrated']) || (int) ($u['cohesion'] ?? 0) <= -15) {
                continue;
            }
            $uHex = (string) $u['hex'];
            if (!$map->hasHex($uHex)) {
                continue;
            }
            $uType = strtolower((string) ($u['unit_type'] ?? ''));
            $uClass = strtolower((string) ($u['unit_class'] ?? ''));
            $uName = strtolower((string) ($u['name'] ?? ''));
            $isPanzerHq = ($uType === 'hq') && (str_contains($uName, 'panzer') || str_contains($uName, 'pz') || str_contains($uName, 'afrika') || str_contains($uName, 'light'));
            $isArmor = ($uClass === 'armor' || $uType === 'tank');

            $tierScore = $isPanzerHq ? 100.0 : ($isArmor ? 80.0 : ($uType === 'hq' ? 50.0 : 25.0));
            $distObj = $this->minDistanceToAny($map, $uHex, $objectiveHexes);
            if ($distObj >= MapGraph::DISCONNECTED_DISTANCE) {
                $distObj = 50;
            }
            // Never park Rommel on a lone exposed weak unit (<6 total stack SP when adjacent to enemy),
            // while always allowing escorted Panzer HQs and strong divisional stacks!
            $stackSp = 0;
            foreach ($state->unitsInHex($uHex, 'axis', true) as $su) {
                $stackSp += (int) ($su['strength_points'] ?? 0);
            }
            if (!$isPanzerHq && $stackSp < 6 && $state->adjacentEnemyUnits($map, $uHex, 'axis') !== []) {
                continue;
            }
            // Strongly prefer easternmost active fighting spearhead over rear-area HQs on Sheet A/B
            $rank = $tierScore - ($distObj * 2.5) + ($stackSp * 0.4);
            if ($rank > $bestRank) {
                $bestRank = $rank;
                $bestTargetHex = $uHex;
            }
        }

        if ($bestTargetHex === null || $bestTargetHex === $curHex) {
            return;
        }

        $legal = $this->movement->legalMoves($state, $map, $data, $rommelId);
        if ($legal === []) {
            return;
        }

        // Direct move to target panzer HQ if reachable without excess CP or minefield risk
        if (isset($legal[$bestTargetHex]) && (int) ($legal[$bestTargetHex]['excess_cp'] ?? 0) <= 0 && !in_array('minefield_risk', $legal[$bestTargetHex]['warnings'] ?? [], true)) {
            $run([
                'type' => 'move_unit',
                'side' => 'axis',
                'unit_id' => $rommelId,
                'path' => $legal[$bestTargetHex]['path'] ?? [$curHex, $bestTargetHex],
            ]);
            return;
        }

        // Otherwise move toward the leading panzer HQ, preferring hexes occupied by friendly Axis combat units
        $curDist = $map->distance($curHex, $bestTargetHex);
        $bestDest = null;
        $bestScore = -1e9;
        foreach ($legal as $destHex => $moveInfo) {
            if ((int) ($moveInfo['excess_cp'] ?? 0) > 0) {
                continue;
            }
            if (in_array('minefield_risk', $moveInfo['warnings'] ?? [], true)) {
                continue;
            }
            $d = $map->distance($destHex, $bestTargetHex);
            $progress = $curDist - $d;
            if ($progress <= 0) {
                continue;
            }
            $hasEscort = $state->unitsInHex($destHex, 'axis', true) !== [];
            $score = ($progress * 10.0) + ($hasEscort ? 8.0 : 0.0) - ((float) ($moveInfo['cp_cost'] ?? 0.0) * 0.2);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestDest = $destHex;
            }
        }
        if ($bestDest !== null) {
            $run([
                'type' => 'move_unit',
                'side' => 'axis',
                'unit_id' => $rommelId,
                'path' => $legal[$bestDest]['path'] ?? [$curHex, $bestDest],
            ]);
        }
    }

    /**
     * Returns stocked friendly rear supply hub hexes (ports, railhead, or dumps with >= 40 total supplies).
     *
     * @return string[]
     */
    private function findStockedSupplyHubHexes(GameState $state, MapGraph $map, string $side, string $stageKey): array
    {
        $hubScores = [];
        foreach (($state->logistics()['dumps'] ?? []) as $dump) {
            if (($dump['side'] ?? '') !== $side || ($dump['type'] ?? 'real') === 'dummy' || empty($dump['hex'])) {
                continue;
            }
            if (($dump['unloaded_stage'] ?? '') === $stageKey && (float) ($dump['unloaded_cp_used'] ?? 0.0) > 0.0) {
                continue;
            }
            $hex = (string) $dump['hex'];
            if (!$map->hasHex($hex)) {
                continue;
            }
            $total = (float) ($dump['fuel'] ?? 0) + (float) ($dump['water'] ?? 0) + (float) ($dump['ammo'] ?? 0) + (float) ($dump['stores'] ?? 0);
            if ($total >= 40.0 || $this->isUnlimitedHub($state, $hex, $side)) {
                $hubScores[$hex] = max($hubScores[$hex] ?? 0.0, $total + ($this->isUnlimitedHub($state, $hex, $side) ? 5000.0 : 0.0));
            }
        }
        if ($side === 'cw') {
            $railhead = (string) ($state->logistics()['railroad']['cw_railhead'] ?? '');
            if ($railhead !== '' && $map->hasHex($railhead) && isset($hubScores[$railhead])) {
                $hubScores[$railhead] += 500.0;
            }
        }
        arsort($hubScores);
        return array_keys($hubScores);
    }

    private function isUnlimitedHub(GameState $state, string $hex, string $side): bool
    {
        $low = strtolower($hex);
        if (in_array($low, ['tunis', 'gabes', 'tripoli', 'tripolitania'], true) && $side === 'axis') {
            return true;
        }
        // R-026: Cairo hexes always unlimited for CW; Alexandria (E3613/E3714) only in Italian Campaign!
        if ($side === 'cw') {
            if (in_array($hex, ['E1730', 'E1829', 'E1830', 'E1930', 'E1931'], true)) {
                return true;
            }
            if ($state->scenarioId() === 'scenario:italian-campaign' && in_array($hex, ['E3613', 'E3714'], true)) {
                return true;
            }
        }
        return false;
    }

    private function findConstructedDumpInHex(GameState $state, string $side, string $hex): ?string
    {
        foreach (($state->logistics()['dumps'] ?? []) as $did => $dump) {
            if (($dump['side'] ?? '') === $side && ($dump['hex'] ?? '') === $hex && ($dump['type'] ?? '') === 'real' && !empty($dump['constructed'])) {
                return (string) $did;
            }
        }
        return null;
    }

    /**
     * Attempts to create a constructed real dump in `$hex` before unloading fuel/water so
     * loose-dump caps (`fuel: 0, water: 0`) never block convoy delivery!
     *
     * @param array<string, float> $cargo
     */
    private function ensureConstructedDumpForConvoy(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        string $convoyId,
        string $hex,
        array $cargo,
        float $remCpa,
        callable $run
    ): ?string {
        if (in_array(strtolower($hex), ['tunis', 'gabes', 'tripoli', 'tripolitania'], true)) {
            return null;
        }
        if (!CommandDispatcher::isCommandAllowedInPhase('create_dump', $state->phase())) {
            return null;
        }

        // Find a friendly active unit in $hex to build the dump
        $builderId = null;
        $builderStores = 0.0;
        foreach ($state->unitsInHex($hex, $side, true) as $uid => $u) {
            if (($u['status'] ?? '') !== 'active') {
                continue;
            }
            $s = (float) ($u['supplies']['stores'] ?? 0.0);
            if ($builderId === null || $s > $builderStores) {
                $builderId = (string) $uid;
                $builderStores = $s;
            }
        }
        if ($builderId === null) {
            return null;
        }

        // Check if hex already has >= 10 stores (from unit or existing loose dump)
        $hexStores = $builderStores;
        foreach (($state->logistics()['dumps'] ?? []) as $d) {
            if (($d['hex'] ?? '') === $hex && ($d['type'] ?? 'real') !== 'dummy') {
                $hexStores += (float) ($d['stores'] ?? 0.0);
            }
        }

        // If short on stores, drop 10 stores from convoy into loose dump first (requires >= 4 CP remaining so we can unload fuel/water after!)
        if ($hexStores + 1e-6 < 10.0 && !$this->isUnlimitedHub($state, $hex, $side)) {
            $needStores = ceil(10.0 - $hexStores);
            $convoyStores = (float) ($cargo['stores'] ?? 0.0);
            $looseId = 'loose:' . $side . ':' . $hex;
            $existingLooseStores = (float) ($state->logistics()['dumps'][$looseId]['stores'] ?? 0.0);
            if ($remCpa >= 4.0 && $convoyStores >= $needStores && ($existingLooseStores + $needStores) <= 50.0) {
                $dropRes = $run([
                    'type' => 'convoy_unload',
                    'side' => $side,
                    'convoy_id' => $convoyId,
                    'dump_id' => null,
                    'cargo' => ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => $needStores],
                ]);
                if (empty($dropRes['ok'])) {
                    return null;
                }
            } else {
                return null;
            }
        }

        $res = $run([
            'type' => 'create_dump',
            'side' => $side,
            'unit_id' => $builderId,
            'hex' => $hex,
            'dummy' => false,
        ]);
        if (!empty($res['ok'])) {
            return $this->findConstructedDumpInHex($state, $side, $hex);
        }
        return null;
    }

    /**
     * @param array<string, mixed> $dump
     * @return array{ammo: float, fuel: float, stores: float, water: float}
     */
    private function effectiveDumpCaps(DataLoader $data, MapGraph $map, array $dump, string $hex, bool $constructed): array
    {
        if (isset($dump['type_caps']) && is_array($dump['type_caps'])) {
            return [
                'ammo' => (float) ($dump['type_caps']['ammo'] ?? 1500.0),
                'fuel' => (float) ($dump['type_caps']['fuel'] ?? 5000.0),
                'stores' => (float) ($dump['type_caps']['stores'] ?? 1000.0),
                'water' => (float) ($dump['type_caps']['water'] ?? 1000.0),
            ];
        }
        $table = $data->table('supply-dump-capacity');
        $hexInfo = $map->hasHex($hex) ? $map->hex($hex) : null;
        $settlement = strtolower((string) ($hexInfo['settlement'] ?? ''));
        $locKey = 'other';
        if ($settlement === 'major-city') {
            $locKey = 'major-city';
        } elseif (!$constructed) {
            $locKey = 'no-dump';
        } elseif ($settlement === 'village' || $settlement === 'town') {
            $locKey = 'village';
        }
        foreach (($table['rows'] ?? []) as $row) {
            if (($row['location'] ?? '') === $locKey) {
                $parse = static fn (mixed $v): float => ($v === 'unlimited') ? 9999999.0 : (float) $v;
                return [
                    'ammo' => $parse($row['ammo'] ?? 0),
                    'fuel' => $parse($row['fuel'] ?? 0),
                    'stores' => $parse($row['stores'] ?? 0),
                    'water' => $parse($row['water'] ?? 0),
                ];
            }
        }
        return $constructed
            ? ['ammo' => 1500.0, 'fuel' => 5000.0, 'stores' => 1000.0, 'water' => 1000.0]
            : ['ammo' => 50.0, 'fuel' => 0.0, 'stores' => 50.0, 'water' => 0.0];
    }

    /**
     * @param array<string, mixed> $acSpec
     * @return list<array{0: string, 1: string[]}>
     */
    private function prioritizedMissionsForAircraft(string $side, array $acSpec, string $airPriority, bool $hasSpottedEnemies): array
    {
        $list = [];
        if ($airPriority === 'recon' || (!$hasSpottedEnemies && $airPriority === 'malta')) {
            $list[] = ['land-recon', []];
        }
        if ($airPriority === 'tactical') {
            $list[] = ['bomb-personnel', []];
            $list[] = ['strafe-infantry', []];
            $list[] = ['bomb-supply-dumps', []];
            $list[] = ['cap', []];
        } elseif ($airPriority === 'interdiction' && $side === 'cw') {
            $list[] = ['cw-convoy-recon', ['lane:2']];
            $list[] = ['cw-convoy-bombing', ['lane:2']];
            $list[] = ['bomb-supply-dumps', []];
            $list[] = ['land-recon', []];
        } elseif ($airPriority === 'malta' && $side === 'axis') {
            $list[] = ['axis-malta-bombing', ['malta']];
            $list[] = ['axis-malta-cap', ['malta']];
            $list[] = ['land-recon', []];
        }
        // General fallbacks
        $list[] = ['land-recon', []];
        $list[] = ['cap', []];
        $list[] = ['bomb-personnel', []];
        $list[] = ['strafe-infantry', []];
        return $list;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findAircraftSpec(DataLoader $data, string $idOrName): ?array
    {
        $table = $data->table('aircraft-characteristics');
        $needle = strtolower(trim($idOrName));
        foreach (($table['rows'] ?? []) as $row) {
            if (strtolower((string) ($row['id'] ?? '')) === $needle || strtolower((string) ($row['aircraft'] ?? '')) === $needle) {
                return $row;
            }
        }
        return null;
    }

    /**
     * Exact capability check matching AirEngine::aircraftCanFlyMission (§39.15).
     *
     * @param array<string, mixed> $acSpec
     * @param array<string, mixed> $missionSpec
     */
    private function aircraftCanFlyMission(array $acSpec, array $missionSpec): bool
    {
        $mid = (string) ($missionSpec['id'] ?? '');
        if ($mid === 'transfer') {
            return true;
        }
        $m = is_array($acSpec['missions'] ?? null) ? $acSpec['missions'] : [];
        $check = static fn (?string $flag): bool => $flag !== null && $flag !== '.' && $flag !== '';

        return match (true) {
            $mid === 'scramble' => $check(isset($m['S']) ? (string) $m['S'] : null),
            $mid === 'land-recon', $mid === 'cw-convoy-recon' => $check(isset($m['R']) ? (string) $m['R'] : null),
            $mid === 'transport', $mid === 'airdrop' => !empty($m['Transport']) && $m['Transport'] !== '.',
            str_contains($mid, 'cap') => $check(isset($m['F']) ? (string) $m['F'] : null),
            str_starts_with($mid, 'strafe-') => $check(isset($m['F']) ? (string) $m['F'] : null) || $check(isset($m['D']) ? (string) $m['D'] : null),
            str_starts_with($mid, 'bomb-'), $mid === 'cw-convoy-bombing', $mid === 'axis-malta-bombing' => $check(isset($m['B']) ? (string) $m['B'] : null) || $check(isset($m['D']) ? (string) $m['D'] : null) || (($acSpec['bomb'] ?? null) !== null),
            default => true,
        };
    }

    /**
     * @param array<string, mixed> $convoy
     */
    private function convoyExtendedCpa(array $convoy): int
    {
        $trucks = $convoy['trucks'] ?? [];
        if (((int) ($trucks['medium'] ?? 0) > 0) || ((int) ($trucks['heavy'] ?? 0) > 0)) {
            return 30;
        }
        if ((int) ($trucks['light'] ?? 0) > 0) {
            return 40;
        }
        return max(30, (int) ($convoy['cpa_base'] ?? 30));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function indexTruckSpecs(DataLoader $data): array
    {
        $table = $data->table('truck-characteristics');
        $out = [];
        foreach (($table['rows'] ?? []) as $r) {
            $cls = strtolower((string) ($r['type'] ?? $r['class'] ?? ''));
            if ($cls !== '') {
                $out[$cls] = $r;
            }
        }
        return $out;
    }

    private function hexDumpFuel(GameState $state, string $hex): float
    {
        $sum = 0.0;
        foreach (($state->logistics()['dumps'] ?? []) as $dump) {
            if (($dump['hex'] ?? '') === $hex && ($dump['type'] ?? 'real') !== 'dummy') {
                $sum += (float) ($dump['fuel'] ?? 0.0);
            }
        }
        return $sum;
    }

    /**
     * @param string[] $targets
     */
    private function minDistanceToAny(MapGraph $map, string $hex, array $targets): int
    {
        if ($hex === '' || $targets === []) {
            return MapGraph::DISCONNECTED_DISTANCE;
        }
        $best = MapGraph::DISCONNECTED_DISTANCE;
        foreach ($targets as $t) {
            $d = $map->distance($hex, $t);
            if ($d < $best) {
                $best = $d;
            }
        }
        return $best;
    }
}
