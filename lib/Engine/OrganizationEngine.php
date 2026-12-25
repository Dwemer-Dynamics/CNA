<?php

declare(strict_types=1);

namespace CNA\Engine;

use CNA\Data\DataLoader;
use CNA\Data\MapGraph;

/**
 * Organisation, Initiative, Weather, Reinforcements/Withdrawals, Replacements/Training,
 * Prisoners, and Special Raids Engine (SPI §§4.43, 6.24, 7, 17.3, 19, 20, 27, 28, 29, 30.4, 31
 * + Errata E-011..E-016, E-024..E-029, E-035).
 */
final class OrganizationEngine
{
    private const array CW_TRAINING_HEXES = ['E1730', 'E1829', 'E1830', 'E1930', 'E1931', 'E1430', 'E3613', 'E3714'];

    /**
     * Determines Initiative for the current Game-Turn using initiative-ratings.json (SPI §7, §31).
     *
     * @param array<string, mixed> $options ['forced_axis_roll' => ?int, 'forced_cw_roll' => ?int, 'forced_rommel_recall' => ?int]
     * @return array<string, mixed>
     */
    public function determineInitiative(GameState $state, DataLoader $data, array $options = []): array
    {
        $turn = $state->turn();
        $opstage = $state->opstage();
        $init = $state->initiative();
        $events = [];

        $table = $data->table('initiative-ratings', true);
        $rng = $state->getRng();

        // Commonwealth rating by Game-Turn (3 for 1-42, 4 for 43-90, 5 for 91-111)
        $cwRating = 3;
        foreach (($table['commonwealth'] ?? []) as $row) {
            if ($turn >= (int) $row['turns']['from'] && $turn <= (int) $row['turns']['to']) {
                $cwRating = (int) $row['rating'];
                break;
            }
        }

        // Rommel recall check (SPI 31.0): 2d6 == 12 sends Rommel to Germany for the turn
        $rommelOnMap = false;
        $germanCombatOnMap = false;
        foreach ($state->units() as $u) {
            if (($u['side'] ?? '') !== 'axis' || empty($u['hex'])) {
                continue;
            }
            if (in_array($u['status'] ?? 'active', ['eliminated', 'surrendered', 'withdrawn', 'reinforcement'], true)) {
                continue;
            }
            if (($u['unit_type'] ?? '') === 'commander' || str_contains(strtolower((string) $u['id']), 'rommel')) {
                $rommelOnMap = true;
            }
            if (($u['nation'] ?? '') === 'de' && $state->isCombatUnit($u)) {
                $germanCombatOnMap = true;
            }
        }

        $rommelInGermany = false;
        if ($rommelOnMap) {
            $recallRoll = isset($options['forced_rommel_recall']) ? (int) $options['forced_rommel_recall'] : $rng->twoD6();
            if ($recallRoll === 12) {
                $rommelInGermany = true;
                $events[] = $state->recordEvent(
                    'system',
                    'axis',
                    "Rommel recalled to Germany for Game-Turn {$turn} (rolled 12); Axis initiative drops to 3.",
                    'SPI 31.0',
                    ['rommel_in_germany' => false],
                    ['rommel_in_germany' => true, 'roll' => $recallRoll]
                );
            }
        }
        $init['rommel_in_germany'] = $rommelInGermany;

        // Check Raid on Rommel temporary penalty (2 turns pinned at rating 3)
        $raidPenalty = max(0, (int) ($init['rommel_raid_penalty_turns'] ?? 0));
        if ($raidPenalty > 0) {
            $init['rommel_raid_penalty_turns'] = $raidPenalty - 1;
        }

        $axisSituation = 'no-german-combat-units';
        if ($rommelOnMap && !$rommelInGermany && $raidPenalty === 0) {
            $axisSituation = 'rommel-on-map';
        } elseif ($germanCombatOnMap || $rommelOnMap) {
            $axisSituation = 'german-land-combat-units-no-rommel';
        }

        $axisRating = 1;
        foreach (($table['axis'] ?? []) as $row) {
            if (($row['situation'] ?? '') === $axisSituation) {
                $axisRating = (int) $row['rating'];
                break;
            }
        }

        $init['axis_rating'] = $axisRating;
        $init['cw_rating'] = $cwRating;

        // Check scenario fixed initiative override (SPI 7.12)
        $fixedSide = $init['fixed_side'] ?? null;
        $fixedThrough = $init['fixed_through'] ?? null;
        $withinFixed = false;
        if (is_string($fixedSide) && is_array($fixedThrough)) {
            $ftTurn = (int) ($fixedThrough['game_turn'] ?? 0);
            $ftStage = (int) ($fixedThrough['opstage'] ?? 3);
            if ($turn < $ftTurn || ($turn === $ftTurn && $opstage <= $ftStage)) {
                $withinFixed = true;
            }
        }

        if ($withinFixed) {
            $winner = (string) $fixedSide;
            $axisRoll = null;
            $cwRoll = null;
        } else {
            do {
                $axisRoll = isset($options['forced_axis_roll']) ? (int) $options['forced_axis_roll'] : $rng->d6();
                $cwRoll = isset($options['forced_cw_roll']) ? (int) $options['forced_cw_roll'] : $rng->d6();
                $axisTotal = $axisRoll + $axisRating;
                $cwTotal = $cwRoll + $cwRating;
                // Break loop on forced tie to avoid infinite loop in tests
                if ($axisTotal === $cwTotal && (isset($options['forced_axis_roll']) || isset($options['forced_cw_roll']))) {
                    $options['forced_axis_roll'] = null;
                    $options['forced_cw_roll'] = null;
                }
            } while ($axisTotal === $cwTotal);

            $winner = $axisTotal > $cwTotal ? 'axis' : 'cw';
        }

        $init['winner'] = $winner;
        $init['first_side'] = $winner;
        $init['second_side'] = GameState::enemySide($winner);
        $init['declared'] = ['axis' => $axisRoll, 'cw' => $cwRoll];
        $state->setInitiative($init);
        $state->syncRng($rng);

        $events[] = $state->recordEvent(
            'system',
            $winner,
            "Initiative for GT {$turn}: {$winner} wins (Axis rating {$axisRating}" . ($axisRoll !== null ? "+{$axisRoll}" : ' [fixed]') . " vs CW rating {$cwRating}" . ($cwRoll !== null ? "+{$cwRoll}" : '') . ").",
            'SPI 7.1, 7.2',
            null,
            $init
        );

        return [
            'winner' => $winner,
            'axis_rating' => $axisRating,
            'cw_rating' => $cwRating,
            'axis_roll' => $axisRoll,
            'cw_roll' => $cwRoll,
            'rommel_in_germany' => $rommelInGermany,
            'events' => $events,
        ];
    }

