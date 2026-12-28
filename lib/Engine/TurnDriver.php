<?php

declare(strict_types=1);

namespace CNA\Engine;

use CNA\Data\DataLoader;
use CNA\Data\MapGraph;

/**
 * Orchestrates the 18-phase CNA SequenceOfPlay, executes automatic bookkeeping phases,
 * evaluates victory conditions for all 9 scenarios (including Campaign Game §64.7 automatic victories),
 * and advances turn/opstage/phase cleanly.
 */
final class TurnDriver
{
    /** Phases executed automatically by the engine without requiring interactive player moves. */
    public const array AUTOMATIC_PHASES = [
        SequenceOfPlay::GT_STORES_AND_PRODUCTION,
        SequenceOfPlay::GT_NAVAL_CONVOY_PLANNING,
        SequenceOfPlay::GT_REINFORCEMENTS,
        SequenceOfPlay::GT_WEATHER,
        SequenceOfPlay::GT_FUEL_EVAPORATION,
        SequenceOfPlay::OP_WATER_AND_STORES,
        SequenceOfPlay::OP_REPAIR_AND_RECOVERY,
        SequenceOfPlay::OP_VICTORY_CHECK,
    ];

    private LogisticsEngine $logistics;
    private AirEngine $air;

    public function __construct(?LogisticsEngine $logistics = null, ?AirEngine $air = null)
    {
        $this->logistics = $logistics ?? new LogisticsEngine();
        $this->air = $air ?? new AirEngine();
    }

    public function isAutomaticPhase(string $phase): bool
    {
        return in_array($phase, self::AUTOMATIC_PHASES, true);
    }

    /**
     * Executes automatic bookkeeping for the current phase (if automatic) and returns emitted events.
     *
     * @return array<int, array<string, mixed>>
     */
    public function runAutomaticPhase(GameState $state, DataLoader $data): array
    {
        $phase = $state->phase();
        $map = $data->mapGraph();

        return match ($phase) {
            SequenceOfPlay::GT_STORES_AND_PRODUCTION => $this->runStoresAndProduction($state, $data, $map),
            SequenceOfPlay::GT_NAVAL_CONVOY_PLANNING => $this->runNavalConvoyPlanning($state, $data, $map),
            SequenceOfPlay::GT_REINFORCEMENTS => $this->runReinforcements($state, $data, $map),
            SequenceOfPlay::GT_WEATHER => $this->runWeather($state, $data, $map),
            SequenceOfPlay::GT_FUEL_EVAPORATION => $this->logistics->applyFuelEvaporation($state, $data, false),
            SequenceOfPlay::OP_WATER_AND_STORES => $this->logistics->processWaterAndPasta($state, $data, $map, false),
            SequenceOfPlay::OP_REPAIR_AND_RECOVERY => $this->runRepairAndRecovery($state, $data, $map),
            SequenceOfPlay::OP_VICTORY_CHECK => $this->evaluateVictory($state, $data)['events'],
            default => [],
        };
    }

    /**
     * Advances from the current phase to the next phase in the 18-phase SequenceOfPlay.
     * Optionally executes the entered phase immediately if it is an automatic phase.
     *
     * @return array{ok: bool, events: array<int, array<string, mixed>>, turn: int, opstage: int, phase: string, victory: array<string, mixed>}
     */
    public function advancePhase(GameState $state, DataLoader $data, bool $runEnteredAutomatic = true): array
    {
        $events = [];
        $prevPhase = $state->phase();
        $prevTurn = $state->turn();
        $prevOpStage = $state->opstage();

        // If the current phase is an automatic phase that hasn't run yet on this phase-step, run it before leaving
        $arr = LogisticsEngine::readState($state);
        $phaseTag = "{$prevTurn}:{$prevOpStage}:{$prevPhase}";
        if ($this->isAutomaticPhase($prevPhase) && ($arr['last_auto_phase_run'] ?? '') !== $phaseTag) {
            $events = array_merge($events, $this->runAutomaticPhase($state, $data));
            $arr = LogisticsEngine::readState($state);
            $arr['last_auto_phase_run'] = $phaseTag;
            LogisticsEngine::writeState($state, $arr);
        }

        // If victory has already ended the scenario, keep terminal state
        $vic = $state->victory();
        if (($vic['status'] ?? 'ongoing') !== 'ongoing') {
            return [
                'ok' => true,
                'events' => $events,
                'turn' => $state->turn(),
                'opstage' => $state->opstage(),
                'phase' => $state->phase(),
                'victory' => $vic,
            ];
        }

        // End-of-phase cleanups
        if ($prevPhase === SequenceOfPlay::OP_AIR_ALLOCATION) {
            $events = array_merge($events, $this->air->refitAndServiceSquadrons($state, $data));
            $events = array_merge($events, $this->air->executeAirMissions($state, $data, $data->mapGraph(), 'land_support'));
        }

        // Transition to next phase
        $next = SequenceOfPlay::nextPhase($prevTurn, $prevOpStage, $prevPhase);
        $state->setTurn($next['turn']);
        $state->setOpstage($next['opstage']);
        $state->setPhase($next['phase']);

        // Reset per-OpStage / per-Game-Turn transient state
        if ($next['new_opstage']) {
            $this->resetStageState($state, $next['new_turn']);
        }

        // Set active_side according to phase & initiative
        $this->updateActiveSideForPhase($state, $next['phase']);

        // Roll initiative ONCE upon entering op_initiative so only the winner chooses move order (§7.1)
        if ($next['phase'] === SequenceOfPlay::OP_INITIATIVE) {
            $events = array_merge($events, $this->resolveInitiative($state, $data, null));
        }

        // Refresh FoW spotting
        FogOfWar::refreshSpotting($state, $data->mapGraph());

        $arr = LogisticsEngine::readState($state);
        $events[] = LogisticsEngine::makeEvent(
            $arr,
            'system',
            'engine',
            SequenceOfPlay::phaseRuleRef($next['phase']),
            sprintf(
                'Advanced phase: GT %d OpStage %d — %s (%s).',
                $next['turn'],
                $next['opstage'],
                SequenceOfPlay::phaseLabel($next['phase']),
                $next['phase']
            ),
            'phase_advance',
            ['turn' => $prevTurn, 'opstage' => $prevOpStage, 'phase' => $prevPhase],
            ['turn' => $next['turn'], 'opstage' => $next['opstage'], 'phase' => $next['phase']]
        );
        LogisticsEngine::writeState($state, $arr);

        // Execute newly entered automatic phase if requested
        if ($runEnteredAutomatic && $this->isAutomaticPhase($next['phase'])) {
            $newTag = "{$next['turn']}:{$next['opstage']}:{$next['phase']}";
            $events = array_merge($events, $this->runAutomaticPhase($state, $data));
            $arr = LogisticsEngine::readState($state);
            $arr['last_auto_phase_run'] = $newTag;
            LogisticsEngine::writeState($state, $arr);
        }

        return [
            'ok' => true,
            'events' => $events,
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
            'phase' => $state->phase(),
            'victory' => $state->victory(),
        ];
    }

