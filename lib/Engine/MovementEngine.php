<?php

declare(strict_types=1);

namespace CNA\Engine;

use CNA\Data\DataLoader;
use CNA\Data\MapGraph;
use InvalidArgumentException;
use SplPriorityQueue;

/**
 * Full 1979 CNA Land Movement, Capability Points, Stacking, ZOC, Reserve & Breakdown Engine
 * (SPI §§6, 8, 9, 10, 18, 21, 26 + Errata E-023, E-031 + Rulings R-002..R-008, R-117, R-139, R-189).
 */
final class MovementEngine
{
    /** Marble Arch CW westernmost hex column limit (SPI 8.19: hex A2109). */
    private const string CW_WEST_LIMIT_HEX = 'A2109';

    /** @var array<string, array<string, array<string, mixed>>> Cached indexed TEC rows by kind */
    private array $tecRowCache = [];

    /**
     * Evaluates the legality, CP cost, breakdown points, and fuel cost of a single adjacent hex step.
     *
     * @param array<string, mixed> $unit
     * @param array<string, mixed>|null $tecTable Optional preloaded terrain-effects table
     * @return array{
     *   allowed: bool,
     *   reason: ?string,
     *   cp: float,
     *   breakdown: float,
     *   used_road: bool,
     *   used_track: bool,
     *   fuel: float,
     *   minefield_hit_risk: bool,
     *   in_sandstorm: bool
     * }
     */
    public function stepCost(
        GameState $state,
        MapGraph $map,
        DataLoader $data,
        array $unit,
        string $fromHex,
        string $toHex,
        bool $allowRoadOrTrack = true,
        ?array $tecTable = null
    ): array {
        $deny = static fn (string $reason): array => [
            'allowed' => false,
            'reason' => $reason,
            'cp' => 0.0,
            'breakdown' => 0.0,
            'used_road' => false,
            'used_track' => false,
            'fuel' => 0.0,
            'minefield_hit_risk' => false,
            'in_sandstorm' => false,
        ];

        $toInfo = $map->hex($toHex);
        if ($toInfo === null) {
            return $deny("Destination hex {$toHex} does not exist.");
        }

        $side = (string) ($unit['side'] ?? 'axis');
        $unitType = (string) ($unit['unit_type'] ?? 'infantry');
        $isMotorized = $this->isUnitMotorized($state, $unit);
        $isMixed = $this->isMixedFormation($state, $unit);
        $isLightTruckOrMoto = $this->isLightTruckOrMotorcycle($unit);
        $isRecce = $unitType === 'recce';

        // Commonwealth western boundary: never west of Marble Arch A2109 (SPI 8.19)
        if ($side === 'cw' && $this->isWestOfMarbleArch($map, $toInfo)) {
            return $deny('Commonwealth land units may never move west of Marble Arch (A2109) [SPI 8.19].');
        }

        // Cannot enter enemy-occupied hex (SPI 8.14) except desert raider raiding
        if ($unitType !== 'raider' && $state->enemyUnitsInHex($toHex, $side) !== []) {
            return $deny("Cannot enter enemy-occupied hex {$toHex} [SPI 8.14].");
        }

        $terrain = (string) ($toInfo['terrain'] ?? 'clear');
        if (in_array($terrain, ['sea', 'all-sea', 'lake', 'impassable'], true)) {
            return $deny("Terrain {$terrain} is impassable.");
        }

        $edge = $map->hexsideFeatures($fromHex, $toHex);
        $features = $edge['features'] ?? [];
        $upHex = $edge['up'] ?? null;

        // Check unfinished roads vs built roads (SPI 8.47)
        $markers = $state->markers();
        $builtRoads = $markers['road_hexsides_built'] ?? [];
        $damagedRoads = $markers['damaged_roads'] ?? [];
        $edgeKeyA = "{$fromHex}|{$toHex}";
        $edgeKeyB = "{$toHex}|{$fromHex}";

        $hasRoad = in_array('road', $features, true)
            || (in_array('unfinished-road', $features, true) && (in_array($edgeKeyA, $builtRoads, true) || in_array($edgeKeyB, $builtRoads, true)));
        if ($hasRoad && (in_array($toHex, $damagedRoads, true) || in_array($fromHex, $damagedRoads, true))) {
            $hasRoad = false;
            $features[] = 'track'; // Destroyed road counts as track (SPI 24.51)
        }
        $hasTrack = in_array('track', $features, true)
            || (in_array('unfinished-road', $features, true) && !$hasRoad);
        $hasRailroad = in_array('railroad', $features, true);

        // Weather on destination sheet (SPI 29.3-29.5)
        $weather = $state->weather();
        $cond = (string) ($weather['condition'] ?? 'normal');
        $sheet = (string) ($toInfo['sheet'] ?? substr($toHex, 0, 1));
        $sheetAffected = in_array($sheet, $weather['affected_sheets'] ?? [], true);
        $isRainstorm = $cond === 'rainstorm' && $sheetAffected;
        $isSandstorm = $cond === 'sandstorm' && $sheetAffected && $terrain !== 'delta';

        // Road stacking check (5 SP road/track limit, SPI 9.33)
        $usedRoad = false;
        $usedTrack = false;
        if ($allowRoadOrTrack && ($hasRoad || $hasTrack)) {
            $unitSp = $state->unitStackingPoints($unit, $fromHex, $map);
            $roadSpInDest = $state->stackingPointsInHex($toHex, $side, true, $map);
            $canUseRoadSpace = !$isMotorized || ($roadSpInDest + $unitSp <= 5.0);
            if ($canUseRoadSpace) {
                if ($hasRoad) {
                    $usedRoad = true;
                } elseif ($hasTrack) {
                    $usedTrack = true;
                }
            }
        }

        // Rainstorm turns road into track for cost and breakdown (SPI 29.55)
        $effectiveRoad = $usedRoad && !$isRainstorm;
        $effectiveTrack = $usedTrack || ($usedRoad && $isRainstorm);

        // Special terrain prohibitions (SPI 8.4)
        if ($terrain === 'swamp') {
            if (!$usedRoad && !$hasRailroad) {
                return $deny('Swamp may only be entered along a road or constructed railroad [SPI 8.37, R-117].');
            }
        }
        if ($terrain === 'desert' && $isLightTruckOrMoto) {
            return $deny('Light trucks and motorcycle units may never enter desert hexes [SPI 8.45].');
        }
        if ($terrain === 'salt-marsh') {
            if ($isMotorized && !$usedRoad) {
                $allowedInMarshOnTrack = $isLightTruckOrMoto || $isRecce;
                if (!$usedTrack || !$allowedInMarshOnTrack) {
                    // Only light trucks, recce, motorcycle infantry may enter salt-marsh on track; tanks/other vehicles prohibited
                    if ($unitType === 'tank' || !$usedTrack) {
                        return $deny('Vehicles may not enter salt-marsh off road/track (tanks prohibited off road) [SPI 8.44].');
                    }
                }
            }
        }
        if ($isRainstorm && $terrain === 'delta' && $isMotorized && !$usedRoad && !$hasRailroad) {
            return $deny('Motorised units may not enter Delta hexes off road/rail during a rainstorm [SPI 29.57].');
        }

        $tec = $tecTable ?? $data->table('terrain-effects', true);
        $hexRows = $this->indexTecRows($tec, 'hex');
        $sideRows = $this->indexTecRows($tec, 'hexside');

        // Base hex CP & breakdown
        $baseTerrainKey = $terrain;
        if (($toInfo['settlement'] ?? null) === 'major-city') {
            $baseTerrainKey = 'major-city';
        }
        $hexRow = $hexRows[$baseTerrainKey] ?? $hexRows['clear'] ?? ['cp' => ['non_mot' => 2, 'mot' => 2], 'breakdown' => 4];

        $hexCpNonMot = is_array($hexRow['cp'] ?? null) ? (float) ($hexRow['cp']['non_mot'] ?? 2) : 2.0;
        $hexCpMot = is_array($hexRow['cp'] ?? null) ? (float) ($hexRow['cp']['mot'] ?? 2) : 2.0;
        $hexBp = is_numeric($hexRow['breakdown'] ?? null) ? (float) $hexRow['breakdown'] : 4.0;

        if ($terrain === 'swamp' && $hasRailroad && !$usedRoad) {
            // Ruling R-117: swamp entered along constructed railroad pays road rate
            $hexCpNonMot = 1.0;
            $hexCpMot = 0.5;
            $hexBp = 0.5;
        }

        if ($effectiveRoad) {
            $cpNonMot = 1.0;
            $cpMot = 0.5;
            $bp = 0.5;
        } elseif ($effectiveTrack) {
            // Errata E-031: track halves hex terrain cost AND breakdown value
            $cpNonMot = $hexCpNonMot / 2.0;
            $cpMot = $hexCpMot / 2.0;
            $bp = $hexBp / 2.0;
        } else {
            $cpNonMot = $hexCpNonMot;
            $cpMot = $hexCpMot;
            $bp = $hexBp;
        }

        // Hexside feature costs & prohibitions
        $hexsideCpNonMot = 0.0;
        $hexsideCpMot = 0.0;
        $hexsideBp = 0.0;

        foreach ($features as $feat) {
            if (in_array($feat, ['road', 'track', 'unfinished-road', 'railroad'], true)) {
                continue;
            }

            if ($feat === 'escarpment') {
                $goingUp = ($upHex === $toHex);
                if ($goingUp) {
                    if ($isMotorized && !$usedRoad) {
                        return $deny('Vehicles may never climb an escarpment except by road [SPI 8.42].');
                    }
                    if (!$usedRoad) {
                        $row = $sideRows['up-escarpment'] ?? ['cp' => ['non_mot' => 6, 'mot' => 'prohibited']];
                        $hexsideCpNonMot += (float) ($row['cp']['non_mot'] ?? 6);
                    }
                } else {
                    // Descending escarpment
                    if ($isMotorized && !$usedRoad && !$usedTrack) {
                        return $deny('Vehicles may descend an escarpment only by road or track [SPI 8.42].');
                    }
                    if (!$effectiveRoad) {
                        // Footnote 8 & SPI 8.42: track does NOT halve vehicle down-escarpment (+8 CP, 6 BP)
                        $hexsideCpNonMot += $effectiveTrack ? 2.0 : 4.0;
                        $hexsideCpMot += 8.0;
                        $hexsideBp += 6.0;
                    }
                }
                continue;
            }

            if ($feat === 'slope') {
                if ($effectiveRoad) {
                    continue;
                }
                $goingUp = ($upHex === $toHex);
                $sKey = $goingUp ? 'up-slope' : 'down-slope';
                $row = $sideRows[$sKey] ?? ['cp' => ['non_mot' => 2, 'mot' => 4], 'breakdown' => 2];
                $mult = $effectiveTrack ? 0.5 : 1.0;
                $hexsideCpNonMot += (float) ($row['cp']['non_mot'] ?? 2) * $mult;
                $hexsideCpMot += (float) ($row['cp']['mot'] ?? 4) * $mult;
                $hexsideBp += (float) ($row['breakdown'] ?? 2) * $mult;
                continue;
            }

            if ($feat === 'ridge') {
                if ($effectiveRoad) {
                    continue;
                }
                $row = $sideRows['ridge'] ?? ['cp' => ['non_mot' => 2, 'mot' => 4], 'breakdown' => 2];
                $mult = $effectiveTrack ? 0.5 : 1.0;
                $hexsideCpNonMot += (float) ($row['cp']['non_mot'] ?? 2) * $mult;
                $hexsideCpMot += (float) ($row['cp']['mot'] ?? 4) * $mult;
                $hexsideBp += (float) ($row['breakdown'] ?? 2) * $mult;
                continue;
            }

            if ($feat === 'wadi') {
                if ($isRainstorm) {
                    if (!$usedRoad && !$hasRailroad) {
                        return $deny('Wadis are impassable during a rainstorm except by road or railroad [SPI 8.41, 29.54].');
                    }
                    // Crossing flooded wadi by road costs +2 CP, no extra breakdown (SPI 8.41)
                    $hexsideCpNonMot += 2.0;
                    $hexsideCpMot += 2.0;
                } elseif (!$effectiveRoad) {
                    $row = $sideRows['wadi'] ?? ['cp' => ['non_mot' => 1, 'mot' => 4], 'breakdown' => 8];
                    $mult = $effectiveTrack ? 0.5 : 1.0;
                    $hexsideCpNonMot += (float) ($row['cp']['non_mot'] ?? 1) * $mult;
                    $hexsideCpMot += (float) ($row['cp']['mot'] ?? 4) * $mult;
                    $hexsideBp += (float) ($row['breakdown'] ?? 8) * $mult;
                }
                continue;
            }

            if ($feat === 'major-river') {
                if ($isMotorized && !$usedRoad && !$hasRailroad) {
                    return $deny('Vehicles may cross a major river only by road or railroad [SPI 8.37].');
                }
                if ($isRainstorm && !$usedRoad && !$hasRailroad) {
                    return $deny('Rivers without road/rail are impassable in a rainstorm [SPI 29.56].');
                }
                if (!$usedRoad && !$hasRailroad) {
                    $hexsideCpNonMot += 8.0;
                }
                continue;
            }

            if ($feat === 'minor-river') {
                if ($isRainstorm && !$usedRoad && !$hasRailroad) {
                    return $deny('Rivers without road/rail are impassable in a rainstorm [SPI 29.56].');
                }
                if (!$effectiveRoad) {
                    $mult = $effectiveTrack ? 0.5 : 1.0;
                    $hexsideCpNonMot += 3.0 * $mult;
                    $hexsideCpMot += 6.0 * $mult;
                    $hexsideBp += 1.0 * $mult;
                }
                continue;
            }
        }

        // Ruling R-004: mixed foot/vehicle formation pays the dearer cost
        $stepCp = $isMixed
            ? max($cpNonMot + $hexsideCpNonMot, $cpMot + $hexsideCpMot)
            : ($isMotorized ? ($cpMot + $hexsideCpMot) : ($cpNonMot + $hexsideCpNonMot));

        // Minefield entry cost (SPI 26.2, cp-costs.json)
        $minefieldRisk = false;
        $minefield = $markers['minefields'][$toHex] ?? null;
        if (is_array($minefield)) {
            $isEnemyMine = ($minefield['side'] ?? '') !== $side;
            $hasEng = ($unitType === 'engineer')
                || $state->hasEngineerInHex($fromHex, $side, true)
                || $state->hasEngineerInHex($toHex, $side, true);

            if ($isEnemyMine) {
                $effCpa = $state->unitEffectiveCpa($unit, true);
                if ($hasEng) {
                    $stepCp += $isMotorized ? 4.0 : 2.0;
                } else {
                    $stepCp += $isMotorized ? (float) $effCpa : 4.0;
                    if ($isMotorized && empty($minefield['dummy'])) {
                        $minefieldRisk = true;
                    }
                }
                $bp += 2.0;
            } else {
                if (!$hasEng) {
                    $stepCp += $isMotorized ? 4.0 : 1.0;
                }
            }
        }

        // Sandstorm doubles movement CP costs (SPI 29.44)
        if ($isSandstorm) {
            $stepCp *= 2.0;
        }

        $totalBp = $this->unitCanBreakDown($unit) ? ($bp + $hexsideBp) : 0.0;

        // Fuel consumption estimate per CP moved (SPI 49.1: fuel_rate * CP / 10)
        $fuelRate = (int) ($unit['ratings']['fuel_rate'] ?? ($isMotorized ? 1 : 0));
        $fuelNeeded = ($isMotorized && $fuelRate > 0) ? round(($fuelRate * $stepCp) / 10.0, 2) : 0.0;

        return [
            'allowed' => true,
            'reason' => null,
            'cp' => $stepCp,
            'breakdown' => $totalBp,
            'used_road' => $usedRoad,
            'used_track' => $usedTrack,
            'fuel' => $fuelNeeded,
            'minefield_hit_risk' => $minefieldRisk,
            'in_sandstorm' => $isSandstorm,
        ];
    }