    /**
     * Initiative holder chooses who acts first (Player A) for the current Operations Stage (SPI 7.13).
     *
     * @return array<string, mixed>
     */
    public function declareInitiativeOrder(GameState $state, string $firstSide): array
    {
        $init = $state->initiative();
        $first = $firstSide === 'cw' ? 'cw' : 'axis';
        $init['first_side'] = $first;
        $init['second_side'] = GameState::enemySide($first);
        $state->setInitiative($init);
        $state->setActiveSide($first);

        $ev = $state->recordEvent(
            'system',
            (string) ($init['winner'] ?? $first),
            "Initiative holder declares {$first} as Player A (first mover) for OpStage {$state->opstage()}.",
            'SPI 5.2-A, 7.13',
            null,
            ['first_side' => $first, 'second_side' => $init['second_side']]
        );
        return ['first_side' => $first, 'second_side' => $init['second_side'], 'events' => [$ev]];
    }

    /**
     * Rolls seasonal Weather using weather.json (with Errata E-025), seasons.json, calendar.json,
     * and foul-weather-location.json (SPI §29).
     *
     * @param array<string, mixed> $options ['forced_roll' => ?int, 'forced_location_roll' => ?int]
     * @return array<string, mixed>
     */
    public function determineWeather(GameState $state, DataLoader $data, array $options = []): array
    {
        $turn = $state->turn();
        $calendar = $data->table('calendar', true);
        $seasons = $data->table('seasons', true);
        $weatherTable = $data->table('weather', true);

        // Authoritative calendar season (SPI 29.1 + Errata E-024 + Errata E-025: GT 1-12 = autumn)
        $season = SequenceOfPlay::seasonForTurn($calendar, $seasons, $turn);

        // Also check patched weather.json turn bands for consistency
        $seasonRow = null;
        foreach (($weatherTable['rows'] ?? []) as $row) {
            if (($row['season'] ?? '') === $season) {
                $seasonRow = $row;
                break;
            }
        }
        if ($seasonRow === null) {
            $seasonRow = $weatherTable['rows'][0] ?? ['season' => $season, 'weather' => ['normal' => ['from' => 11, 'to' => 66]]];
        }

        $rng = $state->getRng();
        $roll = isset($options['forced_roll']) ? (int) $options['forced_roll'] : $rng->d66();

        $condition = 'normal';
        foreach (($seasonRow['weather'] ?? []) as $condKey => $range) {
            if ($range === null) {
                continue;
            }
            if ($roll >= (int) $range['from'] && $roll <= (int) $range['to']) {
                $condition = (string) $condKey;
                break;
            }
        }

        $affectedSheets = [];
        $deltaSandstormIsNormal = false;
        $locationRoll = null;

        if ($condition === 'hot') {
            $affectedSheets = ['A', 'B', 'C', 'D', 'E'];
        } elseif ($condition === 'sandstorm' || $condition === 'rainstorm') {
            $locTable = $data->table('foul-weather-location', true);
            $locationRoll = isset($options['forced_location_roll']) ? (int) $options['forced_location_roll'] : $rng->d6();
            foreach (($locTable['rows'] ?? []) as $lRow) {
                if ((int) ($lRow['die'] ?? 0) === $locationRoll) {
                    $affectedSheets = array_values(array_map('strval', $lRow['sections'] ?? []));
                    $deltaSandstormIsNormal = !empty($lRow['delta_sandstorm_is_normal']);
                    break;
                }
            }
        }

        $newWeather = [
            'season' => $season,
            'condition' => $condition,
            'affected_sheets' => $affectedSheets,
            'delta_sandstorm_is_normal' => $deltaSandstormIsNormal,
            'water_mult' => $condition === 'hot' ? 2 : 1,
        ];

        $prevWeather = $state->weather();
        $state->setWeather($newWeather);

        // Rainstorm refills dry wells on affected sheets (SPI 29.53)
        if ($condition === 'rainstorm' && $affectedSheets !== []) {
            $log = $state->logistics();
            foreach (($log['wells'] ?? []) as $wHex => $well) {
                if (($well['status'] ?? '') === 'dry' && in_array(substr((string) $wHex, 0, 1), $affectedSheets, true)) {
                    $log['wells'][$wHex]['status'] = 'working';
                }
            }
            $state->setLogistics($log);
        }

        $state->syncRng($rng);

        $ev = $state->recordEvent(
            'system',
            'engine',
            "Weather GT {$turn} ({$season}): rolled {$roll} -> {$condition}" . ($affectedSheets !== [] ? ' on sheets ' . implode(',', $affectedSheets) : '') . '.',
            'SPI 29.1, 29.6, 29.7, E-025',
            $prevWeather,
            $newWeather,
            null,
            ['roll' => $roll, 'location_roll' => $locationRoll]
        );

        return [
            'season' => $season,
            'condition' => $condition,
            'roll' => $roll,
            'location_roll' => $locationRoll,
            'affected_sheets' => $affectedSheets,
            'water_mult' => $newWeather['water_mult'],
            'events' => [$ev],
        ];
    }