    /**
     * Resolves initiative for the current Game-Turn / OpStage (§7, `initiative-ratings.json`).
     *
     * Rolls at most ONCE per (turn, opstage). Subsequent calls during the same OpStage
     * never re-roll; they only allow the established winner to choose `first_side`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function resolveInitiative(
        GameState $state,
        DataLoader $data,
        ?string $preferredFirstSide = null,
        ?string $declaringSide = null
    ): array {
        $arr = LogisticsEngine::readState($state);
        $turn = (int) ($arr['turn'] ?? 1);
        $opstage = (int) ($arr['opstage'] ?? 1);
        $stageTag = "{$turn}:{$opstage}";

        // Already rolled for this OpStage: NEVER re-roll; only let the winner set move order
        $existingWinner = $arr['initiative']['winner'] ?? null;
        if (($arr['initiative']['stage_tag'] ?? '') === $stageTag && is_string($existingWinner) && $existingWinner !== '') {
            if ($declaringSide !== null && $declaringSide !== $existingWinner) {
                return [];
            }
            if ($preferredFirstSide === null) {
                return [];
            }
            $first = $preferredFirstSide;
            $second = ($first === 'axis') ? 'cw' : 'axis';
            $arr['initiative']['first_side'] = $first;
            $arr['initiative']['second_side'] = $second;
            $arr['initiative']['choice_made'] = true;
            $arr['active_side'] = $existingWinner;
            $events = [
                LogisticsEngine::makeEvent(
                    $arr,
                    'system',
                    $existingWinner,
                    '7.1',
                    strtoupper($existingWinner) . " (initiative winner) selects " . strtoupper($first) . " to move first.",
                    'initiative_choice',
                    null,
                    $arr['initiative']
                ),
            ];
            LogisticsEngine::writeState($state, $arr);
            return $events;
        }

        $table = $data->table('initiative-ratings');

        // Fixed scenario initiative check
        $fixedSide = $arr['initiative']['fixed_side'] ?? null;
        $fixedThrough = $arr['initiative']['fixed_through'] ?? null;
        if ($fixedSide !== null && is_array($fixedThrough)) {
            $ftTurn = (int) ($fixedThrough['game_turn'] ?? 0);
            $ftStage = (int) ($fixedThrough['opstage'] ?? 3);
            if ($turn < $ftTurn || ($turn === $ftTurn && $opstage <= $ftStage)) {
                $winner = (string) $fixedSide;
                $canApplyChoice = $preferredFirstSide !== null && ($declaringSide === null || $declaringSide === $winner);
                $first = $canApplyChoice ? $preferredFirstSide : $winner;
                $second = ($first === 'axis') ? 'cw' : 'axis';
                $arr['initiative']['stage_tag'] = $stageTag;
                $arr['initiative']['winner'] = $winner;
                $arr['initiative']['first_side'] = $first;
                $arr['initiative']['second_side'] = $second;
                $arr['initiative']['choice_made'] = $canApplyChoice;
                $arr['active_side'] = $winner;
                $events = [
                    LogisticsEngine::makeEvent($arr, 'system', $winner, '7.1', "Scenario fixed initiative: " . strtoupper($winner) . " wins; first mover = {$first}.", 'initiative_fixed', null, $arr['initiative']),
                ];
                LogisticsEngine::writeState($state, $arr);
                return $events;
            }
        }

        // CW rating from calendar turn
        $cwRating = 3;
        foreach (($table['commonwealth'] ?? []) as $row) {
            if ($turn >= (int) ($row['turns']['from'] ?? 1) && $turn <= (int) ($row['turns']['to'] ?? 111)) {
                $cwRating = (int) ($row['rating'] ?? 3);
                break;
            }
        }

        // Axis rating: Rommel on map = 6, German combat unit on map = 3, else 1 (§7.2, §31.0 recall/raid penalty)
        $rommelOnMap = false;
        $germanCombatOnMap = false;
        foreach ($arr['units'] ?? [] as $u) {
            $hex = (string) ($u['hex'] ?? '');
            if ($hex === '' || in_array((string) ($u['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
                continue;
            }
            if (($u['id'] ?? '') === 'unit:de:rommel' && empty($arr['initiative']['rommel_in_germany'])) {
                $rommelOnMap = true;
            }
            if (($u['nation'] ?? '') === 'de' && ($u['side'] ?? '') === 'axis' && (int) ($u['strength_points'] ?? 0) > 0) {
                $germanCombatOnMap = true;
            }
        }

        $axisRating = $rommelOnMap ? 6 : ($germanCombatOnMap ? 3 : 1);
        if (!empty($arr['initiative']['rommel_in_germany']) || (int) ($arr['initiative']['rommel_raid_penalty_turns'] ?? 0) > 0) {
            $axisRating = min($axisRating, 3);
        }

        // §7.1: Re-roll initiative ties (max 10 re-rolls)
        $rerolls = 0;
        do {
            $axisRoll = LogisticsEngine::rollD6($arr);
            $cwRoll = LogisticsEngine::rollD6($arr);
            $axisTotal = $axisRoll + $axisRating;
            $cwTotal = $cwRoll + $cwRating;
            $rerolls++;
        } while ($axisTotal === $cwTotal && $rerolls < 10);

        $winner = ($axisTotal > $cwTotal) ? 'axis' : (($cwTotal > $axisTotal) ? 'cw' : ($axisRating >= $cwRating ? 'axis' : 'cw'));
        $canApplyChoice = $preferredFirstSide !== null && ($declaringSide === null || $declaringSide === $winner);
        $first = $canApplyChoice ? $preferredFirstSide : $winner;
        $second = ($first === 'axis') ? 'cw' : 'axis';

        $arr['initiative']['stage_tag'] = $stageTag;
        $arr['initiative']['axis_rating'] = $axisRating;
        $arr['initiative']['cw_rating'] = $cwRating;
        $arr['initiative']['winner'] = $winner;
        $arr['initiative']['first_side'] = $first;
        $arr['initiative']['second_side'] = $second;
        $arr['initiative']['choice_made'] = $canApplyChoice;
        $arr['initiative']['declared'] = ['axis' => $axisTotal, 'cw' => $cwTotal];
        $arr['active_side'] = $winner;

        $events = [
            LogisticsEngine::makeEvent(
                $arr,
                'system',
                $winner,
                '7.2',
                "Initiative: Axis {$axisRoll}+{$axisRating}={$axisTotal} vs CW {$cwRoll}+{$cwRating}={$cwTotal} => " . strtoupper($winner) . " wins (first={$first}).",
                'initiative_resolution',
                null,
                $arr['initiative']
            ),
        ];

        LogisticsEngine::writeState($state, $arr);
        return $events;
    }

    // =========================================================================
    // AUTOMATIC BOOKKEEPING PHASES
    // =========================================================================

    /**
     * @return array<int, array<string, mixed>>
     */
    private function runStoresAndProduction(GameState $state, DataLoader $data, MapGraph $map): array
    {
        $events = [];
        $events = array_merge($events, $this->logistics->processStoresExpenditure($state, $data, $map));
        $cwProd = $this->logistics->planStrategicProduction($state, $data, 'cw', []);
        $events = array_merge($events, $cwProd['events']);
        $axisProd = $this->logistics->planStrategicProduction($state, $data, 'axis', []);
        $events = array_merge($events, $axisProd['events']);
        $events = array_merge($events, $this->air->processMaltaConstruction($state, $data));
        return $events;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function runNavalConvoyPlanning(GameState $state, DataLoader $data, MapGraph $map): array
    {
        $events = [];
        $events = array_merge($events, $this->logistics->resolveAxisNavalConvoys($state, $data, $map));
        $events = array_merge($events, $this->air->executeAirMissions($state, $data, $map, 'strategic'));
        return $events;
    }

    /**
     * Processes ground & air reinforcements, CW fleet arrivals, and Rommel recall check (§4.43, §31.0, §34.8).
     *
     * @return array<int, array<string, mixed>>
     */
    private function runReinforcements(GameState $state, DataLoader $data, MapGraph $map): array
    {
        $arr = LogisticsEngine::readState($state);
        $turn = (int) ($arr['turn'] ?? 1);
        $events = [];

        if (!isset($arr['units']) || !is_array($arr['units'])) {
            $arr['units'] = [];
        }

        // 1. Check reinforcement-schedule.json (with E-035 errata!) for scheduled arrivals & withdrawals
        $sched = $data->table('reinforcement-schedule', true);
        $oa = $data->oa();
        $buildIndexes = GameState::loadBuildIndexes($data);
        foreach (($sched['rows'] ?? []) as $row) {
            if ((int) ($row['game_turn'] ?? 0) !== $turn) {
                continue;
            }
            $kind = (string) ($row['kind'] ?? 'arrives');
            $side = (string) ($row['side'] ?? 'cw');
            $rowTrucks = is_array($row['trucks'] ?? null) ? $row['trucks'] : null;
            $trucksAssigned = false;
            foreach (($row['units'] ?? []) as $uid) {
                if (!is_string($uid) || $uid === '') {
                    continue;
                }
                if ($kind === 'withdraws' && isset($arr['units'][$uid])) {
                    $arr['units'][$uid]['status'] = 'withdrawn';
                    $arr['units'][$uid]['hex'] = null;
                    $events[] = LogisticsEngine::makeEvent($arr, 'system', $side, '4.43/E-035', "Scheduled withdrawal: {$uid} removed from play.", 'unit_withdrawal');
                } elseif ($kind === 'arrives' && !isset($arr['units'][$uid])) {
                    $built = GameState::buildUnitFromOa(
                        $oa,
                        $uid,
                        $side,
                        null,
                        null,
                        $buildIndexes['uc'],
                        $buildIndexes['ws'],
                        $turn
                    );
                    if ($built !== null) {
                        $built['arrives'] = ['turn' => $turn, 'opstage' => (int) ($row['opstage'] ?? 1),
                            'alexandria' => in_array('Arrives in Alexandria.', $row['notes'] ?? [], true)];
                        $built['status'] = 'reinforcement';
                        if ($rowTrucks !== null && !$trucksAssigned) {
                            $built['trucks_assigned'] = [
                                'light' => (int) ($rowTrucks['light'] ?? 0),
                                'medium' => (int) ($rowTrucks['medium'] ?? 0),
                                'heavy' => (int) ($rowTrucks['heavy'] ?? 0),
                            ];
                            if (($built['trucks_assigned']['light'] + $built['trucks_assigned']['medium'] + $built['trucks_assigned']['heavy']) > 0 && ($built['cpa_base'] ?? 10) <= 10) {
                                $built['motorized'] = true;
                            }
                            $trucksAssigned = true;
                        }
                        $arr['units'][$uid] = $built;
                    }
                }
            }
        }

        // 2. Land every reinforcement that is due. The Commonwealth enters at Cairo unless its row names Alexandria,
        // within stacking (§20.12, §20.14); units with no friendly entry hex open to them wait for a later turn.
        $cityStacking = (float) array_column($data->table('terrain-effects', true)['rows'], 'stacking', 'terrain')['major-city'];
        foreach ($arr['units'] as $uid => $u) {
            if (($u['status'] ?? '') !== 'reinforcement' || (int) ($u['arrives']['turn'] ?? 999) > $turn) {
                continue;
            }
            $side = (string) ($u['side'] ?? 'cw');
            $entryHex = $u['hex'] ?? null;
            if ($entryHex === null) {
                LogisticsEngine::writeState($state, $arr);
                $load = [];
                foreach ($side === 'axis' ? ['A0126'] : (!empty($u['arrives']['alexandria']) ? ['E3613', 'E3714']
                    : ['E1730', 'E1829', 'E1830', 'E1930', 'E1931']) as $hex) {
                    $points = $state->stackingPointsInHex($hex, $side, false, $map);
                    if ($state->hexOwner($hex) !== GameState::enemySide($side) && $state->enemyUnitsInHex($hex, $side) === []
                        && ($side === 'axis' || $points + $state->unitStackingPoints(['hex' => $hex] + $u, $hex, $map) <= $cityStacking)) {
                        $load[$hex] = $points;
                    }
                }
                $entryHex = $load === [] ? null : (string) array_search(min($load), $load, true);
            }
            if ($entryHex !== null) {
                $arr['units'][$uid]['status'] = 'active';
                $arr['units'][$uid]['hex'] = $entryHex;
            } elseif ((int) $u['arrives']['turn'] !== $turn) {
                continue;
            }
            $events[] = LogisticsEngine::makeEvent($arr, 'system', $side, '4.43/E-035', "Reinforcement {$u['name']} ({$uid}) "
                . ($entryHex === null ? 'is waiting for room at a friendly entry hex.' : "arrived at {$entryHex}."), 'unit_reinforcement');
        }

        // 3. Rommel Germany recall roll (§31.0: 2d6 == 12 recalls Rommel for the turn)
        if (isset($arr['units']['unit:de:rommel']) && ($arr['units']['unit:de:rommel']['hex'] ?? null) !== null) {
            $recallRoll = LogisticsEngine::roll2D6($arr);
            $arr['initiative']['rommel_in_germany'] = ($recallRoll === 12);
            if ($recallRoll === 12) {
                $events[] = LogisticsEngine::makeEvent($arr, 'system', 'axis', '31.0', 'Rommel recalled to Germany for this Game-Turn (rolled 12); Axis initiative capped at 3.', 'rommel_recall');
            }
        }

        LogisticsEngine::writeState($state, $arr);

        // 4. Air reinforcements & CW Fleet schedule
        $events = array_merge($events, $this->air->processAirReinforcements($state, $data));
        $events = array_merge($events, $this->air->processCwFleetSchedule($state, $data));

        return $events;
    }

    /**
     * Rolls seasonal weather (`weather.json` + E-025 errata, `foul-weather-location.json`),
     * triggers hot weather evaporation (§29.34), refills dry wells on rainstorm (§52.15),
     * and applies sandstorm refit penalties (§38.37).
     *
     * @return array<int, array<string, mixed>>
     */
    private function runWeather(GameState $state, DataLoader $data, MapGraph $map): array
    {
        $arr = LogisticsEngine::readState($state);
        $turn = (int) ($arr['turn'] ?? 1);
        $calendar = $data->table('calendar');
        $seasons = $data->table('seasons');
        $season = SequenceOfPlay::seasonForTurn($calendar, $seasons, $turn);

        $weatherTable = $data->table('weather', true); // E-025 applied!
        $d66 = LogisticsEngine::rollD66($arr);
        $condition = 'normal';

        foreach (($weatherTable['rows'] ?? []) as $row) {
            if (($row['season'] ?? '') !== $season) {
                continue;
            }
            foreach (($row['weather'] ?? []) as $condName => $band) {
                if (is_array($band) && $d66 >= (int) ($band['from'] ?? 99) && $d66 <= (int) ($band['to'] ?? 0)) {
                    $condition = (string) $condName;
                    break 2;
                }
            }
        }

        $affectedSheets = [];
        $deltaNormal = false;
        if ($condition === 'hot') {
            $affectedSheets = ['A', 'B', 'C', 'D', 'E'];
        } elseif ($condition === 'sandstorm' || $condition === 'rainstorm') {
            $locTable = $data->table('foul-weather-location');
            $locDie = LogisticsEngine::rollD6($arr);
            foreach (($locTable['rows'] ?? []) as $r) {
                if ((int) ($r['die'] ?? 0) === $locDie) {
                    $affectedSheets = $r['sections'] ?? ['B', 'C'];
                    $deltaNormal = (bool) ($r['delta_sandstorm_is_normal'] ?? false);
                    break;
                }
            }
        }

        $prevWeather = $arr['weather'] ?? [];
        $arr['weather'] = [
            'season' => $season,
            'condition' => $condition,
            'affected_sheets' => $affectedSheets,
            'delta_sandstorm_is_normal' => $deltaNormal,
            'water_mult' => ($condition === 'hot') ? 2 : 1,
        ];

        $events = [
            LogisticsEngine::makeEvent(
                $arr,
                'system',
                'engine',
                '29.6/E-025',
                sprintf('Weather (%s, d66=%d): %s%s.', $season, $d66, strtoupper($condition), $affectedSheets !== [] ? ' on sheets [' . implode(',', $affectedSheets) . ']' : ''),
                'weather_roll',
                $prevWeather,
                $arr['weather']
            ),
        ];

        // §52.15: Rainstorm instantly refills all depleted wells on affected map sheets!
        if ($condition === 'rainstorm' && $affectedSheets !== [] && isset($arr['logistics']['wells']) && is_array($arr['logistics']['wells'])) {
            $refilled = 0;
            foreach ($arr['logistics']['wells'] as $wHex => &$well) {
                if (($well['status'] ?? '') === 'dry' && in_array(substr((string) $wHex, 0, 1), $affectedSheets, true)) {
                    $well['status'] = 'working';
                    $refilled++;
                }
            }
            unset($well);
            if ($refilled > 0) {
                $events[] = LogisticsEngine::makeEvent($arr, 'logistics', 'engine', '52.15', "Rainstorm refilled {$refilled} depleted desert wells.", 'wells_refilled');
            }
        }

        LogisticsEngine::writeState($state, $arr);

        // §29.34 / §49.3: Hot weather immediately evaporates 5% of fuel & water in dumps/convoys (sparing unit tanks!)
        if ($condition === 'hot') {
            $events = array_merge($events, $this->logistics->applyFuelEvaporation($state, $data, true));
        }

        return $events;
    }

    /**
     * Repairs ships in Alexandria, recovers undamaged ports (+1 efficiency up to max - blockship - mines, §55.18),
     * and recovers broken-down vehicles / pilots.
     *
     * @return array<int, array<string, mixed>>
     */
    private function runRepairAndRecovery(GameState $state, DataLoader $data, MapGraph $map): array
    {
        $events = [];

        // 1. CW Fleet ship repairs in Alexandria (§30.37)
        $fleetRes = $this->air->executeCwFleetAction($state, $data, $map, ['mode' => 'repair']);
        $events = array_merge($events, $fleetRes['events']);

        // 2. Undamaged port efficiency recovery (§55.18: +1 level up to max - blockship - mines)
        $arr = LogisticsEngine::readState($state);
        if (isset($arr['logistics']['ports']) && is_array($arr['logistics']['ports'])) {
            foreach ($arr['logistics']['ports'] as $pid => &$port) {
            $max = (int) ($port['max_level'] ?? 1);
            $blocked = (int) ($port['blockship_penalty'] ?? 0);
            $mines = (int) ($port['mines'] ?? (!empty($port['mined']) ? 1 : 0));
            $ceiling = max(0, $max - $blocked - $mines);
            $dmg = (int) ($port['damage'] ?? 0);
            if ($dmg > 0 && (int) ($port['efficiency'] ?? 0) < $ceiling) {
                $port['damage'] = max(0, $dmg - 1);
                $port['efficiency'] = min($ceiling, (int) ($port['efficiency'] ?? 0) + 1);
                $events[] = LogisticsEngine::makeEvent($arr, 'logistics', (string) ($port['side'] ?? 'cw'), '55.18', "Port {$pid} recovered +1 efficiency level (now {$port['efficiency']}/{$max}).", 'port_recovery');
            }
            }
            unset($port);
        }

        // 3. Advance ongoing engineering construction & repair broken vehicles via EngineeringEngine
        LogisticsEngine::writeState($state, $arr);
        if (class_exists(EngineeringEngine::class)) {
            $eng = new EngineeringEngine();
            $constRes = $eng->advanceConstruction($state, $map, $data);
            if (!empty($constRes['events']) && is_array($constRes['events'])) {
                $events = array_merge($events, $constRes['events']);
            }
            foreach (array_keys($state->markers()['broken_vehicles'] ?? []) as $mId) {
                $bv = $state->markers()['broken_vehicles'][$mId] ?? null;
                if (!is_array($bv) || !empty($bv['abandoned_salt_marsh'])) {
                    continue;
                }
                if (!empty($bv['destroyed'])) {
                    $rep = $eng->repairDestroyedTank($state, $map, $data, (string) $mId);
                } else {
                    $rep = $eng->repairBrokenVehicles($state, $map, $data, (string) $mId, 'field');
                }
                if (!empty($rep['events']) && is_array($rep['events'])) {
                    $events = array_merge($events, $rep['events']);
                }
            }
        }
        if (class_exists(OrganizationEngine::class)) {
            $org = new OrganizationEngine();
            $restRes = $org->processRestRecovery($state);
            if (!empty($restRes['events']) && is_array($restRes['events'])) {
                $events = array_merge($events, $restRes['events']);
            }
            $trainRes = $org->advanceTraining($state, $data);
            if (!empty($trainRes['events']) && is_array($trainRes['events'])) {
                $events = array_merge($events, $trainRes['events']);
            }
        }

        return $events;
    }

    // =========================================================================
    // SCENARIO VICTORY EVALUATION (ALL 9 SCENARIOS + CAMPAIGN §64.7 AUTO VICTORIES)
    // =========================================================================

    /**
     * Evaluates automatic victories (Campaign Game §64.71 & §64.72) every stage and full
     * end-of-scenario victory conditions (`levels`, `points` + `ratios`/`margins`, `cut_off`, `toe_on_sheet`)
     * for all 9 scenarios!
     *
     * @return array{victory: array<string, mixed>, events: array<int, array<string, mixed>>}
     */
    public function evaluateVictory(GameState $state, DataLoader $data): array
    {
        $arr = LogisticsEngine::readState($state);
        $map = $data->mapGraph();
        $scenarioId = (string) ($arr['scenario_id'] ?? 'scenario:campaign-game');
        $scenario = $data->scenario($scenarioId, false);
        $vicDef = $scenario['victory'] ?? [];
        $turn = (int) ($arr['turn'] ?? 1);
        $opstage = (int) ($arr['opstage'] ?? 1);
        $endTurn = (int) ($scenario['end']['game_turn'] ?? 111);
        $endOpStage = (int) ($scenario['end']['opstage'] ?? 3);

        $events = [];
        $isCampaignStyle = in_array($scenarioId, ['scenario:campaign-game', 'scenario:short-campaign-game', 'scenario:desert-fox-campaign'], true);

        // 1. Campaign Game Automatic Victories (§64.71 & §64.72) — checked EVERY stage!
        if ($isCampaignStyle) {
            // §64.71 Axis Automatic Victory: occupy ALL hexes of Alexandria & Cairo for 1 full Game-Turn (3 OpStages)
            // with convoy supply route <= 90 truck MP to dump/Tobruk/Tripoli
            $alexCairoHexes = ['E3613', 'E3714', 'E1730', 'E1829', 'E1830', 'E1930', 'E1931'];
            $axisHoldsAllEgypt = true;
            foreach ($alexCairoHexes as $h) {
                if (!$this->sideControlsHex($arr, $h, 'axis')) {
                    $axisHoldsAllEgypt = false;
                    break;
                }
            }
            if ($axisHoldsAllEgypt) {
                $route = $this->logistics->traceSupplyRoute($state, $map, 'E3613', 'axis', 90);
                if ($route !== null) {
                    $holdStages = (int) ($arr['victory']['details']['axis_egypt_hold_stages'] ?? 0) + 1;
                    $arr['victory']['details']['axis_egypt_hold_stages'] = $holdStages;
                    if ($holdStages >= 3) {
                        $arr['victory']['status'] = 'axis_victory';
                        $arr['victory']['level'] = 'strategic';
                        $arr['victory']['details']['reason'] = 'Axis automatic victory (§64.71): held Alexandria and Cairo in supply (<=90 MP) for a full Game-Turn.';
                        $events[] = LogisticsEngine::makeEvent($arr, 'system', 'axis', '64.71', $arr['victory']['details']['reason'], 'automatic_victory', null, $arr['victory']);
                        LogisticsEngine::writeState($state, $arr);
                        return ['victory' => $arr['victory'], 'events' => $events];
                    }
                } else {
                    $arr['victory']['details']['axis_egypt_hold_stages'] = 0;
                }
            } else {
                $arr['victory']['details']['axis_egypt_hold_stages'] = 0;
            }

            // §64.72 Commonwealth Automatic Victory: from GT 35 OpStage 1 onwards, if NO Axis land combat unit
            // on the map can trace a convoy route <= 60 truck MP to a dump/Tobruk/Tripoli -> immediate CW victory!
            if ($turn >= 35) {
                $anyAxisOnMap = false;
                $anyAxisSupplied = false;
                foreach ($arr['units'] ?? [] as $u) {
                    if (($u['side'] ?? '') !== 'axis' || ($u['hex'] ?? null) === null) {
                        continue;
                    }
                    if (in_array((string) ($u['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered', 'broken_down'], true)) {
                        continue;
                    }
                    if ((int) ($u['strength_points'] ?? 0) <= 0) {
                        continue;
                    }
                    $anyAxisOnMap = true;
                    if ($this->logistics->traceSupplyRoute($state, $map, (string) $u['hex'], 'axis', 60) !== null) {
                        $anyAxisSupplied = true;
                        break;
                    }
                }
                if (!$anyAxisOnMap || !$anyAxisSupplied) {
                    $arr['victory']['status'] = 'cw_victory';
                    $arr['victory']['level'] = 'strategic';
                    $arr['victory']['details']['reason'] = 'Commonwealth automatic victory (§64.72): no Axis combat unit on the map can trace supply within 60 truck MP.';
                    $events[] = LogisticsEngine::makeEvent($arr, 'system', 'cw', '64.72', $arr['victory']['details']['reason'], 'automatic_victory', null, $arr['victory']);
                    LogisticsEngine::writeState($state, $arr);
                    return ['victory' => $arr['victory'], 'events' => $events];
                }
            }
        }

        // Compute live VP tally for UI/telemetry even mid-scenario
        $axisVp = 0.0;
        $cwVp = 0.0;
        foreach (($vicDef['points'] ?? []) as $ptRow) {
            $hexes = $this->resolveObjectiveHexes($ptRow, $map);
            if ($hexes === []) {
                continue;
            }
            if ($this->sideControlsAllHexes($arr, $hexes, 'axis')) {
                $axisVp += (float) ($ptRow['axis'] ?? 0);
            } elseif ($this->sideControlsAllHexes($arr, $hexes, 'cw')) {
                $cwVp += (float) ($ptRow['cw'] ?? 0);
            }
        }
        $arr['victory']['axis_vp'] = $axisVp;
        $arr['victory']['cw_vp'] = $cwVp;

        // 2. End-of-scenario victory evaluation
        $isScenarioEnd = ($turn > $endTurn) || ($turn === $endTurn && $opstage >= $endOpStage);
        if (!$isScenarioEnd) {
            LogisticsEngine::writeState($state, $arr);
            return ['victory' => $arr['victory'], 'events' => $events];
        }

        // Cut-off check (e.g., Italian Campaign: if no Italian combat unit can trace supply to Nofilia -> CW strategic)
        if (isset($vicDef['cut_off'])) {
            $co = $vicDef['cut_off'];
            $cutSide = (string) ($co['side'] ?? 'axis');
            $targetHexes = $this->resolveTraceTargets($co['trace'] ?? [], $map);
            $anySupplied = false;
            foreach ($arr['units'] ?? [] as $u) {
                if (($u['side'] ?? '') !== $cutSide || ($u['hex'] ?? null) === null || (int) ($u['strength_points'] ?? 0) <= 0) {
                    continue;
                }
                if ($this->logistics->traceSupplyRoute($state, $map, (string) $u['hex'], $cutSide, 120, $targetHexes) !== null) {
                    $anySupplied = true;
                    break;
                }
            }
            if (!$anySupplied) {
                $winner = (string) ($co['winner'] ?? 'cw');
                $arr['victory']['status'] = $winner . '_victory';
                $arr['victory']['level'] = (string) ($co['level'] ?? 'strategic');
                $arr['victory']['details']['reason'] = strtoupper($cutSide) . ' cut off from supply at scenario end.';
                $events[] = LogisticsEngine::makeEvent($arr, 'system', $winner, '60.8', $arr['victory']['details']['reason'], 'scenario_victory', null, $arr['victory']);
                LogisticsEngine::writeState($state, $arr);
                return ['victory' => $arr['victory'], 'events' => $events];
            }
        }

        $kind = (string) ($vicDef['kind'] ?? 'points');
        if ($kind === 'levels') {
            $resolved = $this->evaluateLevelsVictory($state, $arr, $map, $vicDef);
            $arr['victory'] = array_merge($arr['victory'], $resolved);
        } else {
            // 'points' with either 'ratios' (Campaign Game §64.76) or 'margins' (Crusader, Italian Campaign, Long Retreat)
            if (isset($vicDef['ratios'])) {
                $resolved = $this->evaluateRatioVictory($axisVp, $cwVp, $vicDef['ratios']);
            } else {
                $resolved = $this->evaluateMarginVictory($axisVp, $cwVp, $vicDef['margins'] ?? []);
            }
            $arr['victory'] = array_merge($arr['victory'], $resolved);
        }

        $events[] = LogisticsEngine::makeEvent(
            $arr,
            'system',
            'engine',
            '64.7',
            sprintf('Scenario %s concluded: %s (%s) [Axis %.1f VP vs CW %.1f VP].', $scenarioId, $arr['victory']['status'], (string) ($arr['victory']['level'] ?? 'none'), $axisVp, $cwVp),
            'scenario_end_victory',
            null,
            $arr['victory']
        );

        LogisticsEngine::writeState($state, $arr);
        return ['victory' => $arr['victory'], 'events' => $events];
    }

    // =========================================================================
    // INTERNAL HELPERS
    // =========================================================================

    private function resetStageState(GameState $state, bool $newTurn): void
    {
        $arr = LogisticsEngine::readState($state);
        $rommelHex = null;
        if (isset($arr['units']['unit:de:rommel']) && ($arr['units']['unit:de:rommel']['status'] ?? '') === 'active') {
            $rommelHex = $arr['units']['unit:de:rommel']['hex'] ?? null;
        }

        if (isset($arr['units']) && is_array($arr['units'])) {
            foreach ($arr['units'] as $uid => &$u) {
                $u['cpa_used'] = 0.0;
                $u['cpa_excess'] = 0;
                $u['moved_this_stage'] = false;
                $u['fought_this_stage'] = false;
                $u['bombed_pinned'] = false;
                $u['engaged'] = false;
                $u['retreated_before_assault'] = false;
                $u['released_from_reserve'] = 0;
                $u['breakdown_points'] = 0.0;
                $u['breakdown_last_col'] = -1;
                $u['rommel_cpa_bonus'] = ($rommelHex !== null && ($u['side'] ?? '') === 'axis' && ($u['hex'] ?? null) === $rommelHex);
                if (($u['status'] ?? '') === 'pinned') {
                    $u['status'] = 'active';
                }
            }
            unset($u);
        }

        if (isset($arr['markers']['broken_vehicles']) && is_array($arr['markers']['broken_vehicles'])) {
            foreach ($arr['markers']['broken_vehicles'] as $mId => &$bv) {
                $bv['towed_this_stage'] = false;
            }
            unset($bv);
        }

        if (isset($arr['logistics']['convoys']) && is_array($arr['logistics']['convoys'])) {
            foreach ($arr['logistics']['convoys'] as $cid => &$c) {
                $c['cpa_used'] = 0.0;
                $c['leapfrog_locked'] = false;
            }
            unset($c);
        }

        // R-080: port capacity resets every Operations Stage
        if (isset($arr['logistics']['ports']) && is_array($arr['logistics']['ports'])) {
            foreach ($arr['logistics']['ports'] as $pid => &$p) {
                $p['tonnage_used_this_turn'] = 0.0;
            }
            unset($p);
        }

        $arr['logistics']['railroad']['trains_used'] = 0;

        if ($newTurn) {
            $arr['initiative']['declared'] = ['axis' => null, 'cw' => null];
            if ((int) ($arr['initiative']['rommel_raid_penalty_turns'] ?? 0) > 0) {
                $arr['initiative']['rommel_raid_penalty_turns']--;
            }
        }

        LogisticsEngine::writeState($state, $arr);
    }

    private function updateActiveSideForPhase(GameState $state, string $phase): void
    {
        $init = $state->initiative();
        $first = $init['first_side'] ?? 'axis';
        $second = $init['second_side'] ?? 'cw';

        $active = match ($phase) {
            SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST => (string) $first,
            SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND => (string) $second,
            SequenceOfPlay::OP_CW_FLEET => 'cw',
            default => null,
        };
        $state->setActiveSide($active);
    }

    /**
     * @param array<string, mixed> $arr
     * @param array<string, mixed> $vicDef
     * @return array{status: string, level: ?string, details: array<string, mixed>}
     */
    private function evaluateLevelsVictory(GameState $state, array $arr, MapGraph $map, array $vicDef): array
    {
        $rank = ['strategic' => 3, 'decisive' => 2, 'tactical' => 1];
        $bestSide = null;
        $bestLevel = null;
        $bestRank = 0;

        foreach (($vicDef['levels'] ?? []) as $lvl) {
            $side = (string) ($lvl['side'] ?? 'axis');
            $levelName = (string) ($lvl['level'] ?? 'tactical');
            $allMet = true;
            $traceTargets = isset($lvl['supply_trace']) ? $this->resolveTraceTargets($lvl['supply_trace'], $map) : null;

            foreach (($lvl['all_of'] ?? []) as $cond) {
                $hold = $cond['hold'] ?? [];
                if (isset($hold['region'])) {
                    // e.g. Rommel's Arrival R-187: 2 Egyptian villages/major cities
                    $needed = (int) ($cond['count'] ?? 1);
                    $kinds = $cond['place_kinds'] ?? ['village', 'major-city'];
                    $heldPlaces = 0;
                    $alexCounted = false;
                    foreach ($map->places() as $pid => $pl) {
                        if (!in_array((string) ($pl['kind'] ?? ''), $kinds, true)) {
                            continue;
                        }
                        $pHexes = $pl['hexes'] ?? (isset($pl['hex']) ? [$pl['hex']] : []);
                        if ($pHexes === []) {
                            continue;
                        }
                        $hInfo = $map->hex($pHexes[0]);
                        if (strtolower((string) ($hInfo['country'] ?? '')) !== strtolower((string) $hold['region'])) {
                            continue;
                        }
                        if (in_array($pid, ['alexandria-east', 'alexandria-west'], true)) {
                            if (!$alexCounted && $this->sideControlsAllHexes($arr, $pHexes, $side)) {
                                $alexCounted = true;
                                $heldPlaces++;
                            }
                            continue;
                        }
                        if ($this->sideControlsAllHexes($arr, $pHexes, $side)) {
                            $heldPlaces++;
                        }
                    }
                    if ($heldPlaces < $needed) {
                        $allMet = false;
                        break;
                    }
                    continue;
                }

                $hexes = $this->resolveObjectiveHexes($hold, $map);
                $anyHex = !empty($cond['any_hex']);
                $matchedHex = null;
                if ($anyHex) {
                    foreach ($hexes as $h) {
                        if ($this->sideControlsHex($arr, $h, $side)) {
                            $matchedHex = $h;
                            break;
                        }
                    }
                    if ($matchedHex === null) {
                        $allMet = false;
                        break;
                    }
                } else {
                    if (!$this->sideControlsAllHexes($arr, $hexes, $side)) {
                        $allMet = false;
                        break;
                    }
                    $matchedHex = $hexes[0] ?? null;
                }

                if ($traceTargets !== null && $matchedHex !== null) {
                    if ($this->logistics->traceSupplyRoute($state, $map, $matchedHex, $side, 120, $traceTargets) === null) {
                        $allMet = false;
                        break;
                    }
                }
            }

            if ($allMet && ($rank[$levelName] ?? 0) > $bestRank) {
                $bestRank = $rank[$levelName] ?? 1;
                $bestSide = $side;
                $bestLevel = $levelName;
            }
        }

        if ($bestSide !== null) {
            return ['status' => $bestSide . '_victory', 'level' => $bestLevel, 'details' => ['evaluated' => 'levels']];
        }

        // The Last Chance fallback: toe_on_sheet (R-183)
        if (isset($vicDef['toe_on_sheet'])) {
            $tos = $vicDef['toe_on_sheet'];
            $excl = $tos['exclude'] ?? [];
            $scores = ['axis' => 0, 'cw' => 0];
            foreach ($arr['units'] ?? [] as $uid => $u) {
                if (in_array($uid, $excl, true) || ($u['hex'] ?? null) === null) {
                    continue;
                }
                if (in_array((string) ($u['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered', 'broken_down'], true)) {
                    continue;
                }
                $side = (string) ($u['side'] ?? '');
                $targetSheet = (string) ($tos['sheets'][$side] ?? '');
                if ($targetSheet !== '' && substr((string) $u['hex'], 0, 1) === $targetSheet) {
                    $scores[$side] += (int) ($u['strength_points'] ?? 0);
                }
            }
            if ($scores['axis'] > $scores['cw']) {
                return ['status' => 'axis_victory', 'level' => (string) ($tos['level'] ?? 'tactical'), 'details' => ['toe_on_sheet' => $scores]];
            }
            if ($scores['cw'] > $scores['axis']) {
                return ['status' => 'cw_victory', 'level' => (string) ($tos['level'] ?? 'tactical'), 'details' => ['toe_on_sheet' => $scores]];
            }
            return ['status' => 'draw', 'level' => 'draw', 'details' => ['toe_on_sheet' => $scores]];
        }

        return ['status' => 'draw', 'level' => 'draw', 'details' => ['evaluated' => 'levels_none_met']];
    }

    /**
     * @param array<int, array<string, mixed>> $ratios
     * @return array{status: string, level: string, details: array<string, mixed>}
     */
    private function evaluateRatioVictory(float $axisVp, float $cwVp, array $ratios): array
    {
        if (abs($axisVp - $cwVp) < 1e-6) {
            return ['status' => 'draw', 'level' => 'draw', 'details' => ['ratio' => 1.0]];
        }
        $winner = ($axisVp > $cwVp) ? 'axis' : 'cw';
        $larger = max($axisVp, $cwVp);
        $smaller = min($axisVp, $cwVp);
        if ($smaller <= 0.0) {
            return ['status' => $winner . '_victory', 'level' => 'strategic', 'details' => ['ratio' => null, 'uncontested' => true]];
        }
        $ratio = $larger / $smaller;
        foreach ($ratios as $row) {
            if ($ratio > (float) ($row['over'] ?? 0.0)) {
                return ['status' => $winner . '_victory', 'level' => (string) ($row['level'] ?? 'tactical'), 'details' => ['ratio' => round($ratio, 3)]];
            }
        }
        return ['status' => 'draw', 'level' => 'draw', 'details' => ['ratio' => round($ratio, 3)]];
    }

    /**
     * @param array<int, array<string, mixed>> $margins
     * @return array{status: string, level: string, details: array<string, mixed>}
     */
    private function evaluateMarginVictory(float $axisVp, float $cwVp, array $margins): array
    {
        $diff = abs($axisVp - $cwVp);
        $winner = ($axisVp > $cwVp) ? 'axis' : (($cwVp > $axisVp) ? 'cw' : null);

        foreach ($margins as $row) {
            $min = (float) ($row['min'] ?? 0);
            if ($diff >= $min) {
                $rowSide = $row['side'] ?? null;
                $level = (string) ($row['level'] ?? 'draw');
                if ($rowSide !== null) {
                    return ['status' => $rowSide . '_victory', 'level' => $level, 'details' => ['margin' => $diff]];
                }
                if ($winner === null || $level === 'draw') {
                    return ['status' => 'draw', 'level' => 'draw', 'details' => ['margin' => $diff]];
                }
                return ['status' => $winner . '_victory', 'level' => $level, 'details' => ['margin' => $diff]];
            }
        }
        return ['status' => 'draw', 'level' => 'draw', 'details' => ['margin' => $diff]];
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function sideControlsHex(array $arr, string $hex, string $side): bool
    {
        $hasFriendly = false;
        $hasEnemy = false;
        foreach ($arr['units'] ?? [] as $u) {
            if (($u['hex'] ?? '') !== $hex) {
                continue;
            }
            if (in_array((string) ($u['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered', 'broken_down'], true)) {
                continue;
            }
            if ((int) ($u['strength_points'] ?? 0) <= 0) {
                continue;
            }
            if (($u['side'] ?? '') === $side) {
                $hasFriendly = true;
            } else {
                $hasEnemy = true;
            }
        }
        if ($hasEnemy) {
            return false;
        }
        if ($hasFriendly) {
            return true;
        }
        // Persistent hex control fallback when hex is currently unoccupied
        return ($arr['hex_control'][$hex] ?? null) === $side;
    }

    /**
     * @param array<string, mixed> $arr
     * @param string[] $hexes
     */
    private function sideControlsAllHexes(array $arr, array $hexes, string $side): bool
    {
        if ($hexes === []) {
            return false;
        }
        foreach ($hexes as $h) {
            if (!$this->sideControlsHex($arr, $h, $side)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, mixed> $obj
     * @return string[]
     */
    private function resolveObjectiveHexes(array $obj, MapGraph $map): array
    {
        if (isset($obj['hexes']) && is_array($obj['hexes'])) {
            return array_values($obj['hexes']);
        }
        if (isset($obj['place'])) {
            $pl = $map->place((string) $obj['place']);
            if ($pl !== null) {
                return $pl['hexes'] ?? (isset($pl['hex']) ? [(string) $pl['hex']] : []);
            }
        }
        return [];
    }

    /**
     * @param array<string, mixed> $trace
     * @return string[]
     */
    private function resolveTraceTargets(array $trace, MapGraph $map): array
    {
        $out = [];
        foreach (($trace['hexes'] ?? []) as $h) {
            $out[] = (string) $h;
        }
        foreach (($trace['places'] ?? []) as $pSlug) {
            $pl = $map->place((string) $pSlug);
            if ($pl !== null) {
                foreach (($pl['hexes'] ?? (isset($pl['hex']) ? [$pl['hex']] : [])) as $h) {
                    $out[] = (string) $h;
                }
            }
        }
        if (isset($trace['sheet'])) {
            $targetSheet = (string) $trace['sheet'];
            foreach ($map->allHexes() as $hid => $hInfo) {
                if (($hInfo['sheet'] ?? '') === $targetSheet) {
                    $out[] = (string) $hid;
                    if (count($out) >= 20) {
                        break;
                    }
                }
            }
        }
        return array_values(array_unique($out));
    }
}