    /**
     * Computes every reachable destination hex for a unit with exact CP cost, path,
     * breakdown points, fuel needed, and rule warnings (excess CP / breakdown risk / ZOC / fuel).
     *
     * @return array<string, array{
     *   hex: string,
     *   cp_cost: float,
     *   total_cp_after: float,
     *   excess_cp: int,
     *   breakdown_points: float,
     *   fuel_needed: float,
     *   path: string[],
     *   enters_zoc: bool,
     *   warnings: string[]
     * }>
     */
    public function legalMoves(GameState $state, MapGraph $map, DataLoader $data, string $unitId): array
    {
        $unit = $state->unit($unitId);
        if ($unit === null || empty($unit['hex'])) {
            return [];
        }

        $status = (string) ($unit['status'] ?? 'active');
        if (in_array($status, ['pinned', 'broken_down', 'surrendered', 'eliminated', 'withdrawn', 'reinforcement'], true)) {
            return [];
        }

        // Cohesion -26 or worse cannot move at all (SPI 6.26)
        $cohesion = (int) ($unit['cohesion'] ?? 0);
        if ($cohesion <= -26) {
            return [];
        }

        // Reserve II cannot move at all; Reserve I may shift 1 hex only not into ZOC (SPI 18.14)
        $reserveLevel = (int) ($unit['reserve_level'] ?? 0);
        if ($status === 'reserve' && $reserveLevel >= 2) {
            return [];
        }
        $isReserveI = ($status === 'reserve' && $reserveLevel === 1);

        $effCpa = $state->unitEffectiveCpa($unit, true);
        if ($effCpa <= 0) {
            return [];
        }

        // Recursively check attached children/grandchildren for dehydration (§52.51) or pasta CPA cap (§52.6)
        $attachedRecursive = $this->collectAttachedRecursive($state, $unitId);
        // §51.23: units on half rations share the pasta cap and may not close with the enemy.
        $halfRations = !empty($unit['half_rations']);
        $pastaCapped = $halfRations || (int) ($unit['pasta_cpa_capped_turn'] ?? -1) === $state->turn();
        foreach ($attachedRecursive as $sub) {
            if (!empty($sub['dehydrated']) && (in_array((string) ($sub['unit_class'] ?? ''), ['armor', 'gun', 'truck'], true) || !empty($sub['motorized']))) {
                return [];
            }
            $halfRations = $halfRations || !empty($sub['half_rations']);
            if ($halfRations || (int) ($sub['pasta_cpa_capped_turn'] ?? -1) === $state->turn()) {
                $pastaCapped = true;
            }
        }

        $side = (string) ($unit['side'] ?? 'axis');
        $startHex = (string) $unit['hex'];
        $isMotorized = $this->isUnitMotorized($state, $unit);
        $cpaUsed = (float) ($unit['cpa_used'] ?? 0.0);
        $isNonCombat = !$state->isCombatUnit($unit);
        $isRaider = ($unit['unit_type'] ?? '') === 'raider';

        // Voluntary CP budget ceiling for search
        if ($pastaCapped) {
            // §52.6: Pasta-short Italian unit cannot voluntarily exceed base CPA
            $maxTotalCp = (float) $effCpa;
        } elseif (!$isMotorized) {
            // Non-motorised cap: 150% of base CPA voluntarily (SPI 8.17)
            $maxTotalCp = (float) floor($effCpa * 1.5);
        } elseif ($isRaider) {
            // Raiders never exceed CPA 50 (SPI 27.37)
            $maxTotalCp = (float) $effCpa;
        } elseif (!empty($unit['released_from_reserve'])) {
            $maxTotalCp = (int) $unit['released_from_reserve'] === 2
                ? (float) floor($effCpa / 2)
                : (float) $effCpa;
        } else {
            // Allow up to 2x CPA in search (anything beyond effCpa emits excess_cp warning; cap before -26 collapse)
            $maxExcessAllowed = max(0, 25 + $cohesion);
            $maxTotalCp = min((float) ($effCpa * 2), (float) ($effCpa + $maxExcessAllowed));
        }

        $remainingBudget = $maxTotalCp - $cpaUsed;
        if ($remainingBudget <= 0.0 && !$isReserveI) {
            return [];
        }

        // Starting in enemy ZOC requires break-contact (2 CP) or disengage (4 CP) (SPI 8.6)
        $startsInZoc = !$isRaider && $state->isInEnemyZoc($map, $startHex, $side, true);
        $isEngaged = !empty($unit['engaged']);
        $breakOffCost = 0.0;
        if ($isEngaged) {
            $breakOffCost = 4.0;
        } elseif ($startsInZoc || !empty($unit['contact'])) {
            $breakOffCost = 2.0;
        }

        $tec = $data->table('terrain-effects', true);
        $hexRows = $this->indexTecRows($tec, 'hex');

        // Dijkstra search
        $bestCost = [$startHex => $breakOffCost];
        $bestNode = [
            $startHex => [
                'hex' => $startHex,
                'cp_cost' => $breakOffCost,
                'bp' => 0.0,
                'fuel' => 0.0,
                'path' => [$startHex],
                'enters_zoc' => false,
                'minefield_risk' => false,
            ],
        ];

        $queue = new SplPriorityQueue();
        $queue->setExtractFlags(SplPriorityQueue::EXTR_DATA);
        $queue->insert($startHex, -$breakOffCost);

        $results = [];

        while (!$queue->isEmpty()) {
            /** @var string $currHex */
            $currHex = $queue->extract();
            $curr = $bestNode[$currHex];

            // If we already entered an enemy ZOC on a non-start hex, movement stops here (SPI 10.22)
            if ($currHex !== $startHex && $curr['enters_zoc']) {
                continue;
            }
            // Reserve I can move at most 1 hex (SPI 18.14)
            if ($isReserveI && count($curr['path']) >= 2) {
                continue;
            }

            foreach ($map->neighbors($currHex) as $nb) {
                $nextHex = (string) ($nb['hex'] ?? '');
                if ($nextHex === '' || $nextHex === $startHex) {
                    continue;
                }

                $nextInZoc = !$isRaider && $state->isInEnemyZoc($map, $nextHex, $side, false);

                // Non-combat unit may never voluntarily enter unoccupied enemy-controlled hex (SPI 10.29)
                if ($isNonCombat && !$isRaider && $nextInZoc) {
                    continue;
                }

                // Units on half rations may not move into an enemy ZOC (SPI 51.23)
                if ($halfRations && $nextInZoc) {
                    continue;
                }

                // Reserve I may not enter enemy ZOC (SPI 18.14)
                if ($isReserveI && $nextInZoc) {
                    continue;
                }

                // ZOC-to-ZOC movement prohibited (SPI 10.23)
                if ($currHex === $startHex && $startsInZoc && $nextInZoc) {
                    continue;
                }

                $step = $this->stepCost($state, $map, $data, $unit, $currHex, $nextHex, true, $tec);
                if (!$step['allowed']) {
                    continue;
                }

                $newCost = $isReserveI ? 0.0 : ($curr['cp_cost'] + $step['cp']);
                if (!$isReserveI && ($cpaUsed + $newCost) > $maxTotalCp + 1e-6) {
                    continue;
                }

                if (isset($bestCost[$nextHex]) && $bestCost[$nextHex] <= $newCost + 1e-6) {
                    continue;
                }

                $newBp = $curr['bp'] + $step['breakdown'];
                $newFuel = round($curr['fuel'] + $step['fuel'], 2);
                $newPath = array_merge($curr['path'], [$nextHex]);

                $bestCost[$nextHex] = $newCost;
                $bestNode[$nextHex] = [
                    'hex' => $nextHex,
                    'cp_cost' => $newCost,
                    'bp' => $newBp,
                    'fuel' => $newFuel,
                    'path' => $newPath,
                    'enters_zoc' => $nextInZoc,
                    'minefield_risk' => $curr['minefield_risk'] || $step['minefield_hit_risk'],
                ];

                $queue->insert($nextHex, -$newCost);

                // Check stacking ceiling for ending movement in $nextHex (SPI 9.14), matching executeMove()
                $destInfo = $map->hex($nextHex);
                $destTerrain = ($destInfo['settlement'] ?? null) === 'major-city'
                    ? 'major-city'
                    : (string) ($destInfo['terrain'] ?? 'clear');
                $stackCeiling = (float) ($hexRows[$destTerrain]['stacking'] ?? 6);
                $existingSp = $state->stackingPointsInHex($nextHex, $side, false, $map);
                $unitSp = $state->unitStackingPoints($unit, $nextHex, $map);
                foreach ($attachedRecursive as $subUnit) {
                    if (($subUnit['hex'] ?? null) !== ($unit['hex'] ?? null)) {
                        $unitSp += $state->unitStackingPoints($subUnit, $nextHex, $map);
                    }
                }
                if ($existingSp + $unitSp > $stackCeiling + 1e-6) {
                    continue;
                }

                $totalCpAfter = $cpaUsed + $newCost;
                $excessCp = max(0, (int) ceil($totalCpAfter) - $effCpa);
                $warnings = [];
                if ($excessCp > 0) {
                    $warnings[] = "excess_cp:{$excessCp}";
                }
                if ((float) ($unit['breakdown_points'] ?? 0.0) + $newBp > 3.0) {
                    $warnings[] = 'breakdown_risk';
                }
                if ($nextInZoc) {
                    $warnings[] = 'enters_zoc';
                }
                if ($newFuel > (float) ($unit['supplies']['fuel'] ?? 0.0) && !empty($state->rulesOptions()['full_logistics'])) {
                    $warnings[] = 'fuel_needed';
                }
                if ($bestNode[$nextHex]['minefield_risk']) {
                    $warnings[] = 'minefield_risk';
                }

                $results[$nextHex] = [
                    'hex' => $nextHex,
                    'cp_cost' => round($newCost, 2),
                    'total_cp_after' => round($totalCpAfter, 2),
                    'excess_cp' => $excessCp,
                    'breakdown_points' => round($newBp, 2),
                    'fuel_needed' => $newFuel,
                    'path' => $newPath,
                    'enters_zoc' => $nextInZoc,
                    'warnings' => $warnings,
                ];
            }
        }

        return $results;
    }