    /**
     * Spawns scheduled reinforcements due in the current (turn, opstage) from reinforcement-schedule.json (SPI 4.43, E-035).
     *
     * @return array{arrived: string[], events: list<array<string, mixed>>}
     */
    public function processReinforcements(GameState $state, DataLoader $data): array
    {
        $turn = $state->turn();
        $opstage = $state->opstage();
        $schedule = $data->table('reinforcement-schedule', true);
        $oa = $data->oa();

        $ucIndex = [];
        foreach (($data->table('unit-characteristics', true)['rows'] ?? []) as $r) {
            $ucIndex[($r['nation'] ?? '') . ':' . ($r['id_code'] ?? '')] = $r;
        }
        $wsIndex = [];
        $wsTable = $data->table('weapon-systems', true);
        foreach (($wsTable['rows'] ?? []) as $r) {
            if (!empty($r['id'])) {
                $wsIndex[(string) $r['id']] = $r;
            }
            if (!empty($r['weapon'])) {
                $wsIndex[strtolower((string) $r['weapon'])] = $r;
            }
        }
        foreach (($wsTable['oa_names'] ?? []) as $oaName => $rid) {
            if (is_string($rid) && isset($wsIndex[$rid])) {
                $wsIndex[strtolower((string) $oaName)] = $wsIndex[$rid];
            }
        }

        $arrived = [];
        $events = [];

        foreach (($schedule['rows'] ?? []) as $row) {
            if (($row['kind'] ?? '') !== 'arrives') {
                continue;
            }
            if ((int) ($row['game_turn'] ?? 0) !== $turn || (int) ($row['opstage'] ?? 0) !== $opstage) {
                continue;
            }

            $side = (string) ($row['side'] ?? 'cw');
            $entryHex = $side === 'cw' ? 'E1830' : null; // Cairo (CW) or Tripoli box (Axis) (SPI 20.11)
            $offMapBox = $side === 'axis' ? 'tripoli' : null;
            $trucks = $row['trucks'] ?? [];

            foreach (($row['units'] ?? []) as $uId) {
                if (!is_string($uId) || $state->unit($uId) !== null) {
                    continue;
                }
                $built = GameState::buildUnitFromOa($oa, $uId, $side, $entryHex, $offMapBox, $ucIndex, $wsIndex, $turn);
                if ($built === null) {
                    continue;
                }
                if ($trucks !== [] && $arrived === []) {
                    $built['trucks_assigned'] = [
                        'light' => (int) ($trucks['light'] ?? 0),
                        'medium' => (int) ($trucks['medium'] ?? 0),
                        'heavy' => (int) ($trucks['heavy'] ?? 0),
                    ];
                }
                $state->setUnit($uId, $built);
                $arrived[] = $uId;

                $events[] = $state->recordEvent(
                    'system',
                    $side,
                    "Reinforcement arrived: {$built['name']} at " . ($entryHex ?? $offMapBox ?? 'off-map') . '.',
                    'SPI 4.43, 20.1, E-035',
                    null,
                    ['unit_id' => $uId, 'hex' => $entryHex, 'box' => $offMapBox]
                );
            }
        }

        return ['arrived' => $arrived, 'events' => $events];
    }

    /**
     * Resolves scheduled Commonwealth withdrawals at end of OpStage (SPI 20.8, R-154..R-157, E-035).
     *
     * @return array{withdrawn: string[], eliminated_failed: string[], events: list<array<string, mixed>>}
     */
    public function processWithdrawals(GameState $state, DataLoader $data): array
    {
        $turn = $state->turn();
        $opstage = $state->opstage();
        $schedule = $data->table('reinforcement-schedule', true);

        $withdrawn = [];
        $failed = [];
        $events = [];

        foreach (($schedule['rows'] ?? []) as $row) {
            if (($row['kind'] ?? '') !== 'withdraws') {
                continue;
            }
            if ((int) ($row['game_turn'] ?? 0) !== $turn || (int) ($row['opstage'] ?? 0) !== $opstage) {
                continue;
            }

            foreach (($row['units'] ?? []) as $uId) {
                if (!is_string($uId)) {
                    continue;
                }
                $u = $state->unit($uId);
                if ($u === null || in_array($u['status'] ?? '', ['eliminated', 'surrendered', 'withdrawn'], true)) {
                    continue;
                }

                $inExitPort = in_array((string) ($u['hex'] ?? ''), self::CW_TRAINING_HEXES, true);
                $maxToe = 0;
                foreach (($u['toe'] ?? []) as $t) {
                    $maxToe += (int) ($t['max'] ?? 0);
                }
                $curToe = $state->unitStrength($uId);
                $atStrength = $maxToe === 0 || ($curToe / $maxToe) >= 0.75;

                if ($inExitPort && $atStrength) {
                    $u['status'] = 'withdrawn';
                    $u['hex'] = null;
                    $state->setUnit($uId, $u);
                    $withdrawn[] = $uId;
                    $events[] = $state->recordEvent('system', 'cw', "{$u['name']} successfully withdrawn from Cairo/Alexandria.", 'SPI 20.8, R-155');
                } else {
                    // Failed withdrawal -> eliminated permanently (SPI 20.84)
                    $u['status'] = 'eliminated';
                    $u['hex'] = null;
                    $state->setUnit($uId, $u);
                    $failed[] = $uId;
                    $events[] = $state->recordEvent('system', 'cw', "{$u['name']} failed scheduled withdrawal (port={$inExitPort}, >=75%={$atStrength}) and is eliminated.", 'SPI 20.84, R-156');
                }
            }
        }

        return ['withdrawn' => $withdrawn, 'eliminated_failed' => $failed, 'events' => $events];
    }

    /**
     * Attaches `$unitId` to `$parentId` in the same hex, validating max-attachments.json (SPI 19.4-19.5).
     *
     * @return array{ok: bool, error?: string, events: list<array<string, mixed>>}
     */
    public function attachUnit(
        GameState $state,
        DataLoader $data,
        string $unitId,
        string $parentId,
        bool $isAssigned = false
    ): array {
        $unit = $state->unit($unitId);
        $parent = $state->unit($parentId);
        if ($unit === null || $parent === null) {
            return ['ok' => false, 'error' => 'Unit or parent not found.', 'events' => []];
        }
        if (($unit['side'] ?? '') !== ($parent['side'] ?? '')) {
            return ['ok' => false, 'error' => 'Cannot attach enemy unit.', 'events' => []];
        }
        if (($unit['hex'] ?? null) !== ($parent['hex'] ?? null)) {
            return ['ok' => false, 'error' => 'Unit and parent must share the same hex to attach [SPI 19.4].', 'events' => []];
        }

        if (!$isAssigned) {
            $maxTable = $data->table('max-attachments', true);
            $parentTypeKey = $this->inferAttachmentParentKey($parent, $state->turn());
            $limitRow = null;
            foreach (($maxTable['rows'] ?? []) as $row) {
                if (($row['nation'] ?? '') === ($parent['nation'] ?? '') && ($row['parent'] ?? '') === $parentTypeKey) {
                    $limitRow = $row;
                    break;
                }
            }
            if ($limitRow !== null) {
                $maxUnits = (int) ($limitRow['max_units'] ?? 2);
                $currentAttached = $state->attachedUnits($parentId);
                $bnCount = 0;
                $infCount = 0;
                $tankCount = 0;
                foreach ($currentAttached as $att) {
                    if (($att['echelon'] ?? 'battalion') !== 'company') {
                        $bnCount++;
                    }
                    if (($att['unit_type'] ?? '') === 'infantry') {
                        $infCount++;
                    }
                    if (($att['unit_type'] ?? '') === 'tank') {
                        $tankCount++;
                    }
                }
                if (($unit['echelon'] ?? 'battalion') !== 'company' && $bnCount >= $maxUnits) {
                    return ['ok' => false, 'error' => "Parent {$parent['name']} already at max attachments ({$maxUnits}) [SPI 19.5].", 'events' => []];
                }
                $rest = $limitRow['restrictions'] ?? [];
                if (isset($rest['tank']) && ($unit['unit_type'] ?? '') === 'tank' && $tankCount >= (int) $rest['tank']) {
                    return ['ok' => false, 'error' => "Parent {$parent['name']} cannot attach more tank battalions [SPI 19.5].", 'events' => []];
                }
                if (isset($rest['infantry']) && ($unit['unit_type'] ?? '') === 'infantry' && $infCount >= (int) $rest['infantry']) {
                    return ['ok' => false, 'error' => "Parent {$parent['name']} cannot attach more infantry battalions [SPI 19.5].", 'events' => []];
                }
            }
        }

        // CP cost: 1 CP assigned, 2 CP unassigned, paid by BOTH unit and parent (SPI 6.3, 19.4)
        $cp = $isAssigned ? 1 : 2;
        $unit['parent_id'] = $parentId;
        $unit['cpa_used'] = round((float) ($unit['cpa_used'] ?? 0.0) + $cp, 2);
        $parent['cpa_used'] = round((float) ($parent['cpa_used'] ?? 0.0) + $cp, 2);
        $state->setUnit($unitId, $unit);
        $state->setUnit($parentId, $parent);

        $ev = $state->recordEvent(
            'system',
            (string) $unit['side'],
            "{$unit['name']} attached to {$parent['name']} ({$cp} CP each).",
            'SPI 19.4, 19.5',
            ['parent_id' => null],
            ['parent_id' => $parentId, 'cp' => $cp]
        );
        return ['ok' => true, 'events' => [$ev]];
    }

    /**
     * Detaches a unit from its parent (1 CP to both, SPI 6.3, 19.4).
     *
     * @return array{ok: bool, error?: string, events: list<array<string, mixed>>}
     */
    public function detachUnit(GameState $state, string $unitId): array
    {
        $unit = $state->unit($unitId);
        if ($unit === null || empty($unit['parent_id'])) {
            return ['ok' => false, 'error' => 'Unit is not attached to a parent.', 'events' => []];
        }
        $parentId = (string) $unit['parent_id'];
        $parent = $state->unit($parentId);

        $unit['parent_id'] = null;
        $unit['cpa_used'] = round((float) ($unit['cpa_used'] ?? 0.0) + 1.0, 2);
        $state->setUnit($unitId, $unit);

        if ($parent !== null) {
            $parent['cpa_used'] = round((float) ($parent['cpa_used'] ?? 0.0) + 1.0, 2);
            $state->setUnit($parentId, $parent);
        }

        $ev = $state->recordEvent(
            'system',
            (string) $unit['side'],
            "{$unit['name']} detached from {$parentId} (1 CP each).",
            'SPI 19.4',
            ['parent_id' => $parentId],
            ['parent_id' => null]
        );
        return ['ok' => true, 'events' => [$ev]];
    }

    /**
     * End-of-OpStage rest recovery (+5 RP capped at 0 for units that spent 0 CP, SPI 6.24).
     *
     * Rules enforced:
     * - Dehydrated or unfed units do NOT recover cohesion via rest.
     * - Does NOT reset `cpa_used` here (stage CP reset runs in TurnDriver::resetStageState()
     *   after OP_PATROL so patrol & end-of-stage checks preserve CP spent during the stage).
     *
     * @return array{recovered: int, events: list<array<string, mixed>>}
     */
    public function processRestRecovery(GameState $state): array
    {
        $recovered = 0;
        $events = [];

        foreach ($state->units() as $id => $u) {
            if (in_array($u['status'] ?? 'active', ['eliminated', 'surrendered', 'withdrawn', 'reinforcement'], true)) {
                continue;
            }

            $spent = (float) ($u['cpa_used'] ?? 0.0);
            $wasTraining = !empty($u['training_active']);
            $wasBuilding = !empty($u['constructing']);
            $isDehydrated = !empty($u['dehydrated']) || (int) ($u['water_shortage_stages'] ?? 0) > 0;
            $isUnfed = (int) ($u['unfed_turns'] ?? 0) > 0;

            // SPI 6.24: 0 CP spent all stage (and not training/constructing/dehydrated/unfed) earns +5 RP, capped at 0
            if ($spent <= 0.0 && !$wasTraining && !$wasBuilding && !$isDehydrated && !$isUnfed && (int) ($u['cohesion'] ?? 0) < 0) {
                $prev = (int) $u['cohesion'];
                $u['cohesion'] = min(0, $prev + 5);
                $recovered++;
                $events[] = $state->recordEvent(
                    'system',
                    (string) $u['side'],
                    "{$u['name']} rested for full OpStage: cohesion {$prev} -> {$u['cohesion']}.",
                    'SPI 6.24',
                    ['cohesion' => $prev],
                    ['cohesion' => $u['cohesion']],
                    'rest_recovery',
                    ['unit_id' => $id, 'prev_cohesion' => $prev, 'cohesion' => $u['cohesion']]
                );
                $state->setUnit($id, $u);
            }
        }

        return ['recovered' => $recovered, 'events' => $events];
    }