    /**
     * Validates and executes a land unit move along `$path` step-by-step, applying:
     * - CP expenditure & excess CP Disorganisation Points (§6.21)
     * - Fuel consumption (§49)
     * - Enemy minefield revelation & hit check (§26.24)
     * - Breakdown accumulation & check (§21)
     * - Automatic capture of unguarded enemy HQs/wrecks & surrender of -26 cohesion units (§3.36, §6.26, §21.5)
     * - Spotting updates
     *
     * @param string[] $path Ordered hex IDs starting at unit's current hex (or starting at first step hex)
     * @param array<string, mixed> $options ['involuntary' => bool, 'reaction' => bool, 'skip_breakdown' => bool]
     * @return array{ok: bool, error?: string, hex: string, cp_spent: float, excess_cp: int, breakdown: array<string, mixed>, events: list<array<string, mixed>>}
     */
    public function moveUnit(
        GameState $state,
        MapGraph $map,
        DataLoader $data,
        string $unitId,
        array $path,
        array $options = []
    ): array {
        $unit = $state->unit($unitId);
        if ($unit === null) {
            throw new InvalidArgumentException("Unknown unit: {$unitId}");
        }

        $startHex = (string) ($unit['hex'] ?? '');
        if ($startHex === '') {
            return ['ok' => false, 'error' => 'Unit is not on the map.', 'hex' => '', 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
        }

        if ($path === []) {
            return ['ok' => false, 'error' => 'Empty movement path.', 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
        }

        if ($path[0] !== $startHex) {
            array_unshift($path, $startHex);
        }
        if (count($path) < 2) {
            return ['ok' => false, 'error' => 'Path must contain at least one destination hex.', 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
        }

        $involuntary = !empty($options['involuntary']);
        $isReaction = !empty($options['reaction']);
        $side = (string) ($unit['side'] ?? 'axis');
        $isRaider = ($unit['unit_type'] ?? '') === 'raider';

        if (!$involuntary && (int) ($unit['cohesion'] ?? 0) <= -26) {
            return ['ok' => false, 'error' => 'Unit at cohesion -26 or worse cannot move [SPI 6.26].', 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
        }

        $status = (string) ($unit['status'] ?? 'active');
        $reserveLevel = (int) ($unit['reserve_level'] ?? 0);
        if (!$involuntary && $status === 'reserve' && $reserveLevel >= 2) {
            return ['ok' => false, 'error' => 'Reserve II unit cannot move [SPI 18.14].', 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
        }
        if (!$involuntary && $status === 'reserve' && $reserveLevel === 1 && count($path) > 2) {
            return ['ok' => false, 'error' => 'Reserve I unit may shift at most one hex [SPI 18.14].', 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
        }

        // Check break-off fee if starting in enemy ZOC or engaged (reaction exempt per SPI 8.51)
        $startsInZoc = !$isRaider && $state->isInEnemyZoc($map, $startHex, $side, true);
        $breakOffCp = 0.0;
        if (!$isReaction) {
            if (!empty($unit['engaged'])) {
                $breakOffCp = 4.0;
            } elseif ($startsInZoc || !empty($unit['contact'])) {
                $breakOffCp = 2.0;
            }
        }

        $tec = $data->table('terrain-effects', true);
        $hexRows = $this->indexTecRows($tec, 'hex');

        // Pre-validate every step of the path
        $totalStepCp = $breakOffCp;
        $totalStepBp = 0.0;
        $totalFuel = 0.0;
        $sandstormCp = 0.0;
        $steps = [];

        for ($i = 0; $i < count($path) - 1; $i++) {
            $a = $path[$i];
            $b = $path[$i + 1];

            // Verify adjacency
            $neighbors = $map->neighbors($a);
            $isAdj = false;
            foreach ($neighbors as $nb) {
                if (($nb['hex'] ?? '') === $b) {
                    $isAdj = true;
                    break;
                }
            }
            if (!$isAdj) {
                return ['ok' => false, 'error' => "Hexes {$a} and {$b} are not adjacent.", 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
            }

            $bInZoc = !$isRaider && $state->isInEnemyZoc($map, $b, $side, false);
            if ($isReaction && $bInZoc) {
                return ['ok' => false, 'error' => 'Reacting units may never enter an enemy ZOC [SPI 8.51].', 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
            }
            if ($i === 0 && $startsInZoc && $bInZoc && empty($options['allow_vacated_follow'])) {
                return ['ok' => false, 'error' => 'Direct ZOC-to-ZOC movement is prohibited [SPI 10.23].', 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
            }
            if (!$state->isCombatUnit($unit) && !$isRaider && $bInZoc && !$involuntary) {
                return ['ok' => false, 'error' => 'Non-combat unit may not enter unoccupied enemy-controlled hex [SPI 10.29].', 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
            }

            $step = $this->stepCost($state, $map, $data, $unit, $a, $b, true, $tec);
            if (!$step['allowed']) {
                return ['ok' => false, 'error' => (string) $step['reason'], 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
            }

            // Entering enemy ZOC must end movement at this hex (SPI 10.22)
            if ($bInZoc && $i < count($path) - 2 && !$isRaider) {
                return ['ok' => false, 'error' => "Entering enemy ZOC at {$b} stops movement [SPI 10.22].", 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
            }

            $steps[] = ['from' => $a, 'to' => $b, 'step' => $step, 'enters_zoc' => $bInZoc];
            $totalStepCp += $step['cp'];
            $totalStepBp += $step['breakdown'];
            $totalFuel += $step['fuel'];
            if ($step['in_sandstorm']) {
                $sandstormCp += $step['cp'];
            }
        }

        // Recursively collect attached children/grandchildren and check dehydration (§52.51) & pasta cap (§52.6)
        $attachedRecursive = $this->collectAttachedRecursive($state, $unitId);
        // §51.23: units on half rations share the pasta cap and may not close with the enemy.
        $halfRations = !empty($unit['half_rations']);
        $pastaCapped = $halfRations || (int) ($unit['pasta_cpa_capped_turn'] ?? -1) === $state->turn();
        if (!$involuntary) {
            foreach ($attachedRecursive as $subId => $subUnit) {
                if (!empty($subUnit['dehydrated']) && (in_array((string) ($subUnit['unit_class'] ?? ''), ['armor', 'gun', 'truck'], true) || !empty($subUnit['motorized']))) {
                    return ['ok' => false, 'error' => "Cannot move {$unit['name']}: attached unit {$subUnit['name']} ({$subId}) is dehydrated (§52.51).", 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
                }
                $halfRations = $halfRations || !empty($subUnit['half_rations']);
                if ($halfRations || (int) ($subUnit['pasta_cpa_capped_turn'] ?? -1) === $state->turn()) {
                    $pastaCapped = true;
                }
            }
        }

        if ($halfRations && !$involuntary && !$isReaction && in_array(true, array_column($steps, 'enters_zoc'), true)) {
            return ['ok' => false, 'error' => 'Units on half rations may not move into an enemy ZOC [SPI 51.23].', 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
        }

        // Non-motorized 150% voluntary CPA cap (SPI 8.17) & Italian pasta base CPA cap (SPI 52.6)
        $effCpa = $state->unitEffectiveCpa($unit, true);
        $prevCpUsed = (float) ($unit['cpa_used'] ?? 0.0);
        $isReserveI = ($status === 'reserve' && $reserveLevel === 1);
        $actualCpSpent = $isReserveI ? 0.0 : $totalStepCp;

        if (!$involuntary && !$isReaction && !$isReserveI && $pastaCapped) {
            if ($prevCpUsed + $actualCpSpent > $effCpa + 1e-6) {
                return ['ok' => false, 'error' => "Unit on half rations or without its Pasta Water Point cannot voluntarily exceed base CPA ({$effCpa}) [SPI 51.23, 52.6].", 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
            }
        }

        if (!$involuntary && !$isReaction && !$isReserveI && !$this->isUnitMotorized($state, $unit)) {
            $nonMotCap = floor($effCpa * 1.5);
            if ($prevCpUsed + $actualCpSpent > $nonMotCap + 1e-6) {
                return ['ok' => false, 'error' => "Non-motorised unit cannot voluntarily exceed 150% CPA ({$nonMotCap}) [SPI 8.17].", 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
            }
        }

        // Combined stacking check at destination hex (SPI 9.14) accounting for HQ + recursively attached subordinates
        $destHex = $path[count($path) - 1];
        $destInfo = $map->hex($destHex);
        $destTerrain = ($destInfo['settlement'] ?? null) === 'major-city'
            ? 'major-city'
            : (string) ($destInfo['terrain'] ?? 'clear');
        $stackCeiling = (float) ($hexRows[$destTerrain]['stacking'] ?? 6);
        $existingSp = $state->stackingPointsInHex($destHex, $side, false, $map);
        $movingSp = $state->unitStackingPoints($unit, $destHex, $map);
        foreach ($attachedRecursive as $subUnit) {
            // If an attached subordinate is somehow in a different hex from its parent, count its SP
            if (($subUnit['hex'] ?? null) !== ($unit['hex'] ?? null)) {
                $movingSp += $state->unitStackingPoints($subUnit, $destHex, $map);
            }
        }
        if ($existingSp + $movingSp > $stackCeiling + 1e-6) {
            return ['ok' => false, 'error' => "Destination hex {$destHex} exceeds stacking ceiling ({$stackCeiling} SP) [SPI 9.14].", 'hex' => $startHex, 'cp_spent' => 0.0, 'excess_cp' => 0, 'breakdown' => [], 'events' => []];
        }

        // Check whether unit started within 2 hexes of enemy > battalion (SPI 21.41 half-left-behind breakdown rule)
        $startedNearMajorEnemy = $this->isWithinTwoHexesOfMajorEnemy($state, $map, $startHex, $side);

        // Apply movement step-by-step
        $emitted = [];
        $rng = $state->getRng();
        $markers = $state->markers();

        foreach ($steps as $s) {
            $toH = $s['to'];
            // Check enemy minefield trigger
            if (isset($markers['minefields'][$toH]) && ($markers['minefields'][$toH]['side'] ?? '') !== $side) {
                $markers['minefields'][$toH]['revealed'] = true;
                if (!empty($markers['minefields'][$toH]['dummy'])) {
                    $emitted[] = $state->recordEvent(
                        'movement',
                        $side,
                        "{$unit['name']} entered dummy minefield at {$toH}; marker revealed and cleared.",
                        'SPI 26.15',
                        $markers['minefields'][$toH],
                        null
                    );
                    unset($markers['minefields'][$toH]);
                } elseif ($s['step']['minefield_hit_risk']) {
                    $mineRoll = $rng->d6();
                    if ($mineRoll >= 5) {
                        $unit = $this->applyToeLoss($unit, 1);
                        $emitted[] = $state->recordEvent(
                            'movement',
                            $side,
                            "{$unit['name']} hit enemy minefield at {$toH} (rolled {$mineRoll}): lost 1 TOE point.",
                            'SPI 26.24',
                            null,
                            ['roll' => $mineRoll, 'lost' => 1, 'remaining_sp' => $unit['strength_points']]
                        );
                        if (($unit['strength_points'] ?? 0) <= 0 && !in_array($unit['unit_type'] ?? '', ['hq', 'commander'], true)) {
                            $unit['status'] = 'eliminated';
                            $unit['hex'] = null;
                            $emitted[] = $state->recordEvent(
                                'movement',
                                $side,
                                "{$unit['name']} eliminated by enemy minefield at {$toH}.",
                                'SPI 26.24',
                                ['hex' => $toH, 'status' => 'active'],
                                ['hex' => null, 'status' => 'eliminated'],
                                'unit_eliminated',
                                ['unit_id' => $unitId, 'hex' => $toH, 'reason' => 'minefield']
                            );
                        }
                    }
                }
            }

            // Capture unguarded broken-down vehicles or destroyed tanks in or adjacent to $toH (SPI 21.5, 14.5)
            if ($state->isCombatUnit($unit) && in_array($unit['echelon'] ?? 'battalion', ['battalion', 'brigade', 'regiment', 'super-brigade', 'division'], true)) {
                foreach ($markers['broken_vehicles'] as $mId => $bv) {
                    if (($bv['side'] ?? '') === $side) {
                        continue;
                    }
                    $bvHex = (string) ($bv['hex'] ?? '');
                    if ($bvHex === $toH || ($map->distance($toH, $bvHex) === 1 && empty($bv['destroyed']))) {
                        if ($state->enemyUnitsInHex($bvHex, $side) === [] && !$state->isInEnemyZoc($map, $bvHex, $side, true)) {
                            $prevBv = $bv;
                            $markers['broken_vehicles'][$mId]['side'] = $side;
                            $markers['broken_vehicles'][$mId]['captured'] = true;
                            $emitted[] = $state->recordEvent(
                                'movement',
                                $side,
                                "{$unit['name']} captured enemy vehicle marker {$mId} at {$bvHex}.",
                                !empty($bv['destroyed']) ? 'SPI 14.5' : 'SPI 21.5',
                                $prevBv,
                                $markers['broken_vehicles'][$mId]
                            );
                        }
                    }
                }
            }
        }
        $state->setMarkers($markers);

        // Update unit position, CP, excess CP -> Disorganisation Points (SPI 6.21)
        // Note: authoritative fuel consumption runs once via LogisticsEngine::consumeFuelForMove() in CommandDispatcher.
        if (($unit['status'] ?? 'active') !== 'eliminated') {
            $unit['hex'] = $destHex;
        }
        $unit['cpa_used'] = round($prevCpUsed + $actualCpSpent, 2);
        $prevExcess = (int) ($unit['cpa_excess'] ?? 0);
        $newExcess = max(0, (int) ceil($unit['cpa_used']) - $effCpa);
        $addedDp = max(0, $newExcess - $prevExcess);
        $unit['cpa_excess'] = $newExcess;

        if ($addedDp > 0) {
            $prevCoh = (int) ($unit['cohesion'] ?? 0);
            $unit['cohesion'] = $prevCoh - $addedDp;
            $emitted[] = $state->recordEvent(
                'movement',
                $side,
                "{$unit['name']} exceeded CPA by {$addedDp} CP, losing {$addedDp} cohesion ({$prevCoh} -> {$unit['cohesion']}).",
                'SPI 6.21',
                ['cohesion' => $prevCoh],
                ['cohesion' => $unit['cohesion'], 'excess_cp' => $newExcess]
            );
        }

        // Move ALL recursively attached subordinate children & grandchildren along with parent HQ (SPI 3.3, 4.25)
        $lastStep = $steps[count($steps) - 1];
        $endedOnRoad = $lastStep['step']['used_road'] || $lastStep['step']['used_track'];
        foreach ($attachedRecursive as $subId => $subUnit) {
            $subUnit['hex'] = $destHex;
            $subUnit['cpa_used'] = round((float) ($subUnit['cpa_used'] ?? 0.0) + $actualCpSpent, 2);
            $subUnit['moved_this_stage'] = true;
            $subUnit['on_road'] = $endedOnRoad;
            $subUnit['contact'] = $lastStep['enters_zoc'];
            $subUnit['engaged'] = false;
            $state->setUnit($subId, $subUnit);
        }

        // Update flags
        $unit['on_road'] = $endedOnRoad;
        $unit['moved_this_stage'] = true;
        $unit['patrol_revealed'] = false; // Moving clears stale patrol intel
        $unit['contact'] = $lastStep['enters_zoc'];
        $unit['engaged'] = false;
        $unit['breakdown_points'] = round((float) ($unit['breakdown_points'] ?? 0.0) + $totalStepBp, 2);

        // Rommel +5 CPA parting penalty if leaving Rommel's hex (R-137)
        if (!empty($unit['rommel_cpa_bonus'])) {
            $rommel = $state->findRommel();
            if ($rommel === null || ($rommel['hex'] ?? '') !== $destHex) {
                $unit['rommel_cpa_bonus'] = false;
                $baseNoRommel = $state->unitEffectiveCpa($unit, true);
                $extraDp = min(5, max(0, (int) ceil($unit['cpa_used']) - $baseNoRommel - $newExcess));
                if ($extraDp > 0) {
                    $unit['cohesion'] = (int) ($unit['cohesion'] ?? 0) - $extraDp;
                    $unit['cpa_excess'] = $newExcess + $extraDp;
                }
            }
        }

        $state->setUnit($unitId, $unit);
        $state->syncRng($rng);

        // Update persistent hex control & dynamically flip port ownership if combat unit enters destination hex
        if (($unit['status'] ?? 'active') !== 'eliminated' && $state->isCombatUnit($unit)) {
            foreach ($state->updateHexControl($destHex, $side, true) as $ctrlEv) {
                $emitted[] = $ctrlEv;
            }
        }

        $emitted[] = $state->recordEvent(
            'movement',
            $side,
            "{$unit['name']} moved {$startHex} -> {$destHex} (" . (count($path) - 1) . " hexes, {$actualCpSpent} CP, {$totalStepBp} BP).",
            'SPI 8.3',
            ['hex' => $startHex, 'cpa_used' => $prevCpUsed],
            ['hex' => $destHex, 'cpa_used' => $unit['cpa_used'], 'path' => $path, 'fuel_spent' => $totalFuel],
            null,
            ['unit_id' => $unitId, 'path' => $path, 'cp_spent' => $actualCpSpent]
        );

        // Breakdown check when stopping with > 3 BP in a higher column (SPI 21.2-21.3)
        $breakdownResult = ['checked' => false, 'lost' => 0];
        if (empty($options['skip_breakdown']) && $totalStepBp > 0.0 && $this->unitCanBreakDown($unit)) {
            $stormHalf = ($actualCpSpent > 0.0 && ($sandstormCp / $actualCpSpent) >= 0.5);
            $breakdownResult = $this->checkBreakdown(
                $state,
                $data,
                $unitId,
                (float) $unit['breakdown_points'],
                $stormHalf,
                $startedNearMajorEnemy ? $startHex : null
            );
            foreach (($breakdownResult['events'] ?? []) as $ev) {
                $emitted[] = $ev;
            }
        }

        // Check automatic surrender of adjacent enemy units at cohesion <= -26 and capture of bare HQs (SPI 6.26, 3.36, 10.29)
        if ($state->isCombatUnit($state->unit($unitId) ?? $unit)) {
            foreach ($state->adjacentEnemyUnits($map, $destHex, $side) as $eId => $eUnit) {
                $eHex = (string) ($eUnit['hex'] ?? '');
                if ((int) ($eUnit['cohesion'] ?? 0) <= -26) {
                    $emitted[] = $this->forceUnitSurrender($state, $eId, $side, 'Cohesion <= -26 approached by enemy combat unit', 'SPI 6.26');
                } elseif (!$state->isCombatUnit($eUnit) && $this->isLoneNonCombatInHex($state, $eHex, $eUnit['side'])) {
                    // Bare HQ / 0-TOE unit alone in enemy ZOC is captured (SPI 3.36, 10.29, R-164)
                    if (($eUnit['unit_type'] ?? '') !== 'commander' && ($eUnit['unit_type'] ?? '') !== 'raider') {
                        $emitted[] = $this->forceUnitSurrender($state, $eId, $side, 'Lone non-combat unit/HQ overrun by enemy ZOC', 'SPI 3.36, 10.29');
                    }
                }
            }
        }

        FogOfWar::refreshSpotting($state, $map);

        return [
            'ok' => true,
            'hex' => $destHex,
            'cp_spent' => round($actualCpSpent, 2),
            'excess_cp' => $newExcess,
            'breakdown' => $breakdownResult,
            'events' => $emitted,
        ];
    }

    /**
     * Resolves a Breakdown check using breakdown.json & breakdown-adjustments.json
     * (SPI 21.1-21.4 + Errata E-023).
     *
     * @return array{checked: bool, column?: string, roll?: int, percent?: int, lost: int, marker_ids?: string[], events: list<array<string, mixed>>}
     */
    public function checkBreakdown(
        GameState $state,
        DataLoader $data,
        string $unitId,
        ?float $accumulatedBp = null,
        bool $halfCpInSandstorm = false,
        ?string $startHexForHalfDrop = null
    ): array {
        $unit = $state->unit($unitId);
        if ($unit === null || !$this->unitCanBreakDown($unit)) {
            return ['checked' => false, 'lost' => 0, 'events' => []];
        }

        $bp = $accumulatedBp ?? (float) ($unit['breakdown_points'] ?? 0.0);
        $bpCeil = (int) ceil($bp);
        if ($bpCeil <= 3) {
            return ['checked' => false, 'lost' => 0, 'events' => []];
        }

        $table = $data->table('breakdown', true);
        $columns = $table['columns'] ?? [];

        // Find base column index from accumulated BP
        $baseColIdx = 0;
        foreach ($columns as $idx => $col) {
            $min = (int) $col['min'];
            $max = $col['max'] === null ? PHP_INT_MAX : (int) $col['max'];
            if ($bpCeil >= $min && $bpCeil <= $max) {
                $baseColIdx = $idx;
                break;
            }
        }

        // Only re-check if unit climbed into a strictly higher base column (SPI 21.25)
        $lastCol = (int) ($unit['breakdown_last_col'] ?? -1);
        if ($baseColIdx <= $lastCol) {
            return ['checked' => false, 'lost' => 0, 'events' => []];
        }
        $unit['breakdown_last_col'] = $baseColIdx;

        // Compute BAR shift + weather shifts (SPI 21.32, E-023)
        $barShift = $this->parseBarShift($unit, $data);
        $weather = $state->weather();
        $weatherShift = 0;
        if (($weather['condition'] ?? 'normal') === 'hot') {
            $weatherShift += 1;
        }
        if ($halfCpInSandstorm) {
            $weatherShift += 1;
        }

        $finalColIdx = $baseColIdx + $barShift + $weatherShift;
        if ($finalColIdx < 1) {
            // Shifted below 4-10 means 0-3 (no breakdown, SPI 21.32)
            $state->setUnit($unitId, $unit);
            return ['checked' => true, 'column' => '0-3', 'roll' => 0, 'percent' => 0, 'lost' => 0, 'events' => []];
        }
        $finalColIdx = min(count($columns) - 1, $finalColIdx);
        $colId = (string) $columns[$finalColIdx]['id'];

        $rng = $state->getRng();
        $roll = $rng->d66();
        $state->syncRng($rng);

        $percent = 0;
        foreach (($table['rows'] ?? []) as $row) {
            if (($row['column'] ?? '') !== $colId) {
                continue;
            }
            $from = (int) ($row['dice']['from'] ?? 11);
            $to = (int) ($row['dice']['to'] ?? 66);
            if ($roll >= $from && $roll <= $to) {
                $percent = (int) ($row['percent'] ?? 0);
                break;
            }
        }

        $strength = $state->unitStrength($unitId);
        // Single-point group ignores 10% result (SPI 21.33)
        if ($strength === 1 && $percent === 10) {
            $percent = 0;
        }

        $lost = ($percent > 0 && $strength > 0) ? min($strength, (int) ceil($strength * ($percent / 100.0))) : 0;
        $markerIds = [];
        $events = [];

        if ($lost > 0) {
            $weaponName = (string) ($unit['toe'][0]['weapon'] ?? $unit['unit_type']);
            $unit = $this->applyToeLoss($unit, $lost);
            $markers = $state->markers();
            $side = (string) ($unit['side'] ?? 'axis');
            $nation = (string) ($unit['nation'] ?? 'cw');
            $destHex = (string) ($unit['hex'] ?? '');

            if ($startHexForHalfDrop !== null && $startHexForHalfDrop !== $destHex && $lost >= 1) {
                // SPI 21.41: at least half left in starting hex if move began within 2 hexes of enemy > battalion
                $leftBehind = (int) ceil($lost / 2);
                $atDest = $lost - $leftBehind;
                $mId1 = 'bv-' . $unitId . '-' . $state->turn() . '-' . $state->opstage() . '-' . $rng->rollCount();
                $markers['broken_vehicles'][$mId1] = [
                    'id' => $mId1,
                    'hex' => $startHexForHalfDrop,
                    'side' => $side,
                    'nation' => $nation,
                    'unit_type' => $unit['unit_type'],
                    'weapon' => $weaponName,
                    'points' => $leftBehind,
                    'destroyed' => false,
                    'towed_this_stage' => false,
                ];
                $markerIds[] = $mId1;
                if ($atDest > 0) {
                    $mId2 = $mId1 . '-b';
                    $markers['broken_vehicles'][$mId2] = [
                        'id' => $mId2,
                        'hex' => $destHex,
                        'side' => $side,
                        'nation' => $nation,
                        'unit_type' => $unit['unit_type'],
                        'weapon' => $weaponName,
                        'points' => $atDest,
                        'destroyed' => false,
                        'towed_this_stage' => false,
                    ];
                    $markerIds[] = $mId2;
                }
            } else {
                $mId = 'bv-' . $unitId . '-' . $state->turn() . '-' . $state->opstage() . '-' . $rng->rollCount();
                $markers['broken_vehicles'][$mId] = [
                    'id' => $mId,
                    'hex' => $destHex,
                    'side' => $side,
                    'nation' => $nation,
                    'unit_type' => $unit['unit_type'],
                    'weapon' => $weaponName,
                    'points' => $lost,
                    'destroyed' => false,
                    'towed_this_stage' => false,
                ];
                $markerIds[] = $mId;
            }
            $state->setMarkers($markers);

            $events[] = $state->recordEvent(
                'movement',
                $side,
                "{$unit['name']} suffered {$percent}% breakdown on col {$colId} (roll {$roll}): {$lost} point(s) broken down.",
                'SPI 21.38',
                ['strength' => $strength],
                ['strength' => $unit['strength_points'], 'markers' => $markerIds],
                null,
                ['unit_id' => $unitId, 'column' => $colId, 'roll' => $roll, 'percent' => $percent, 'lost' => $lost]
            );
        }

        $state->setUnit($unitId, $unit);

        return [
            'checked' => true,
            'column' => $colId,
            'roll' => $roll,
            'percent' => $percent,
            'lost' => $lost,
            'marker_ids' => $markerIds,
            'events' => $events,
        ];
    }

    /**
     * Places a phasing unit into Reserve I (SPI 18.11, 0 CP).
     *
     * @return array{ok: bool, error?: string, events: list<array<string, mixed>>}
     */
    public function designateReserve(GameState $state, string $unitId): array
    {
        $unit = $state->unit($unitId);
        if ($unit === null) {
            return ['ok' => false, 'error' => "Unknown unit {$unitId}", 'events' => []];
        }
        if (($unit['status'] ?? 'active') !== 'active') {
            return ['ok' => false, 'error' => 'Only active units may enter Reserve [SPI 18.11].', 'events' => []];
        }

        $prev = $unit['status'];
        $unit['status'] = 'reserve';
        $unit['reserve_level'] = 1;
        $state->setUnit($unitId, $unit);

        $ev = $state->recordEvent(
            'movement',
            (string) $unit['side'],
            "{$unit['name']} designated Reserve I.",
            'SPI 18.11',
            ['status' => $prev],
            ['status' => 'reserve', 'reserve_level' => 1]
        );
        return ['ok' => true, 'events' => [$ev]];
    }

    /**
     * Alias for releaseReserve() (SPI 18.23-18.26, 0 CP).
     *
     * @return array{ok: bool, error?: string, events: list<array<string, mixed>>}
     */
    public function releaseFromReserve(GameState $state, string $unitId): array
    {
        return $this->releaseReserve($state, $unitId);
    }

    /**
     * Releases a unit from Reserve I or II (SPI 18.23-18.26, 0 CP).
     *
     * @return array{ok: bool, error?: string, events: list<array<string, mixed>>}
     */
    public function releaseReserve(GameState $state, string $unitId): array
    {
        $unit = $state->unit($unitId);
        if ($unit === null || ($unit['status'] ?? '') !== 'reserve') {
            return ['ok' => false, 'error' => 'Unit is not in Reserve.', 'events' => []];
        }

        $level = max(1, (int) ($unit['reserve_level'] ?? 1));
        $unit['status'] = 'active';
        $unit['reserve_level'] = 0;
        $unit['released_from_reserve'] = $level;
        $state->setUnit($unitId, $unit);

        $ev = $state->recordEvent(
            'movement',
            (string) $unit['side'],
            "{$unit['name']} released from Reserve {$level}.",
            'SPI 18.23',
            ['status' => 'reserve', 'reserve_level' => $level],
            ['status' => 'active', 'released_from_reserve' => $level]
        );
        return ['ok' => true, 'events' => [$ev]];
    }

    /**
     * Flips unreleased Reserve I units to Reserve II after the first release segment (SPI 18.13).
     *
     * @return list<array<string, mixed>>
     */
    public function flipUnheldReservesToLevelTwo(GameState $state, string $side): array
    {
        $events = [];
        foreach ($state->units() as $id => $u) {
            if (($u['side'] ?? '') === $side && ($u['status'] ?? '') === 'reserve' && (int) ($u['reserve_level'] ?? 0) === 1) {
                $u['reserve_level'] = 2;
                $state->setUnit($id, $u);
                $events[] = $state->recordEvent('movement', $side, "{$u['name']} flipped from Reserve I to Reserve II.", 'SPI 18.13');
            }
        }
        return $events;
    }

    /**
     * Evaluates whether a non-phasing unit may react to an adjacent moving enemy unit (SPI 8.5, R-006..R-008, R-139).
     *
     * @return array{allowed: bool, reason: ?string}
     */
    public function canReact(
        GameState $state,
        MapGraph $map,
        string $reactingUnitId,
        string $triggeringUnitId,
        bool $assaultDeclared = false
    ): array {
        $reactor = $state->unit($reactingUnitId);
        $trigger = $state->unit($triggeringUnitId);
        if ($reactor === null || $trigger === null) {
            return ['allowed' => false, 'reason' => 'Unit not found.'];
        }
        if (($reactor['status'] ?? '') !== 'active' || (int) ($reactor['cohesion'] ?? 0) <= -26) {
            return ['allowed' => false, 'reason' => 'Unit cannot react in current status/cohesion.'];
        }
        if (!$this->isUnitMotorized($state, $reactor)) {
            return ['allowed' => false, 'reason' => 'Non-motorised units cannot react [SPI 8.53a].'];
        }
        if (!empty($reactor['contact']) || !empty($reactor['engaged'])) {
            return ['allowed' => false, 'reason' => 'Unit already in contact or engaged cannot react [SPI 8.53d, R-008].'];
        }

        // Pinning check: triggering CPA exceeds reactor CPA by >= 6 AND assault declared (SPI 8.53b)
        if ($assaultDeclared) {
            $trigCpa = $state->unitEffectiveCpa($trigger, true);
            $reacCpa = $state->unitEffectiveCpa($reactor, true);
            if (($trigCpa - $reacCpa) >= 6) {
                // Size limit: battalion cannot pin division, company cannot pin brigade+ (SPI 8.54)
                $trigRank = $this->echelonRank((string) ($trigger['echelon'] ?? 'battalion'));
                $reacRank = $this->echelonRank((string) ($reactor['echelon'] ?? 'battalion'));
                $blockedBySize = ($trigRank <= 2 && $reacRank >= 4) || ($trigRank <= 1 && $reacRank >= 3);
                if (!$blockedBySize) {
                    return ['allowed' => false, 'reason' => "Pinned by faster assaulting enemy (CPA {$trigCpa} vs {$reacCpa}) [SPI 8.53b]."];
                }
            }
        }

        return ['allowed' => true, 'reason' => null];
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $tec
     * @return array<string, array<string, mixed>>
     */
    private function indexTecRows(array $tec, string $kind): array
    {
        $cacheKey = $kind . ':' . count($tec['rows'] ?? []);
        if (isset($this->tecRowCache[$cacheKey])) {
            return $this->tecRowCache[$cacheKey];
        }
        $out = [];
        foreach (($tec['rows'] ?? []) as $row) {
            if (($row['kind'] ?? '') === $kind && isset($row['terrain'])) {
                $out[(string) $row['terrain']] = $row;
            }
        }
        $this->tecRowCache[$cacheKey] = $out;
        return $out;
    }

    /**
     * @param array<string, mixed> $unit
     */
    private function isUnitMotorized(GameState $state, array $unit): bool
    {
        if (!empty($unit['motorized'])) {
            return true;
        }
        return in_array($unit['unit_type'] ?? '', ['tank', 'recce', 'truck', 'commander', 'raider', 'recovery'], true);
    }

    /**
     * @param array<string, mixed> $unit
     */
    private function isMixedFormation(GameState $state, array $unit): bool
    {
        if (($unit['unit_type'] ?? '') !== 'hq') {
            return false;
        }
        $hasFoot = false;
        $hasMot = false;
        foreach ($state->attachedUnits((string) $unit['id']) as $sub) {
            if ($this->isUnitMotorized($state, $sub)) {
                $hasMot = true;
            } else {
                $hasFoot = true;
            }
        }
        return $hasFoot && $hasMot;
    }

    /**
     * @param array<string, mixed> $unit
     */
    private function isLightTruckOrMotorcycle(array $unit): bool
    {
        $name = strtolower((string) ($unit['name'] ?? ''));
        if (str_contains($name, 'motorcycle') || str_contains($name, 'bersaglieri mc')) {
            return true;
        }
        if (($unit['unit_type'] ?? '') === 'truck') {
            $t = $unit['trucks_assigned'] ?? [];
            return ($t['light'] ?? 0) > 0 && ($t['medium'] ?? 0) === 0 && ($t['heavy'] ?? 0) === 0;
        }
        return false;
    }

    /**
     * @param array<string, mixed> $unit
     */
    private function unitCanBreakDown(array $unit): bool
    {
        $type = (string) ($unit['unit_type'] ?? 'infantry');
        if (in_array($type, ['hq', 'raider', 'infantry', 'engineer'], true)) {
            return false;
        }
        $name = strtolower((string) ($unit['name'] ?? ''));
        if (str_contains($name, 'motorcycle') || str_contains($name, 'camel') || str_contains($name, 'meharisti')) {
            return false;
        }
        // Towed artillery doesn't break down; SP guns do (SPI 3.5, 21.11)
        if ($type === 'artillery' || $type === 'anti-tank' || $type === 'anti-aircraft') {
            return (int) ($unit['ratings']['armour_protection'] ?? 0) > 0;
        }
        return in_array($type, ['tank', 'recce', 'truck', 'commander', 'recovery'], true);
    }

    /**
     * Parses a unit's Breakdown Adjustment Rating (e.g. '2L' => -2, '1R' => +1, '0' => 0)
     * with fallback to breakdown-adjustments.json and Errata E-023 (M13/40 = 1R).
     *
     * @param array<string, mixed> $unit
     */
    private function parseBarShift(array $unit, DataLoader $data): int
    {
        $bar = strtoupper(trim((string) ($unit['bar'] ?? '')));
        if ($bar !== '' && $bar !== '0') {
            if (preg_match('/^(\d+)([LR])$/', $bar, $m) === 1) {
                $n = (int) $m[1];
                return $m[2] === 'L' ? -$n : $n;
            }
            if (is_numeric($bar)) {
                return (int) $bar;
            }
        }

        // Errata E-023: Italian M13/40 BAR is 1R
        foreach (($unit['toe'] ?? []) as $t) {
            $w = strtoupper((string) ($t['weapon'] ?? ''));
            if (str_contains($w, 'M13/40') || str_contains($w, 'M 13/40')) {
                return 1;
            }
        }

        $adj = $data->table('breakdown-adjustments', true);
        $type = (string) ($unit['unit_type'] ?? '');
        $lookup = match ($type) {
            'truck', 'commander' => 'truck',
            'recce' => 'armoured-recce',
            'tank' => 'tank',
            default => '',
        };
        foreach (($adj['rows'] ?? []) as $row) {
            if (($row['vehicle'] ?? '') === $lookup) {
                return (int) ($row['shift'] ?? 0);
            }
        }
        return 0;
    }

    /**
     * @param array<string, mixed> $destInfo
     */
    private function isWestOfMarbleArch(MapGraph $map, array $destInfo): bool
    {
        $ma = $map->hex(self::CW_WEST_LIMIT_HEX);
        if ($ma === null) {
            return false;
        }
        $destSheet = (string) ($destInfo['sheet'] ?? '');
        if ($destSheet !== 'A') {
            return false;
        }
        $destCol = (int) ($destInfo['global_col'] ?? ($destInfo['col'] ?? 99));
        $maCol = (int) ($ma['global_col'] ?? ($ma['col'] ?? 9));
        return $destCol < $maCol;
    }

    private function isWithinTwoHexesOfMajorEnemy(GameState $state, MapGraph $map, string $hexId, string $side): bool
    {
        $enemy = GameState::enemySide($side);
        foreach ($state->units() as $u) {
            if (($u['side'] ?? '') !== $enemy || empty($u['hex']) || !$state->isCombatUnit($u)) {
                continue;
            }
            if ($this->echelonRank((string) ($u['echelon'] ?? 'battalion')) <= 2) {
                continue; // Must be bigger than a battalion (SPI 21.41)
            }
            if ($map->distance($hexId, (string) $u['hex']) <= 2) {
                return true;
            }
        }
        return false;
    }

    private function isLoneNonCombatInHex(GameState $state, string $hexId, string $side): bool
    {
        foreach ($state->unitsInHex($hexId, $side, true) as $u) {
            if ($state->isCombatUnit($u)) {
                return false;
            }
        }
        return true;
    }

    /**
     * @param array<string, mixed> $unit
     * @return array<string, mixed>
     */
    private function applyToeLoss(array $unit, int $points): array
    {
        $rem = $points;
        if (!empty($unit['toe']) && is_array($unit['toe'])) {
            foreach ($unit['toe'] as $idx => $row) {
                if ($rem <= 0) {
                    break;
                }
                $cur = (int) ($row['current'] ?? 0);
                $take = min($cur, $rem);
                $unit['toe'][$idx]['current'] = $cur - $take;
                $rem -= $take;
            }
        }
        return GameState::syncUnitStrength($unit);
    }

    /**
     * @return array<string, mixed>
     */
    private function forceUnitSurrender(GameState $state, string $unitId, string $captorSide, string $reason, string $ruleRef): array
    {
        $u = $state->unit($unitId);
        if ($u === null) {
            return [];
        }
        $sp = $state->unitStrength($unitId);
        $hex = (string) ($u['hex'] ?? '');
        $u['status'] = 'surrendered';
        $u['hex'] = null;
        $state->setUnit($unitId, $u);

        $markers = $state->markers();
        $bucket = $captorSide === 'axis' ? 'axis_held' : 'cw_held';
        $prisonerPts = (($u['unit_type'] ?? '') === 'hq' && $sp === 0) ? 1 : (($u['unit_class'] ?? '') === 'infantry' ? $sp : 0);
        if ($prisonerPts > 0) {
            $markers['prisoners'][$bucket][] = [
                'id' => 'pow-' . $unitId . '-' . $state->turn(),
                'hex' => $hex,
                'points' => $prisonerPts,
                'guards' => 0,
                'from_unit' => $unitId,
            ];
            $state->setMarkers($markers);
        }

        return $state->recordEvent(
            'combat',
            $captorSide,
            "{$u['name']} surrendered ({$reason}); {$prisonerPts} prisoner point(s) taken.",
            $ruleRef,
            ['status' => 'active', 'hex' => $hex],
            ['status' => 'surrendered', 'prisoners' => $prisonerPts]
        );
    }

    /**
     * Recursively collects all attached subordinate children and grandchildren of `$parentId`.
     *
     * @param array<string, bool> $visited
     * @return array<string, array<string, mixed>>
     */
    private function collectAttachedRecursive(GameState $state, string $parentId, array $visited = []): array
    {
        $visited[$parentId] = true;
        $out = [];
        foreach ($state->attachedUnits($parentId) as $subId => $subUnit) {
            if (isset($visited[$subId])) {
                continue;
            }
            $out[$subId] = $subUnit;
            foreach ($this->collectAttachedRecursive($state, $subId, $visited) as $grandId => $grandUnit) {
                $out[$grandId] = $grandUnit;
            }
        }
        return $out;
    }

    private function echelonRank(string $echelon): int
    {
        return match ($echelon) {
            'division' => 4,
            'super-brigade', 'brigade', 'regiment' => 3,
            'battalion' => 2,
            default => 1,
        };
    }
}