    /**
     * Absorbs replacement points into a depleted unit (SPI 19.6, 20.3, E-012).
     *
     * @return array{ok: bool, error?: string, absorbed: int, pool_spent: int, cp_cost: int, events: list<array<string, mixed>>}
     */
    public function absorbReplacements(
        GameState $state,
        DataLoader $data,
        string $unitId,
        int $toePointsToRestore,
        string $poolKey = 'infantry'
    ): array {
        $unit = $state->unit($unitId);
        if ($unit === null || $toePointsToRestore <= 0) {
            return ['ok' => false, 'error' => 'Invalid unit or point count.', 'absorbed' => 0, 'pool_spent' => 0, 'cp_cost' => 0, 'events' => []];
        }

        $maxToe = 0;
        foreach (($unit['toe'] ?? []) as $row) {
            $maxToe += (int) ($row['max'] ?? 0);
        }
        $curToe = $state->unitStrength($unitId);
        $room = max(0, $maxToe - $curToe);
        if ($room <= 0) {
            return ['ok' => false, 'error' => "{$unit['name']} is already at maximum TOE strength [SPI 19.61].", 'absorbed' => 0, 'pool_spent' => 0, 'cp_cost' => 0, 'events' => []];
        }

        // Lookup conversion ratio from replacement-conversion.json (SPI 20.3)
        $convTable = $data->table('replacement-conversion', true);
        $costPerToe = $this->replacementCostPerToe($convTable, $unit);
        $restore = min($room, $toePointsToRestore);
        $poolNeeded = $restore * $costPerToe;

        $side = (string) $unit['side'];
        $log = $state->logistics();
        $avail = (int) ($log['production'][$side]['pools'][$poolKey] ?? 0);
        if ($avail < $poolNeeded) {
            $restore = intdiv($avail, max(1, $costPerToe));
            $poolNeeded = $restore * $costPerToe;
        }
        if ($restore <= 0) {
            return ['ok' => false, 'error' => "Insufficient {$poolKey} replacement points in {$side} pool.", 'absorbed' => 0, 'pool_spent' => 0, 'cp_cost' => 0, 'events' => []];
        }

        // Deduct from pool and add to TOE
        $log['production'][$side]['pools'][$poolKey] = $avail - $poolNeeded;
        $state->setLogistics($log);

        $rem = $restore;
        foreach ($unit['toe'] as $idx => $row) {
            if ($rem <= 0) {
                break;
            }
            $deficit = max(0, (int) $row['max'] - (int) $row['current']);
            $add = min($deficit, $rem);
            $unit['toe'][$idx]['current'] = (int) $row['current'] + $add;
            $rem -= $add;
        }
        $unit = GameState::syncUnitStrength($unit);

        // 1 CP per 2 TOE points absorbed (SPI 6.3, 19.61)
        $cpCost = (int) ceil($restore / 2);
        $unit['cpa_used'] = round((float) ($unit['cpa_used'] ?? 0.0) + $cpCost, 2);
        $state->setUnit($unitId, $unit);

        $ev = $state->recordEvent(
            'system',
            $side,
            "{$unit['name']} absorbed {$restore} TOE point(s) ({$poolNeeded} {$poolKey} replacement pts, {$cpCost} CP).",
            'SPI 19.6, 20.3',
            ['strength' => $curToe],
            ['strength' => $unit['strength_points'], 'pool_spent' => $poolNeeded]
        );

        return ['ok' => true, 'absorbed' => $restore, 'pool_spent' => $poolNeeded, 'cp_cost' => $cpCost, 'events' => [$ev]];
    }

    /**
     * Advances CW morale training (6 stages per +1 morale, SPI 17.3, training.json)
     * for eligible units in designated training hexes that spent 0 CP.
     *
     * @return array{completed: string[], events: list<array<string, mixed>>}
     */
    public function advanceTraining(GameState $state, DataLoader $data): array
    {
        $trainingTable = $data->table('training', true);
        $moraleStages = 6;
        foreach (($trainingTable['rows'] ?? []) as $row) {
            if (($row['type'] ?? '') === 'commonwealth-unit-morale') {
                $moraleStages = (int) ($row['stages'] ?? 6);
                break;
            }
        }

        $completed = [];
        $events = [];

        foreach ($state->units() as $id => $u) {
            if (($u['nation'] ?? '') !== 'cw' || empty($u['training_active'])) {
                continue;
            }
            if ((float) ($u['cpa_used'] ?? 0.0) > 0.0) {
                continue; // Spending any CP interrupts training for this stage (SPI 17.33)
            }
            if (!in_array((string) ($u['hex'] ?? ''), self::CW_TRAINING_HEXES, true)) {
                continue;
            }

            $u['training_stages'] = (int) ($u['training_stages'] ?? 0) + 1;
            $targetMorale = (int) ($u['target_basic_morale'] ?? ($u['basic_morale'] + 1));

            if ($u['training_stages'] >= $moraleStages) {
                $prevMorale = (int) ($u['basic_morale'] ?? 0);
                $u['basic_morale'] = min($targetMorale, $prevMorale + 1);
                $u['training_stages'] = 0;
                if ($u['basic_morale'] >= $targetMorale) {
                    $u['training_active'] = false;
                }
                $completed[] = $id;
                $events[] = $state->recordEvent(
                    'system',
                    'cw',
                    "{$u['name']} completed morale training: basic morale {$prevMorale} -> {$u['basic_morale']}.",
                    'SPI 17.3, 17.6',
                    ['basic_morale' => $prevMorale],
                    ['basic_morale' => $u['basic_morale']]
                );
            }

            $state->setUnit($id, $u);
        }

        return ['completed' => $completed, 'events' => $events];
    }

    /**
     * Moves prisoners during the truck convoy phase (SPI 28.1 + Errata E-029: 1 guard per 5 prisoners, CPA 8, max 40/hex).
     *
     * @param string[] $path
     * @return array<string, mixed>
     */
    public function movePrisoners(GameState $state, MapGraph $map, string $captorSide, string $prisonerId, array $path): array
    {
        $markers = $state->markers();
        $bucket = $captorSide === 'axis' ? 'axis_held' : 'cw_held';
        $idx = null;
        foreach (($markers['prisoners'][$bucket] ?? []) as $i => $p) {
            if (($p['id'] ?? '') === $prisonerId) {
                $idx = $i;
                break;
            }
        }
        if ($idx === null) {
            return ['ok' => false, 'error' => "Prisoner group {$prisonerId} not found.", 'events' => []];
        }

        $group = $markers['prisoners'][$bucket][$idx];
        $points = (int) ($group['points'] ?? 0);
        $guards = (int) ($group['guards'] ?? 0);

        // Errata E-029: moving requires 1 guard per 5 prisoners (rounded up)
        $requiredGuards = (int) ceil($points / 5);
        if ($guards < $requiredGuards) {
            return ['ok' => false, 'error' => "Insufficient guards ({$guards} < {$requiredGuards} required at 1:5 ratio) [SPI 28.17, E-029].", 'events' => []];
        }

        $steps = max(0, count($path) - 1);
        $cpCost = $steps * 2; // Foot CPA 8 limit (SPI 28.13)
        if ($cpCost > 8) {
            return ['ok' => false, 'error' => "Prisoners cannot exceed CPA 8 ({$cpCost} CP requested) [SPI 28.13].", 'events' => []];
        }

        $destHex = $path[count($path) - 1];
        // Max 40 prisoner points per hex (SPI 28.14)
        $existingInDest = 0;
        foreach (($markers['prisoners'][$bucket] ?? []) as $i => $p) {
            if ($i !== $idx && ($p['hex'] ?? '') === $destHex) {
                $existingInDest += (int) ($p['points'] ?? 0);
            }
        }
        if ($existingInDest + $points > 40) {
            return ['ok' => false, 'error' => "Hex {$destHex} would exceed 40-prisoner limit [SPI 28.14].", 'events' => []];
        }

        // Check departure points (R-132: Axis = Tripolitania / A2802; CW = Cairo or Alexandria)
        $evacuated = ($captorSide === 'axis' && ($destHex === 'A2802' || $destHex === 'tripolitania'))
            || ($captorSide === 'cw' && in_array($destHex, self::CW_TRAINING_HEXES, true));

        if ($evacuated) {
            array_splice($markers['prisoners'][$bucket], $idx, 1);
            $state->setMarkers($markers);
            $ev = $state->recordEvent('system', $captorSide, "{$points} prisoner point(s) evacuated out of theatre at {$destHex}.", 'SPI 28.16, R-132');
            return ['ok' => true, 'evacuated' => true, 'hex' => $destHex, 'events' => [$ev]];
        }

        $prevHex = (string) ($group['hex'] ?? '');
        $markers['prisoners'][$bucket][$idx]['hex'] = $destHex;
        $state->setMarkers($markers);

        $ev = $state->recordEvent('movement', $captorSide, "Moved {$points} prisoners ({$guards} guards) {$prevHex} -> {$destHex}.", 'SPI 28.1, E-029');
        return ['ok' => true, 'evacuated' => false, 'hex' => $destHex, 'events' => [$ev]];
    }

    /**
     * Resolves a Desert Raider raid (LRDG / DSA) using desert-raider-raids.json (SPI 27.5, 27.91).
     *
     * @param array<string, mixed> $targetInfo ['hex' => string, 'target_id' => ?string, 'guard_raw_defence' => int, 'all_infantry_replacements' => bool]
     * @param array<string, mixed> $options ['forced_roll' => ?int, 'forced_guard_roll' => ?int]
     * @return array<string, mixed>
     */
    public function resolveDesertRaiderRaid(
        GameState $state,
        DataLoader $data,
        string $raiderId,
        string $targetType,
        array $targetInfo,
        array $options = []
    ): array {
        $raider = $state->unit($raiderId);
        if ($raider === null) {
            return ['ok' => false, 'error' => "Raider {$raiderId} not found.", 'events' => []];
        }
        $side = (string) $raider['side'];
        $table = $data->table('desert-raider-raids', true);

        $cpCost = (int) ($table['cp_cost'] ?? 5);
        $raider['cpa_used'] = round((float) ($raider['cpa_used'] ?? 0.0) + $cpCost, 2);
        $raider['raider_exposed'] = true;

        if ($raider['cpa_used'] > 50.0) {
            $raider['status'] = 'eliminated';
            $raider['hex'] = null;
            $state->setUnit($raiderId, $raider);
            $ev = $state->recordEvent('combat', $side, "{$raider['name']} exceeded CPA 50 during raid and was eliminated.", 'SPI 27.37');
            return ['ok' => true, 'raider_eliminated' => true, 'result' => 'exceeded-cpa', 'events' => [$ev]];
        }

        $rng = $state->getRng();
        $raiderEliminated = false;

        // Guarded supply dump pre-check (SPI 27.5, 27.91)
        if ($targetType === 'supply-dump-guarded') {
            $guardDef = (int) ($targetInfo['guard_raw_defence'] ?? 2);
            $guardRoll = isset($options['forced_guard_roll']) ? (int) $options['forced_guard_roll'] : $rng->twoD6();
            if ($guardRoll < $guardDef) {
                $raider['status'] = 'eliminated';
                $raider['hex'] = null;
                $state->setUnit($raiderId, $raider);
                $state->syncRng($rng);
                $ev = $state->recordEvent('combat', $side, "{$raider['name']} eliminated by dump guards (rolled {$guardRoll} < {$guardDef}).", 'SPI 27.5, 27.91');
                return ['ok' => true, 'raider_eliminated' => true, 'guard_roll' => $guardRoll, 'result' => 'raider-eliminated', 'events' => [$ev]];
            }
            $targetType = 'supply-dump';
        }

        if ($targetType === 'truck-convoy' && !empty($targetInfo['all_infantry_replacements'])) {
            $raider['status'] = 'eliminated';
            $raider['hex'] = null;
            $state->setUnit($raiderId, $raider);
            $state->syncRng($rng);
            $ev = $state->recordEvent('combat', $side, "{$raider['name']} eliminated raiding convoy of infantry replacements.", 'SPI 27.58');
            return ['ok' => true, 'raider_eliminated' => true, 'result' => 'raider-eliminated', 'events' => [$ev]];
        }

        $row = null;
        foreach (($table['rows'] ?? []) as $r) {
            if (($r['target'] ?? '') === $targetType) {
                $row = $r;
                break;
            }
        }
        if ($row === null) {
            $state->syncRng($rng);
            return ['ok' => false, 'error' => "Unknown desert raider target type: {$targetType}.", 'events' => []];
        }

        $roll = isset($options['forced_roll']) ? (int) $options['forced_roll'] : $rng->d6();
        $matched = ['result' => 'none'];
        foreach (($row['die'] ?? []) as $band) {
            if ($roll >= (int) $band['from'] && $roll <= (int) $band['to']) {
                $matched = $band;
                break;
            }
        }

        if (!empty($matched['raider_eliminated']) || (!empty($matched['raider_eliminated_if_combat_units']) && !empty($targetInfo['guarded']))) {
            $raiderEliminated = true;
            $raider['status'] = 'eliminated';
            $raider['hex'] = null;
        }

        // Apply raid effects
        $result = (string) ($matched['result'] ?? 'none');
        $hex = (string) ($targetInfo['hex'] ?? ($raider['hex'] ?? ''));
        if ($targetType === 'water-pipeline' && $result === 'destroyed') {
            $log = $state->logistics();
            if (!in_array($hex, $log['pipeline']['damaged_hexes'] ?? [], true)) {
                $log['pipeline']['damaged_hexes'][] = $hex;
            }
            $state->setLogistics($log);
        } elseif ($targetType === 'supply-dump' && $result === 'destroy-percent' && !empty($targetInfo['target_id'])) {
            $log = $state->logistics();
            $dId = (string) $targetInfo['target_id'];
            if (isset($log['dumps'][$dId])) {
                $log['dumps'][$dId]['revealed'] = true;
                if (($log['dumps'][$dId]['type'] ?? 'real') === 'real') {
                    $pct = ((int) ($matched['percent'] ?? 10)) / 100.0;
                    foreach (['fuel', 'water', 'ammo', 'stores'] as $k) {
                        $log['dumps'][$dId][$k] = round((float) $log['dumps'][$dId][$k] * (1.0 - $pct), 2);
                    }
                }
            }
            $state->setLogistics($log);
        } elseif ($targetType === 'airfield' && $result === 'reduce-level' && !empty($targetInfo['target_id'])) {
            $air = $state->air();
            $fId = (string) $targetInfo['target_id'];
            if (isset($air['facilities'][$fId])) {
                $air['facilities'][$fId]['damage'] = (int) ($air['facilities'][$fId]['damage'] ?? 0) + 1;
            }
            $state->setAir($air);
        }

        $state->setUnit($raiderId, $raider);
        $state->syncRng($rng);

        $ev = $state->recordEvent(
            'combat',
            $side,
            "{$raider['name']} raided {$targetType} at {$hex} (rolled {$roll}): {$result}" . ($raiderEliminated ? ' [RAIDER ELIMINATED]' : '') . '.',
            'SPI 27.5, 27.91',
            null,
            ['roll' => $roll, 'result' => $result, 'raider_eliminated' => $raiderEliminated]
        );

        return [
            'ok' => true,
            'roll' => $roll,
            'result' => $result,
            'raider_eliminated' => $raiderEliminated,
            'events' => [$ev],
        ];
    }

    /**
     * Resolves an LRDG Raid on Rommel using raid-on-rommel.json (SPI 27.6, 27.92).
     *
     * @param array<string, mixed> $options ['forced_roll' => ?int, 'hex_has_combat_or_hq' => bool]
     * @return array<string, mixed>
     */
    public function resolveRaidOnRommel(GameState $state, DataLoader $data, string $raiderId, array $options = []): array
    {
        $raider = $state->unit($raiderId);
        if ($raider === null) {
            return ['ok' => false, 'error' => "Raider {$raiderId} not found.", 'events' => []];
        }

        $table = $data->table('raid-on-rommel', true);
        $rng = $state->getRng();
        $roll = isset($options['forced_roll']) ? (int) $options['forced_roll'] : $rng->twoD6();
        $state->syncRng($rng);

        $raider['cpa_used'] = round((float) ($raider['cpa_used'] ?? 0.0) + 10.0, 2);

        $result = 'none';
        $penaltyTurns = 0;
        foreach (($table['rows'] ?? []) as $row) {
            if ($roll >= (int) $row['dice']['from'] && $roll <= (int) $row['dice']['to']) {
                $result = (string) $row['result'];
                $penaltyTurns = (int) ($row['turns'] ?? 0);
                break;
            }
        }

        $hexOccupied = (bool) ($options['hex_has_combat_or_hq'] ?? true);
        if ($result === 'lrdg-eliminated' && $hexOccupied) {
            $raider['status'] = 'eliminated';
            $raider['hex'] = null;
        } elseif ($result === 'rommel-removed') {
            $rommel = $state->findRommel();
            if ($rommel !== null) {
                $rommel['status'] = 'eliminated';
                $rommel['hex'] = null;
                $state->setUnit((string) $rommel['id'], $rommel);
            }
        } elseif ($result === 'axis-initiative-3-temporary') {
            $init = $state->initiative();
            $init['rommel_raid_penalty_turns'] = max(2, $penaltyTurns);
            $state->setInitiative($init);
        }

        $state->setUnit($raiderId, $raider);
        $ev = $state->recordEvent(
            'combat',
            'cw',
            "LRDG Raid on Rommel (rolled {$roll}): {$result}.",
            'SPI 27.6, 27.92',
            null,
            ['roll' => $roll, 'result' => $result]
        );

        return ['ok' => true, 'roll' => $roll, 'result' => $result, 'events' => [$ev]];
    }

    /**
     * Resolves an SAS airfield raid using sas-raid.json (SPI 27.8, 27.93).
     *
     * @param array<string, mixed> $options ['forced_roll' => ?int]
     * @return array<string, mixed>
     */
    public function resolveSasRaid(GameState $state, DataLoader $data, string $sasUnitId, string $facilityId, array $options = []): array
    {
        $sas = $state->unit($sasUnitId);
        if ($sas === null) {
            return ['ok' => false, 'error' => "SAS unit {$sasUnitId} not found.", 'events' => []];
        }

        $table = $data->table('sas-raid', true);
        $rng = $state->getRng();
        $roll = isset($options['forced_roll']) ? (int) $options['forced_roll'] : $rng->d6();
        $state->syncRng($rng);

        $percent = 0;
        foreach (($table['rows'] ?? []) as $row) {
            if ($roll >= (int) $row['die']['from'] && $roll <= (int) $row['die']['to']) {
                $percent = (int) $row['percent'];
                break;
            }
        }

        $sas['cpa_used'] = round((float) ($sas['cpa_used'] ?? 0.0) + 3.0, 2);
        $state->setUnit($sasUnitId, $sas);

        // Destroy $percent of grounded aircraft at $facilityId
        $air = $state->air();
        $planesDestroyed = 0;
        if ($percent > 0) {
            foreach (($air['squadrons'] ?? []) as $sqId => $sq) {
                if (($sq['facility_id'] ?? '') !== $facilityId) {
                    continue;
                }
                $ready = (int) ($sq['ready'] ?? 0);
                $lost = (int) ceil($ready * ($percent / 100.0));
                $air['squadrons'][$sqId]['ready'] = max(0, $ready - $lost);
                $planesDestroyed += $lost;
            }
            $state->setAir($air);
        }

        $ev = $state->recordEvent(
            'combat',
            'cw',
            "SAS Raid on {$facilityId} (rolled {$roll}): {$percent}% grounded aircraft destroyed ({$planesDestroyed} plane(s)).",
            'SPI 27.8, 27.93',
            null,
            ['roll' => $roll, 'percent' => $percent, 'planes_destroyed' => $planesDestroyed]
        );

        return ['ok' => true, 'roll' => $roll, 'percent' => $percent, 'planes_destroyed' => $planesDestroyed, 'events' => [$ev]];
    }

    /**
     * Resolves the Italian 10th Light Flotilla Chariot Raid on Alexandria using chariot-raid.json (SPI 30.4).
     *
     * @param array<string, mixed> $options ['forced_roll' => ?int, 'forced_damage_rolls' => ?int[]]
     * @return array<string, mixed>
     */
    public function resolveChariotRaid(GameState $state, DataLoader $data, array $options = []): array
    {
        $table = $data->table('chariot-raid', true);
        $rng = $state->getRng();
        $roll = isset($options['forced_roll']) ? (int) $options['forced_roll'] : $rng->d6();

        $damageDice = 0;
        foreach (($table['rows'] ?? []) as $row) {
            if ($roll >= (int) $row['die']['from'] && $roll <= (int) $row['die']['to']) {
                $damageDice = (int) $row['damage_dice'];
                break;
            }
        }

        $damageTotal = 0;
        $rolls = [];
        for ($i = 0; $i < $damageDice; $i++) {
            $d = isset($options['forced_damage_rolls'][$i]) ? (int) $options['forced_damage_rolls'][$i] : $rng->d6();
            $rolls[] = $d;
            $damageTotal += $d;
        }
        $state->syncRng($rng);

        $ev = $state->recordEvent(
            'combat',
            'axis',
            "Italian Chariot Raid on Alexandria (rolled {$roll}): {$damageDice} damage die/dice -> {$damageTotal} naval damage points.",
            'SPI 30.4, 30.46',
            null,
            ['roll' => $roll, 'damage_dice' => $damageDice, 'damage_rolls' => $rolls, 'damage_total' => $damageTotal]
        );

        return [
            'ok' => true,
            'roll' => $roll,
            'damage_dice' => $damageDice,
            'damage_rolls' => $rolls,
            'damage_total' => $damageTotal,
            'events' => [$ev],
        ];
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $parent
     */
    private function inferAttachmentParentKey(array $parent, int $turn): string
    {
        $nation = (string) ($parent['nation'] ?? 'cw');
        $echelon = (string) ($parent['echelon'] ?? 'division');
        $name = strtolower((string) ($parent['name'] ?? ''));

        if ($echelon === 'division') {
            $isArmor = str_contains($name, 'armour') || str_contains($name, 'armor') || str_contains($name, 'panzer') || str_contains($name, 'ariete');
            if ($nation === 'cw' && $isArmor) {
                return $turn >= 68 ? 'armour-division-late' : 'armour-division';
            }
            if ($nation === 'it' && $isArmor) {
                return 'armour-division-or-tank-group';
            }
            return $isArmor ? 'armour-division' : 'infantry-division';
        }

        if (in_array($echelon, ['brigade', 'regiment', 'super-brigade'], true)) {
            if ($nation === 'cw') {
                return str_contains($name, 'tank') || str_contains($name, 'armour')
                    ? ($turn >= 68 ? 'tank-brigade-late' : 'tank-brigade')
                    : 'other-brigade';
            }
            if ($nation === 'de') {
                return 'infantry-or-armour-regiment';
            }
            return 'brigade-or-regiment';
        }

        return 'battalion';
    }

    /**
     * @param array<string, mixed> $convTable
     * @param array<string, mixed> $unit
     */
    private function replacementCostPerToe(array $convTable, array $unit): int
    {
        $type = (string) ($unit['unit_type'] ?? 'infantry');
        $name = strtolower((string) ($unit['name'] ?? ''));

        $key = 'other-infantry';
        if ($type === 'hq') {
            $key = 'hq';
        } elseif ($type === 'tank') {
            $key = 'tank';
        } elseif ($type === 'artillery') {
            $key = 'artillery';
        } elseif ($type === 'anti-tank') {
            $key = 'anti-tank';
        } elseif ($type === 'anti-aircraft') {
            $key = 'anti-air';
        } elseif ($type === 'engineer') {
            $key = ($unit['echelon'] ?? 'battalion') === 'company' ? 'engineer-company' : 'engineer-battalion';
        } elseif ($type === 'recce') {
            $key = 'armoured-recce';
        } elseif (str_contains($name, 'sas') || str_contains($name, 'layforce') || str_contains($name, 'commando')) {
            $key = 'commando';
        } elseif (str_contains($name, 'bersaglieri')) {
            $key = 'italian-bersaglieri';
        } elseif (str_contains($name, 'folgore') || str_contains($name, 'ramcke') || str_contains($name, 'para')) {
            $key = 'paratroop-infantry';
        }

        foreach (($convTable['rows'] ?? []) as $row) {
            if (($row['unit'] ?? '') === $key && !empty($row['cost'][0][0]['points'])) {
                return (int) $row['cost'][0][0]['points'];
            }
        }
        return 1;
    }
}
