<?php

declare(strict_types=1);

namespace CNA\Engine;

use CNA\Data\DataLoader;
use CNA\Data\MapGraph;
use InvalidArgumentException;

/**
 * Full 1979 CNA Three-System Land Combat & Patrol Engine
 * (SPI §§11–17, §28 + Errata E-001..E-010 + Rulings R-009..R-015, R-023, R-024, R-122, R-177).
 *
 * Systems:
 * 1. Barrage (§12) — barrage-results.json, single battalion-equivalent pinning (E-002), truck roll
 * 2. Retreat Before Assault (§13) — voluntary pull-back
 * 3. Anti-Armour Fire (§14) — anti-armour-results.json, SP guns (E-003), halftracks (E-004, R-177), destroyed tanks
 * 4. Close Assault & Probes (§15) — close-assault-results.json (E-008, R-023), assault-size-shifts.json (E-006),
 *    morale-modifier.json (R-024), unsupported armor (E-005), all-pinned shift (E-007), surrender at -17/-26 (E-009),
 *    prisoners-captured.json (§15.89, §28)
 * 5. Patrols & Reconnaissance (§16) — patrol-survival.json, patrol-reconnaissance.json, objective-loss.json (E-010)
 */
final class CombatEngine
{
    /**
     * Converts raw combat points to actual points (SPI 11.32, 11.33, Errata E-001).
     * Under 5 raw = 0; otherwise raw / 10 rounded to nearest with .5 rounding up.
     */
    public static function actualPoints(int $raw): int
    {
        if ($raw < 5) {
            return 0;
        }
        return (int) floor(($raw + 5) / 10);
    }

    /**
     * Returns all legal targets for a unit across Barrage, Anti-Armour, Close Assault, and Patrols.
     *
     * @return array{
     *   barrage: list<array{hex: string, units: string[]}>,
     *   anti_armour: list<array{hex: string, units: string[]}>,
     *   close_assault: list<array{hex: string, units: string[], prohibited_reason?: string}>,
     *   patrol: list<array{hex: string, distance: int}>
     * }
     */
    public function legalTargets(GameState $state, MapGraph $map, DataLoader $data, string $unitId): array
    {
        $unit = $state->unit($unitId);
        if ($unit === null || empty($unit['hex']) || !$state->isCombatUnit($unit)) {
            return ['barrage' => [], 'anti_armour' => [], 'close_assault' => [], 'patrol' => []];
        }
        if (in_array($unit['status'] ?? 'active', ['pinned', 'surrendered', 'eliminated', 'withdrawn', 'broken_down'], true)) {
            return ['barrage' => [], 'anti_armour' => [], 'close_assault' => [], 'patrol' => []];
        }
        if ((int) ($unit['cohesion'] ?? 0) <= -26) {
            return ['barrage' => [], 'anti_armour' => [], 'close_assault' => [], 'patrol' => []];
        }

        $hex = (string) $unit['hex'];
        $side = (string) $unit['side'];
        $enemy = GameState::enemySide($side);
        $ratings = $unit['ratings'] ?? [];
        $hasAmmo = $this->unitHasAmmo($state, $unit);

        $barrageTargets = [];
        $aaTargets = [];
        $assaultTargets = [];
        $patrolTargets = [];

        foreach ($map->neighbors($hex) as $nb) {
            $nHex = (string) ($nb['hex'] ?? '');
            if ($nHex === '') {
                continue;
            }
            $enemies = $state->enemyUnitsInHex($nHex, $side);
            if ($enemies === []) {
                continue;
            }
            $enemyIds = array_keys($enemies);
            $edge = $map->hexsideFeatures($hex, $nHex);
            $features = $edge['features'] ?? [];
            $upHex = $edge['up'] ?? null;
            $nInfo = $map->hex($nHex);
            $nTerrain = (string) ($nInfo['terrain'] ?? 'clear');

            // Barrage: any adjacent occupied hex (no LOS or hexside restrictions, SPI 12.31)
            if ($hasAmmo && (int) ($ratings['barrage'] ?? 0) > 0) {
                $barrageTargets[] = ['hex' => $nHex, 'units' => $enemyIds];
            }

            // Anti-Armour: check hexside prohibitions (SPI 14.34)
            if ($hasAmmo && (int) ($ratings['anti_armour'] ?? 0) > 0) {
                if (!$this->isAntiArmourProhibitedByHexside($features, $upHex, $nHex)) {
                    $aaTargets[] = ['hex' => $nHex, 'units' => $enemyIds];
                }
            }

            // Close Assault: motorised cannot assault up escarpment or into salt-marsh (SPI 15.36)
            if ($hasAmmo && (int) ($ratings['close_assault_offence'] ?? 0) > 0) {
                $prohibited = false;
                if (!empty($unit['motorized'])) {
                    if (in_array('escarpment', $features, true) && $upHex === $nHex) {
                        $prohibited = true;
                    }
                    if ($nTerrain === 'salt-marsh') {
                        $prohibited = true;
                    }
                }
                if (!$prohibited) {
                    $assaultTargets[] = ['hex' => $nHex, 'units' => $enemyIds];
                }
            }
        }

        // Patrol targets: enemy-occupied hexes within 5 hexes if unit eligible & cohesion > -8 (SPI 16.1-16.2)
        if ($this->isUnitPatrolEligible($unit) && (int) ($unit['cohesion'] ?? 0) > -8) {
            $seenHexes = [];
            foreach ($state->units() as $eu) {
                if (($eu['side'] ?? '') !== $enemy || empty($eu['hex'])) {
                    continue;
                }
                if (in_array($eu['status'] ?? 'active', ['eliminated', 'surrendered', 'withdrawn', 'reinforcement'], true)) {
                    continue;
                }
                $eHex = (string) $eu['hex'];
                if (isset($seenHexes[$eHex])) {
                    continue;
                }
                $dist = $map->distance($hex, $eHex);
                if ($dist >= 1 && $dist <= 5) {
                    $seenHexes[$eHex] = true;
                    $patrolTargets[] = ['hex' => $eHex, 'distance' => $dist];
                }
            }
        }

        return [
            'barrage' => $barrageTargets,
            'anti_armour' => $aaTargets,
            'close_assault' => $assaultTargets,
            'patrol' => $patrolTargets,
        ];
    }

    /**
     * Resolves an Artillery Barrage against a specific target unit in `$targetHex` (SPI §12).
     *
     * Rules enforced:
     * - Summed raw barrage points -> actual points (E-001)
     * - Best single in-hex terrain/fortification barrage shift (R-009; trucks receive no shift)
     * - Pinning covers ONLY the targeted battalion-equivalent (Errata E-002); guns never pinned; level-3 city ignores pins
     * - TOE losses + mounted infantry truck loss + separate truck column roll
     * - Combat CP cost (5 phasing / 3 non-phasing) and ammo deduction
     *
     * @param string[] $firingUnitIds
     * @param array<string, mixed> $options ['phasing' => bool, 'holding_off' => bool, 'forced_roll' => ?int, 'forced_truck_roll' => ?int]
     * @return array<string, mixed>
     */
    public function resolveBarrage(
        GameState $state,
        MapGraph $map,
        DataLoader $data,
        array $firingUnitIds,
        string $targetHex,
        ?string $targetUnitId = null,
        array $options = []
    ): array {
        if ($firingUnitIds === []) {
            throw new InvalidArgumentException('At least one firing unit is required for barrage.');
        }

        $firstFirer = $state->unit($firingUnitIds[0]);
        if ($firstFirer === null) {
            throw new InvalidArgumentException("Unknown firing unit: {$firingUnitIds[0]}");
        }
        $firingSide = (string) $firstFirer['side'];
        $targetSide = GameState::enemySide($firingSide);
        $isPhasing = (bool) ($options['phasing'] ?? true);

        $enemiesInHex = $state->unitsInHex($targetHex, $targetSide, true);
        if ($enemiesInHex === []) {
            return ['ok' => false, 'error' => "No enemy targets in {$targetHex}.", 'events' => []];
        }

        if ($targetUnitId === null || !isset($enemiesInHex[$targetUnitId])) {
            $targetUnitId = (string) array_key_first($enemiesInHex);
        }
        $target = $enemiesInHex[$targetUnitId];

        // Sum raw barrage points across firing units
        $rawBarrage = 0;
        foreach ($firingUnitIds as $fid) {
            $fu = $state->unit($fid);
            if ($fu === null || ($fu['side'] ?? '') !== $firingSide) {
                continue;
            }
            if (($fu['status'] ?? '') === 'pinned' || (int) ($fu['cohesion'] ?? 0) <= -26) {
                continue;
            }
            if (!$this->unitHasAmmo($state, $fu)) {
                continue;
            }
            $rating = (int) ($fu['ratings']['barrage'] ?? 0);
            $sp = $state->unitStrength($fid);
            $rawBarrage += $rating * $sp;

            // Spend combat CP & ammo
            $this->chargeCombatCp($state, $fid, $isPhasing ? 5 : 3);
            $this->spendAmmo($state, $fid, max(1.0, round(($rating * $sp) / 20.0, 2)));
        }

        $actualPts = self::actualPoints($rawBarrage);
        if ($actualPts <= 0) {
            return [
                'ok' => true,
                'raw_points' => $rawBarrage,
                'actual_points' => 0,
                'result' => 'no-effect',
                'pinned' => false,
                'losses' => 0,
                'truck_losses' => 0,
                'holding_off_satisfied' => false,
                'events' => [],
            ];
        }

        // Check holding-off barrage requirement (SPI 10.33): actualPts >= non-gun enemy battalion-equivalents
        $nonGunBns = 0;
        foreach ($enemiesInHex as $eu) {
            if (($eu['unit_class'] ?? '') !== 'gun' && $state->unitStackingPoints($eu, $targetHex, $map) >= 1.0) {
                $nonGunBns++;
            }
        }
        $holdingOffSatisfied = $actualPts >= max(1, $nonGunBns);

        // Best single in-hex terrain/fortification barrage shift (SPI 12.33, R-009)
        $tec = $data->table('terrain-effects', true);
        $barrageShift = $this->bestBarrageShift($state, $map, $tec, $targetHex);

        $barrageTable = $data->table('barrage-results', true);
        $columns = $barrageTable['columns'] ?? [];

        // Find base column index for actualPts
        $baseColIdx = $this->findColumnIndexByValue($columns, $actualPts);
        $shiftedColIdx = $baseColIdx + $barrageShift; // barrageShift is <= 0

        $rng = $state->getRng();
        $roll = isset($options['forced_roll']) ? (int) $options['forced_roll'] : $rng->d66();

        $targetClass = (string) ($target['unit_class'] ?? 'infantry');
        if (!in_array($targetClass, ['infantry', 'armor', 'gun', 'truck'], true)) {
            $targetClass = 'infantry';
        }

        $resultCode = 'no-effect';
        $effectiveColId = null;
        if ($shiftedColIdx >= 0) {
            $effectiveColId = (string) $columns[min(count($columns) - 1, $shiftedColIdx)]['id'];
            $resultCode = $this->lookupBarrageResult($barrageTable, $targetClass, $effectiveColId, $roll);
        }

        $losses = 0;
        $pinned = false;
        $isLevel3City = $this->isLevel3City($state, $map, $targetHex);

        if ($resultCode === 'pinned') {
            $pinned = true;
        } elseif ($resultCode === 'lose-1') {
            $losses = 1;
            $pinned = true;
        } elseif ($resultCode === 'lose-2') {
            $losses = 2;
            $pinned = true;
        }

        // Gun-class units are NEVER pinned by barrage (SPI 12.44); level-3 city ignores pinned (SPI 25.24)
        if ($targetClass === 'gun' || $isLevel3City) {
            $pinned = false;
        }

        // Apply damage and pin ONLY to the single targeted battalion-equivalent (Errata E-002)
        $prevStrength = $state->unitStrength($targetUnitId);
        $targetEliminated = false;
        if ($losses > 0) {
            $target = $this->applyToeLoss($target, $losses);
            if ($target['strength_points'] <= 0 && !in_array($target['unit_type'] ?? '', ['hq', 'commander'], true)) {
                $target['status'] = 'eliminated';
                $target['hex'] = null;
                $targetEliminated = true;
            }
        }
        if ($pinned && ($target['status'] ?? 'active') === 'active') {
            $target['status'] = 'pinned';
        }
        $target['combat_revealed'] = true;
        $state->setUnit($targetUnitId, $target);

        // Charge non-phasing defender CP for receiving barrage (SPI 11.2)
        foreach (array_keys($enemiesInHex) as $eId) {
            $this->chargeCombatCp($state, $eId, $isPhasing ? 3 : 5);
        }

        // Separate truck barrage roll (no terrain shift per SPI 12.46)
        $truckLosses = 0;
        $truckRoll = null;
        $trucks = $target['trucks_assigned'] ?? ['light' => 0, 'medium' => 0, 'heavy' => 0];
        $totalTrucks = (int) (($trucks['light'] ?? 0) + ($trucks['medium'] ?? 0) + ($trucks['heavy'] ?? 0));
        if ($totalTrucks > 0 && $baseColIdx >= 0) {
            $truckColId = (string) $columns[min(count($columns) - 1, $baseColIdx)]['id'];
            $truckRoll = isset($options['forced_truck_roll']) ? (int) $options['forced_truck_roll'] : $rng->d66();
            $truckRes = $this->lookupBarrageResult($barrageTable, 'truck', $truckColId, $truckRoll);
            $truckLosses = match ($truckRes) {
                'lose-1' => 1,
                'lose-2' => 2,
                default => 0,
            };
            // Mounted infantry destroyed also loses carrying trucks (SPI 12.46)
            if ($targetClass === 'infantry' && $losses > 0) {
                $truckLosses += $losses;
            }
            if ($truckLosses > 0) {
                $target = $this->applyTruckLoss($target, $truckLosses);
                $state->setUnit($targetUnitId, $target);
            }
        }

        $state->syncRng($rng);
        $state->incrementCombats();

        $events = [];
        $events[] = $state->recordEvent(
            'combat',
            $firingSide,
            "Barrage on {$target['name']} at {$targetHex}: {$actualPts} actual pts (shift {$barrageShift}, col " . ($effectiveColId ?? 'below-1') . ", roll {$roll}) -> {$resultCode}" . ($pinned ? ' [PINNED]' : '') . ".",
            'SPI 12.4, 12.6, E-002',
            ['strength' => $prevStrength, 'status' => 'active'],
            ['strength' => $target['strength_points'], 'status' => $target['status'], 'losses' => $losses, 'truck_losses' => $truckLosses],
            null,
            [
                'target_hex' => $targetHex,
                'target_unit_id' => $targetUnitId,
                'actual_points' => $actualPts,
                'shift' => $barrageShift,
                'roll' => $roll,
                'result' => $resultCode,
                'pinned' => $pinned,
                'losses' => $losses,
                'truck_losses' => $truckLosses,
            ]
        );
        if ($targetEliminated) {
            $events[] = $state->recordEvent(
                'combat',
                $firingSide,
                "{$target['name']} ({$targetUnitId}) eliminated by artillery barrage at {$targetHex}.",
                'SPI 12.4',
                ['hex' => $targetHex, 'status' => 'active'],
                ['hex' => null, 'status' => 'eliminated'],
                'unit_eliminated',
                ['unit_id' => $targetUnitId, 'hex' => $targetHex, 'reason' => 'barrage']
            );
        }

        return [
            'ok' => true,
            'raw_points' => $rawBarrage,
            'actual_points' => $actualPts,
            'shift' => $barrageShift,
            'column' => $effectiveColId,
            'roll' => $roll,
            'result' => $resultCode,
            'pinned' => $pinned,
            'losses' => $losses,
            'truck_roll' => $truckRoll,
            'truck_losses' => $truckLosses,
            'holding_off_satisfied' => $holdingOffSatisfied,
            'events' => $events,
        ];
    }

    /**
     * Voluntary Retreat Before Assault by an unpinned non-phasing unit (SPI §13, R-010).
     *
     * @param string[] $path
     * @return array<string, mixed>
     */
    public function retreatBeforeAssault(
        GameState $state,
        MapGraph $map,
        DataLoader $data,
        string $unitId,
        array $path
    ): array {
        $unit = $state->unit($unitId);
        if ($unit === null) {
            return ['ok' => false, 'error' => "Unknown unit {$unitId}", 'events' => []];
        }
        if (($unit['status'] ?? '') === 'pinned') {
            return ['ok' => false, 'error' => 'Pinned units cannot retreat before assault [SPI 13.1].', 'events' => []];
        }
        if ((int) ($unit['cohesion'] ?? 0) <= -26) {
            return ['ok' => false, 'error' => 'Units at cohesion -26 or worse cannot retreat before assault [SPI 13.1].', 'events' => []];
        }

        $movement = new MovementEngine();
        $res = $movement->moveUnit($state, $map, $data, $unitId, $path, ['involuntary' => false]);
        if ($res['ok']) {
            $u = $state->unit($unitId);
            if ($u !== null) {
                $u['retreated_before_assault'] = true;
                $state->setUnit($unitId, $u);
            }
        }
        return $res;
    }

    /**
     * Resolves simultaneous Anti-Armour Fire between phasing attackers and defenders in `$targetHex` (SPI §14).
     *
     * Rules enforced:
     * - Hexside prohibitions (§14.34)
     * - Terrain + hexside shifts apply ONLY to phasing side's fire (R-015)
     * - Phasing side reads one row lower on anti-armour-results.json (11/12 stays put)
     * - Simultaneous damage absorption via armour protection rating
     * - SP guns use protection only; back SP guns untouched (Errata E-003)
     * - Halftracks armoured only while mounted, protection doubled if sole armoured target, max 2 pts lost/segment (Errata E-004, R-177)
     * - Destroyed tanks spawn recoverable destroyed-tank markers (SPI 14.45)
     *
     * @param string[] $phasingUnitIds
     * @param string[] $defendingUnitIds Optional explicit defenders (defaults to all active unpinned defenders in targetHex)
     * @param array<string, mixed> $options ['forced_phasing_roll' => ?int, 'forced_defender_roll' => ?int]
     * @return array<string, mixed>
     */
    public function resolveAntiArmour(
        GameState $state,
        MapGraph $map,
        DataLoader $data,
        array $phasingUnitIds,
        string $targetHex,
        array $defendingUnitIds = [],
        array $options = []
    ): array {
        if ($phasingUnitIds === []) {
            return ['ok' => false, 'error' => 'No phasing units specified for anti-armour fire.', 'events' => []];
        }

        $firstAtt = $state->unit($phasingUnitIds[0]);
        if ($firstAtt === null) {
            return ['ok' => false, 'error' => "Unknown unit {$phasingUnitIds[0]}", 'events' => []];
        }
        $phasingSide = (string) $firstAtt['side'];
        $defSide = GameState::enemySide($phasingSide);

        $defUnits = [];
        if ($defendingUnitIds === []) {
            $defUnits = $state->unitsInHex($targetHex, $defSide, true);
        } else {
            foreach ($defendingUnitIds as $did) {
                $du = $state->unit($did);
                if ($du !== null && ($du['hex'] ?? '') === $targetHex && ($du['side'] ?? '') === $defSide) {
                    $defUnits[$did] = $du;
                }
            }
        }

        $tec = $data->table('terrain-effects', true);
        $aaTable = $data->table('anti-armour-results', true);

        // Compute phasing side's raw anti-armour points (filtering out hexside-prohibited attackers)
        $phasingRaw = 0;
        $worstHexsideShift = 0;
        $validAttackers = [];

        foreach ($phasingUnitIds as $aid) {
            $au = $state->unit($aid);
            if ($au === null || ($au['side'] ?? '') !== $phasingSide || empty($au['hex'])) {
                continue;
            }
            if (($au['status'] ?? '') === 'pinned' || !$this->unitHasAmmo($state, $au)) {
                continue;
            }
            // Back artillery cannot fire anti-armour (SPI 14.14)
            if (($au['unit_class'] ?? '') === 'gun' && ($au['unit_type'] ?? '') === 'artillery' && ($au['gun_position'] ?? 'forward') === 'back') {
                continue;
            }
            $edge = $map->hexsideFeatures((string) $au['hex'], $targetHex);
            $feats = $edge['features'] ?? [];
            $upHex = $edge['up'] ?? null;
            if ($this->isAntiArmourProhibitedByHexside($feats, $upHex, $targetHex)) {
                continue;
            }
            $validAttackers[$aid] = $au;
            $rating = (int) ($au['ratings']['anti_armour'] ?? 0);
            $phasingRaw += $rating * $state->unitStrength($aid);
            $hShift = $this->hexsideAntiArmourShift($feats, $upHex, $targetHex);
            if ($hShift < $worstHexsideShift) {
                $worstHexsideShift = $hShift;
            }
            $this->chargeCombatCp($state, $aid, 5);
            $this->spendAmmo($state, $aid, max(1.0, round(($rating * $state->unitStrength($aid)) / 20.0, 2)));
        }

        // Compute defending side's raw anti-armour points (unshifted per R-015)
        $defenderRaw = 0;
        foreach ($defUnits as $did => $du) {
            if (($du['status'] ?? '') === 'pinned' || !empty($du['retreated_before_assault']) || !$this->unitHasAmmo($state, $du)) {
                continue;
            }
            if (($du['unit_class'] ?? '') === 'gun' && ($du['unit_type'] ?? '') === 'artillery' && ($du['gun_position'] ?? 'forward') === 'back') {
                continue;
            }
            $rating = (int) ($du['ratings']['anti_armour'] ?? 0);
            $defenderRaw += $rating * $state->unitStrength($did);
            $this->chargeCombatCp($state, $did, 3);
            if ($rating > 0) {
                $this->spendAmmo($state, $did, max(1.0, round(($rating * $state->unitStrength($did)) / 20.0, 2)));
            }
        }

        // Terrain + hexside shift for phasing fire only (R-015)
        $inHexShift = $this->bestAntiArmourInHexShift($state, $map, $tec, $targetHex);
        $phasingTotalShift = $inHexShift + $worstHexsideShift;

        $rng = $state->getRng();
        $phasingDamage = 0;
        $phasingRoll = null;
        if ($phasingRaw > 0) {
            $phasingActual = self::actualPoints($phasingRaw);
            $colVal = $phasingRaw < 5 ? 0 : max(0, $phasingActual + $phasingTotalShift);
            $phasingRoll = isset($options['forced_phasing_roll']) ? (int) $options['forced_phasing_roll'] : $rng->d66();
            // Phasing player reads ONE row lower (SPI 14.6)
            $phasingDamage = $this->lookupAntiArmourDamage($aaTable, $phasingRoll, $colVal, true);
        }

        $defenderDamage = 0;
        $defenderRoll = null;
        if ($defenderRaw > 0 && $validAttackers !== []) {
            $defenderActual = self::actualPoints($defenderRaw);
            $colVal = $defenderRaw < 5 ? 0 : $defenderActual; // Unshifted per R-015
            $defenderRoll = isset($options['forced_defender_roll']) ? (int) $options['forced_defender_roll'] : $rng->d66();
            $defenderDamage = $this->lookupAntiArmourDamage($aaTable, $defenderRoll, $colVal, false);
        }

        $state->syncRng($rng);

        // Apply damage simultaneously! (SPI 14.0)
        $defLossSummary = $this->applyAntiArmourDamageToUnits($state, $defUnits, $phasingDamage, $targetHex);
        $attLossSummary = $this->applyAntiArmourDamageToUnits($state, $validAttackers, $defenderDamage, null);

        $state->incrementCombats();
        $events = [];
        $events[] = $state->recordEvent(
            'combat',
            $phasingSide,
            "Anti-armour exchange at {$targetHex}: phasing dealt {$phasingDamage} dmg (lost {$defLossSummary['points_lost']} def SP), defenders dealt {$defenderDamage} dmg (lost {$attLossSummary['points_lost']} att SP).",
            'SPI 14.4, 14.6, E-003, E-004, R-015',
            null,
            [
                'phasing_damage' => $phasingDamage,
                'defender_losses' => $defLossSummary,
                'defender_damage' => $defenderDamage,
                'attacker_losses' => $attLossSummary,
            ]
        );
        foreach (($defLossSummary['eliminated'] ?? []) as $elim) {
            $events[] = $state->recordEvent(
                'combat',
                $phasingSide,
                "{$elim['name']} ({$elim['unit_id']}) eliminated by anti-armour fire at {$elim['hex']}.",
                'SPI 14.4',
                ['hex' => $elim['hex'], 'status' => 'active'],
                ['hex' => null, 'status' => 'eliminated'],
                'unit_eliminated',
                ['unit_id' => $elim['unit_id'], 'hex' => $elim['hex'], 'reason' => 'anti_armour']
            );
        }
        foreach (($attLossSummary['eliminated'] ?? []) as $elim) {
            $events[] = $state->recordEvent(
                'combat',
                $defSide,
                "{$elim['name']} ({$elim['unit_id']}) eliminated by defending anti-armour fire at {$elim['hex']}.",
                'SPI 14.4',
                ['hex' => $elim['hex'], 'status' => 'active'],
                ['hex' => null, 'status' => 'eliminated'],
                'unit_eliminated',
                ['unit_id' => $elim['unit_id'], 'hex' => $elim['hex'], 'reason' => 'anti_armour']
            );
        }

        return [
            'ok' => true,
            'phasing_raw' => $phasingRaw,
            'phasing_shift' => $phasingTotalShift,
            'phasing_roll' => $phasingRoll,
            'phasing_damage' => $phasingDamage,
            'defender_raw' => $defenderRaw,
            'defender_roll' => $defenderRoll,
            'defender_damage' => $defenderDamage,
            'defender_losses' => $defLossSummary,
            'attacker_losses' => $attLossSummary,
            'events' => $events,
        ];
    }

    /**
     * Resolves a Close Assault or Probe against `$targetHex` (SPI §15, §17, §28).
     *
     * Rules enforced:
     * - Automatic surrender if defender cohesion <= -17 (Errata E-009) or all defenders out of ammo (§15.13)
     * - Unsupported armor penalty (Errata E-005: -1 actual per 1-3 unsupported tank pts, max -4)
     * - Double raw strength (±2 cols) or All Defenders Pinned (defends at 0 + 2 cols, Errata E-007)
     * - Size shifts via assault-size-shifts.json (Errata E-006)
     * - Terrain + hexside + fortification + minefield + engineer shifts (§15.3, §23.24)
     * - Morale rolls via morale-modifier.json (R-024 gap fix, Rommel +1 bonus, +1 morale surrender exemption, mutual surrender -> Engaged)
     * - CRT lookup via close-assault-results.json (Errata E-008 +4 col fix, R-023 +2 col gap fix)
     * - Overrun (+11+ cols: defender rounds up, back guns exposed)
     * - Gun vulnerability losses (§15.84), Prisoners Captured (§15.89, §28), 30% -> 3 DP, victory -> +3 RP
     * - Mandatory retreats (or +10% per hex not retreated, major city stops retreat) + advance after combat
     * - Non-phasing -2 CP refund when final differential <= -4 (§11.2)
     *
     * @param string[] $attackerUnitIds
     * @param array<string, mixed> $options [
     *   'probe' => bool,
     *   'advance_after_combat' => bool,
     *   'forced_att_roll' => ?array{d1:int,d2:int},
     *   'forced_def_roll' => ?array{d1:int,d2:int},
     *   'forced_att_morale_roll' => ?int,
     *   'forced_def_morale_roll' => ?int,
     *   'forced_prisoner_roll' => ?int,
     *   'barraged_this_segment' => bool,
     * ]
     * @return array<string, mixed>
     */
    public function resolveCloseAssault(
        GameState $state,
        MapGraph $map,
        DataLoader $data,
        array $attackerUnitIds,
        string $targetHex,
        array $options = []
    ): array {
        if ($attackerUnitIds === []) {
            return ['ok' => false, 'error' => 'No attacking units specified.', 'events' => []];
        }

        $firstAtt = $state->unit($attackerUnitIds[0]);
        if ($firstAtt === null) {
            return ['ok' => false, 'error' => "Unknown attacking unit {$attackerUnitIds[0]}", 'events' => []];
        }
        $attSide = (string) $firstAtt['side'];
        $defSide = GameState::enemySide($attSide);
        $isProbe = !empty($options['probe']);

        $attackers = [];
        foreach ($attackerUnitIds as $aid) {
            $au = $state->unit($aid);
            if ($au !== null && ($au['side'] ?? '') === $attSide && ($au['status'] ?? 'active') === 'active' && $this->unitHasAmmo($state, $au)) {
                $attackers[$aid] = $au;
            }
        }
        if ($attackers === []) {
            return ['ok' => false, 'error' => 'No eligible active attackers with ammunition.', 'events' => []];
        }

        $defenders = $state->unitsInHex($targetHex, $defSide, true);
        if ($defenders === []) {
            return ['ok' => false, 'error' => "No defenders in {$targetHex}.", 'events' => []];
        }

        $events = [];

        // Check automatic surrender before combat: all defenders out of ammo (SPI 15.13) or cohesion <= -17 (Errata E-009)
        $allOutOfAmmo = true;
        foreach ($defenders as $du) {
            if ($this->unitHasAmmo($state, $du)) {
                $allOutOfAmmo = false;
                break;
            }
        }
        $defCohesion = $this->sideCohesionLevel($state, $defenders, $targetHex, $map);
        if ($allOutOfAmmo || $defCohesion <= -17) {
            $reason = $allOutOfAmmo ? 'All defenders out of ammunition [SPI 15.13]' : "Defender cohesion {$defCohesion} <= -17 on close assault [SPI 15.88, E-009]";
            $surrenderedIds = [];
            $totalPrisoners = 0;
            foreach ($defenders as $did => $du) {
                $sp = $state->unitStrength($did);
                $du['status'] = 'surrendered';
                $du['hex'] = null;
                $state->setUnit($did, $du);
                $surrenderedIds[] = $did;
                if (($du['unit_class'] ?? 'infantry') === 'infantry') {
                    $totalPrisoners += $sp;
                }
            }
            if ($totalPrisoners > 0) {
                $this->addPrisoners($state, $attSide, $targetHex, $totalPrisoners, implode(',', $surrenderedIds));
            }
            $this->awardVictoryCohesion($state, $attackers);
            $this->advanceIntoVacatedHex($state, $map, $data, $attackers, $targetHex, !empty($options['advance_after_combat']));
            $state->incrementCombats();
            $events[] = $state->recordEvent(
                'combat',
                $attSide,
                "Automatic surrender at {$targetHex} ({$reason}): {$totalPrisoners} prisoner point(s) taken.",
                $allOutOfAmmo ? 'SPI 15.13' : 'SPI 15.88, E-009',
                ['defenders' => $surrenderedIds],
                ['surrendered' => true, 'prisoners' => $totalPrisoners]
            );
            return [
                'ok' => true,
                'auto_surrender' => true,
                'surrender_side' => $defSide,
                'prisoners' => $totalPrisoners,
                'events' => $events,
            ];
        }

        // Charge combat CP (SPI 11.2)
        foreach (array_keys($attackers) as $aid) {
            $this->chargeCombatCp($state, $aid, $isProbe ? 2 : 5);
        }
        foreach (array_keys($defenders) as $did) {
            $this->chargeCombatCp($state, $did, $isProbe ? 2 : 3);
        }

        // Raw close-assault strength & unsupported armor calculation (SPI 15.4, Errata E-005)
        $attRaw = 0;
        $attTankPtsByHex = [];
        $attInfPtsByHex = [];
        $allProbersRecce = $isProbe;

        foreach ($attackers as $aid => $au) {
            $sp = $state->unitStrength($aid);
            $offRating = (int) ($au['ratings']['close_assault_offence'] ?? 0);
            $attRaw += $offRating * $sp;
            $aHex = (string) ($au['hex'] ?? '');
            if (($au['unit_type'] ?? '') === 'tank') {
                $attTankPtsByHex[$aHex] = ($attTankPtsByHex[$aHex] ?? 0) + $sp;
            } elseif (($au['unit_type'] ?? '') === 'infantry') {
                $attInfPtsByHex[$aHex] = ($attInfPtsByHex[$aHex] ?? 0) + $sp;
            }
            if (($au['unit_type'] ?? '') !== 'recce') {
                $allProbersRecce = false;
            }
            $this->spendAmmo($state, $aid, max(1.0, round(($offRating * $sp) / 20.0, 2)));
        }

        $allDefendersPinned = true;
        $defRaw = 0;
        $defLossBaseRaw = 0;
        $defTankPts = 0;
        $defInfPts = 0;

        foreach ($defenders as $did => $du) {
            $sp = $state->unitStrength($did);
            $defRating = (int) ($du['ratings']['close_assault_defence'] ?? 0);
            $unitRaw = $defRating * $sp;
            $defLossBaseRaw += $unitRaw;

            $isPinned = ($du['status'] ?? '') === 'pinned';
            if (!$isPinned) {
                $allDefendersPinned = false;
            }
            if (!$isPinned && empty($du['retreated_before_assault']) && $this->unitHasAmmo($state, $du)) {
                $defRaw += $unitRaw;
                if (($du['unit_type'] ?? '') === 'tank') {
                    $defTankPts += $sp;
                } elseif (($du['unit_type'] ?? '') === 'infantry') {
                    $defInfPts += $sp;
                }
                $this->spendAmmo($state, $did, max(1.0, round($unitRaw / 20.0, 2)));
            }
        }

        // Convert raw to actual (SPI 15.27: if BOTH under 10 raw, compare raw as actual)
        if ($attRaw < 10 && $defRaw < 10) {
            $attActual = $attRaw;
            $defActual = $allDefendersPinned ? 0 : $defRaw;
        } else {
            $attActual = self::actualPoints($attRaw);
            $defActual = $allDefendersPinned ? 0 : self::actualPoints($defRaw);
        }

        // Unsupported armor reduction (SPI 15.4, Errata E-005): -1 actual per 1-3 unsupported tank pts, max 4
        $attUnsupportedTanks = 0;
        foreach ($attTankPtsByHex as $h => $tPts) {
            $attUnsupportedTanks += max(0, $tPts - ($attInfPtsByHex[$h] ?? 0));
        }
        $attArmorPenalty = $attUnsupportedTanks > 0 ? min(4, (int) ceil($attUnsupportedTanks / 3)) : 0;
        $attActual = max(0, $attActual - $attArmorPenalty);

        $defUnsupportedTanks = max(0, $defTankPts - $defInfPts);
        $defArmorPenalty = $defUnsupportedTanks > 0 ? min(4, (int) ceil($defUnsupportedTanks / 3)) : 0;
        $defActual = max(0, $defActual - $defArmorPenalty);

        $basicDiff = $attActual - $defActual;

        // Column shifts (cumulative, SPI 15.3-15.6)
        $tec = $data->table('terrain-effects', true);
        $terrainShift = $this->closeAssaultTerrainShift($state, $map, $tec, $attackers, $targetHex);

        // Double raw strength shift OR all defenders pinned shift (Errata E-007)
        $strengthShift = 0;
        if ($allDefendersPinned) {
            $strengthShift = 2; // Errata E-007
        } elseif ($defRaw > 0 && $attRaw >= ($defRaw * 2)) {
            $strengthShift = 2;
        } elseif ($attRaw > 0 && $defRaw >= ($attRaw * 2)) {
            $strengthShift = -2;
        }

        // Formation size shift via assault-size-shifts.json (Errata E-006)
        $sizeTable = $data->table('assault-size-shifts', true);
        $sizeShift = $this->computeSizeShift($state, $sizeTable, $attackers, $defenders, $targetHex, $map);

        // Morale checks via morale-modifier.json (SPI 17.2, R-024, Rommel +1)
        $moraleTable = $data->table('morale-modifier', true);
        $rng = $state->getRng();

        $attCoh = $this->sideCohesionLevel($state, $attackers, null, $map);
        $attBasicMorale = $this->sideBasicMorale($state, $attackers, $map);
        $defBasicMorale = $this->sideBasicMorale($state, $defenders, $map);

        $attMoraleRoll = isset($options['forced_att_morale_roll']) ? (int) $options['forced_att_morale_roll'] : $rng->d66();
        $defMoraleRoll = isset($options['forced_def_morale_roll']) ? (int) $options['forced_def_morale_roll'] : $rng->d66();

        $attMoraleRes = $this->resolveMoraleCheck($state, $moraleTable, $attSide, $attBasicMorale, $attCoh, $attMoraleRoll, $attRaw, $defRaw, $attackers);
        $defMoraleRes = $this->resolveMoraleCheck($state, $moraleTable, $defSide, $defBasicMorale, $defCohesion, $defMoraleRoll, $defRaw, $attRaw, $defenders);

        // Handle Morale Surrender results (SPI 17.25-17.26)
        if ($attMoraleRes['surrender'] && $defMoraleRes['surrender']) {
            // Mutual surrender cancels: fight called off, both Engaged (SPI 17.25)
            foreach ($attackers as $aid => $au) {
                $au['engaged'] = true;
                $state->setUnit($aid, $au);
            }
            foreach ($defenders as $did => $du) {
                $du['engaged'] = true;
                $state->setUnit($did, $du);
            }
            $state->syncRng($rng);
            $events[] = $state->recordEvent('combat', $attSide, "Both sides rolled Morale Surrender at {$targetHex}; cancelled into Engaged.", 'SPI 17.25');
            return ['ok' => true, 'mutual_surrender_cancelled' => true, 'engaged' => true, 'events' => $events];
        }
        if ($defMoraleRes['surrender']) {
            $state->syncRng($rng);
            $prisoners = $this->surrenderUnits($state, $defenders, $attSide, $targetHex);
            $this->awardVictoryCohesion($state, $attackers);
            $this->advanceIntoVacatedHex($state, $map, $data, $attackers, $targetHex, !empty($options['advance_after_combat']));
            $state->incrementCombats();
            $events[] = $state->recordEvent('combat', $attSide, "Defenders at {$targetHex} surrendered on morale check (roll {$defMoraleRoll}); {$prisoners} prisoner(s).", 'SPI 17.25');
            return ['ok' => true, 'morale_surrender' => $defSide, 'prisoners' => $prisoners, 'events' => $events];
        }
        if ($attMoraleRes['surrender']) {
            $state->syncRng($rng);
            $prisoners = $this->surrenderUnits($state, $attackers, $defSide, $targetHex);
            $state->incrementCombats();
            $events[] = $state->recordEvent('combat', $defSide, "Attackers against {$targetHex} surrendered on morale check (roll {$attMoraleRoll}); {$prisoners} prisoner(s).", 'SPI 17.25');
            return ['ok' => true, 'morale_surrender' => $attSide, 'prisoners' => $prisoners, 'events' => $events];
        }

        $moraleShift = $attMoraleRes['adjusted'] - $defMoraleRes['adjusted'];
        $finalDiff = $basicDiff + $terrainShift + $strengthShift + $sizeShift + $moraleShift;

        // Non-phasing -2 CP refund if final differential <= -4 and not barraged (SPI 11.2)
        if ($finalDiff <= -4 && empty($options['barraged_this_segment'])) {
            foreach (array_keys($defenders) as $did) {
                $du = $state->unit($did);
                if ($du !== null) {
                    $du['cpa_used'] = max(0.0, round((float) $du['cpa_used'] - 2.0, 2));
                    $state->setUnit($did, $du);
                }
            }
        }

        // Lookup Close Assault CRT (close-assault-results.json with Errata E-008 + R-023)
        $crt = $data->table('close-assault-results', true);
        $colMeta = $this->resolveCloseAssaultColumn($crt, $finalDiff);
        $colId = (string) $colMeta['id'];
        $isOverrun = !empty($colMeta['overrun']);

        $attRoll = isset($options['forced_att_roll'])
            ? ['d1' => $options['forced_att_roll']['d1'], 'd2' => $options['forced_att_roll']['d2'], 'd66' => ($options['forced_att_roll']['d1'] * 10) + $options['forced_att_roll']['d2'], 'sum' => $options['forced_att_roll']['d1'] + $options['forced_att_roll']['d2']]
            : $rng->d66WithSum();
        $defRoll = isset($options['forced_def_roll'])
            ? ['d1' => $options['forced_def_roll']['d1'], 'd2' => $options['forced_def_roll']['d2'], 'd66' => ($options['forced_def_roll']['d1'] * 10) + $options['forced_def_roll']['d2'], 'sum' => $options['forced_def_roll']['d1'] + $options['forced_def_roll']['d2']]
            : $rng->d66WithSum();

        $attLossPct = $this->lookupCloseAssaultPercent($crt, 'attacker', $colId, $attRoll['d66']);
        $defLossPct = $this->lookupCloseAssaultPercent($crt, 'defender', $colId, $defRoll['d66']);

        // All-recce probe cuts prober losses by 10% (SPI 15.94)
        if ($allProbersRecce) {
            $attLossPct = max(0, $attLossPct - 10);
        }

        // Read summed-dice results (engaged, retreat 1..3, capture)
        $sums = $crt['sums'] ?? [];
        $retreatHexes = 0;
        if (is_array($sums['retreat_3'][$colId] ?? null) && in_array($defRoll['sum'], $sums['retreat_3'][$colId], true)) {
            $retreatHexes = 3;
        } elseif (is_array($sums['retreat_2'][$colId] ?? null) && in_array($defRoll['sum'], $sums['retreat_2'][$colId], true)) {
            $retreatHexes = 2;
        } elseif (is_array($sums['retreat_1'][$colId] ?? null) && in_array($defRoll['sum'], $sums['retreat_1'][$colId], true)) {
            $retreatHexes = 1;
        }

        // Engaged ignored if probe or if defender retreats (SPI 15.77, 15.91)
        $engaged = !$isProbe
            && $retreatHexes === 0
            && is_array($sums['engaged'][$colId] ?? null)
            && in_array($attRoll['sum'], $sums['engaged'][$colId], true);

        $attCaptureTriggered = is_array($sums['capture_attacker'][$colId] ?? null)
            && in_array($attRoll['sum'], $sums['capture_attacker'][$colId], true);
        $defCaptureTriggered = is_array($sums['capture_defender'][$colId] ?? null)
            && in_array($defRoll['sum'], $sums['capture_defender'][$colId], true);

        // Execute mandatory retreat (or +10% extra loss per hex not retreated; major city stops retreat, SPI 15.82)
        $retreatedTo = null;
        $hexesNotRetreated = 0;
        if ($retreatHexes > 0) {
            $destInfo = $map->hex($targetHex);
            $inMajorCity = ($destInfo['settlement'] ?? null) === 'major-city' || ($destInfo['terrain'] ?? '') === 'major-city';
            if ($inMajorCity) {
                $retreatHexes = 0; // Defenders in major city may ignore retreat without penalty (SPI 15.82)
            } else {
                $retreatPath = $this->findRetreatPath($state, $map, $targetHex, $defSide, $attackers, $retreatHexes);
                $actualSteps = max(0, count($retreatPath) - 1);
                $hexesNotRetreated = max(0, $retreatHexes - $actualSteps);
                if ($actualSteps > 0) {
                    $retreatedTo = $retreatPath[count($retreatPath) - 1];
                }
                if ($hexesNotRetreated > 0) {
                    $defLossPct += ($hexesNotRetreated * 10);
                }
            }
        }

        // Calculate raw losses: attacker rounds UP, defender rounds DOWN (except overrun rounds UP, SPI 15.83)
        $attRawLost = $attLossPct > 0 ? (int) ceil($attRaw * ($attLossPct / 100.0)) : 0;
        $defRawLost = $defLossPct > 0
            ? ($isOverrun ? (int) ceil($defLossBaseRaw * ($defLossPct / 100.0)) : (int) floor($defLossBaseRaw * ($defLossPct / 100.0)))
            : 0;

        $attToeBefore = $this->totalToe($state, $attackers);
        $defToeBefore = $this->totalToe($state, $defenders);

        $attEliminated = [];
        $defEliminated = [];
        $attPointsLost = $this->applyRawCloseAssaultLosses($state, $attackers, $attRawLost, 'close_assault_offence', $isOverrun, $attEliminated);
        $defPointsLost = $this->applyRawCloseAssaultLosses($state, $defenders, $defRawLost, 'close_assault_defence', $isOverrun, $defEliminated);

        foreach ($defEliminated as $elim) {
            $events[] = $state->recordEvent(
                'combat',
                $attSide,
                "{$elim['name']} ({$elim['unit_id']}) eliminated in close assault at {$elim['hex']}.",
                'SPI 15.83',
                ['hex' => $elim['hex'], 'status' => 'active'],
                ['hex' => null, 'status' => 'eliminated'],
                'unit_eliminated',
                ['unit_id' => $elim['unit_id'], 'hex' => $elim['hex'], 'reason' => 'close_assault']
            );
        }
        foreach ($attEliminated as $elim) {
            $events[] = $state->recordEvent(
                'combat',
                $defSide,
                "{$elim['name']} ({$elim['unit_id']}) eliminated attacking {$targetHex}.",
                'SPI 15.83',
                ['hex' => $elim['hex'], 'status' => 'active'],
                ['hex' => null, 'status' => 'eliminated'],
                'unit_eliminated',
                ['unit_id' => $elim['unit_id'], 'hex' => $elim['hex'], 'reason' => 'close_assault']
            );
        }

        // Prisoners Captured Table (SPI 15.89, §28)
        $prisonersTable = $data->table('prisoners-captured', true);
        $defPrisonersTaken = 0;
        $attPrisonersTaken = 0;
        if ($defCaptureTriggered && $defPointsLost > 0) {
            $pRoll = isset($options['forced_prisoner_roll']) ? (int) $options['forced_prisoner_roll'] : $rng->d6();
            $pPct = $this->lookupPrisonerPercent($prisonersTable, $pRoll);
            $defPrisonersTaken = (int) ceil($defPointsLost * ($pPct / 100.0));
            $this->addPrisoners($state, $attSide, $targetHex, $defPrisonersTaken, 'assault-' . $targetHex);
        }
        if ($attCaptureTriggered && $attPointsLost > 0) {
            $pRoll = isset($options['forced_prisoner_roll']) ? (int) $options['forced_prisoner_roll'] : $rng->d6();
            $pPct = $this->lookupPrisonerPercent($prisonersTable, $pRoll);
            $attPrisonersTaken = (int) ceil($attPointsLost * ($pPct / 100.0));
            $this->addPrisoners($state, $defSide, $targetHex, $attPrisonersTaken, 'assault-att-' . $targetHex);
        }

        // 30% TOE loss -> 3 DP disorganisation (SPI 6.21, 15.87)
        if ($attToeBefore > 0 && ($attPointsLost / $attToeBefore) >= 0.30) {
            foreach (array_keys($attackers) as $aid) {
                $au = $state->unit($aid);
                if ($au !== null && ($au['status'] ?? '') !== 'eliminated') {
                    $au['cohesion'] = (int) ($au['cohesion'] ?? 0) - 3;
                    $state->setUnit($aid, $au);
                }
            }
        }
        if ($defToeBefore > 0 && ($defPointsLost / $defToeBefore) >= 0.30) {
            foreach (array_keys($defenders) as $did) {
                $du = $state->unit($did);
                if ($du !== null && ($du['status'] ?? '') !== 'eliminated') {
                    $du['cohesion'] = (int) ($du['cohesion'] ?? 0) - 3;
                    $state->setUnit($did, $du);
                }
            }
        }

        // Apply defender retreat move if hex vacated
        $defenderVacated = false;
        if ($retreatedTo !== null) {
            foreach (array_keys($defenders) as $did) {
                $du = $state->unit($did);
                if ($du !== null && !in_array($du['status'] ?? '', ['eliminated', 'surrendered'], true)) {
                    $du['hex'] = $retreatedTo;
                    $du['cpa_used'] = round((float) ($du['cpa_used'] ?? 0.0) + ($retreatHexes * 2.0), 2);
                    $state->setUnit($did, $du);
                }
            }
            $defenderVacated = true;
        } elseif ($state->unitsInHex($targetHex, $defSide, true) === []) {
            $defenderVacated = true;
        }

        // Engaged markers (SPI 15.81)
        if ($engaged && !$defenderVacated) {
            foreach (array_keys($attackers) as $aid) {
                $au = $state->unit($aid);
                if ($au !== null && ($au['status'] ?? '') === 'active') {
                    $au['engaged'] = true;
                    $state->setUnit($aid, $au);
                }
            }
            foreach (array_keys($defenders) as $did) {
                $du = $state->unit($did);
                if ($du !== null && ($du['status'] ?? '') === 'active') {
                    $du['engaged'] = true;
                    $state->setUnit($did, $du);
                }
            }
        }

        // Victory RP (+3 RP capped at +10) & Advance After Combat if defender vacated (SPI 6.24)
        $advanced = false;
        if ($defenderVacated) {
            $this->awardVictoryCohesion($state, $attackers);
            $advanced = $this->advanceIntoVacatedHex($state, $map, $data, $attackers, $targetHex, !empty($options['advance_after_combat']));
        }

        // Reveal units involved in close assault
        foreach (array_merge(array_keys($attackers), array_keys($defenders)) as $uid) {
            $u = $state->unit($uid);
            if ($u !== null) {
                $u['combat_revealed'] = true;
                $u['fought_this_stage'] = true;
                $state->setUnit($uid, $u);
            }
        }

        $state->syncRng($rng);
        $state->incrementCombats();
        FogOfWar::refreshSpotting($state, $map);

        $events[] = $state->recordEvent(
            'combat',
            $attSide,
            ($isProbe ? 'Probe' : 'Close Assault') . " at {$targetHex} (col {$colId}" . ($isOverrun ? ' OVERRUN' : '') . "): Att {$attLossPct}% (-{$attPointsLost} SP), Def {$defLossPct}% (-{$defPointsLost} SP)" . ($retreatHexes > 0 ? ", Retreat {$retreatHexes}" : '') . ($engaged ? ', ENGAGED' : '') . ".",
            'SPI 15.7, 15.8, E-005..E-008',
            ['att_toe' => $attToeBefore, 'def_toe' => $defToeBefore],
            [
                'column' => $colId,
                'final_diff' => $finalDiff,
                'overrun' => $isOverrun,
                'att_loss_pct' => $attLossPct,
                'def_loss_pct' => $defLossPct,
                'att_points_lost' => $attPointsLost,
                'def_points_lost' => $defPointsLost,
                'retreat_hexes' => $retreatHexes,
                'retreated_to' => $retreatedTo,
                'engaged' => $engaged,
                'def_prisoners' => $defPrisonersTaken,
                'att_prisoners' => $attPrisonersTaken,
                'advanced' => $advanced,
            ]
        );

        return [
            'ok' => true,
            'probe' => $isProbe,
            'basic_diff' => $basicDiff,
            'shifts' => [
                'terrain' => $terrainShift,
                'strength' => $strengthShift,
                'size' => $sizeShift,
                'morale' => $moraleShift,
            ],
            'final_diff' => $finalDiff,
            'column' => $colId,
            'overrun' => $isOverrun,
            'att_armor_penalty' => $attArmorPenalty,
            'def_armor_penalty' => $defArmorPenalty,
            'att_roll' => $attRoll,
            'def_roll' => $defRoll,
            'att_loss_pct' => $attLossPct,
            'def_loss_pct' => $defLossPct,
            'att_points_lost' => $attPointsLost,
            'def_points_lost' => $defPointsLost,
            'retreat_hexes' => $retreatHexes,
            'retreated_to' => $retreatedTo,
            'engaged' => $engaged,
            'def_prisoners' => $defPrisonersTaken,
            'att_prisoners' => $attPrisonersTaken,
            'defender_vacated' => $defenderVacated,
            'advanced' => $advanced,
            'events' => $events,
        ];
    }

    /**
     * Resolves a Reconnaissance Patrol (SPI §16, Errata E-010).
     *
     * @param list<array{unit_id: string, points: int}> $patrolSpecs
     * @param array<string, mixed> $options ['forced_survival_roll' => ?int, 'forced_recon_roll' => ?int, 'forced_obj_roll' => ?int]
     * @return array<string, mixed>
     */
    public function resolvePatrol(
        GameState $state,
        MapGraph $map,
        DataLoader $data,
        array $patrolSpecs,
        string $targetHex,
        array $options = []
    ): array {
        if ($patrolSpecs === []) {
            return ['ok' => false, 'error' => 'No patrol units provided.', 'events' => []];
        }

        // Validate weather (no patrol in rainstorm or sandstorm, SPI 16.17)
        $weather = $state->weather();
        $cond = (string) ($weather['condition'] ?? 'normal');
        $affected = $weather['affected_sheets'] ?? [];
        if (in_array($cond, ['sandstorm', 'rainstorm'], true) && in_array(substr($targetHex, 0, 1), $affected, true)) {
            return ['ok' => false, 'error' => "Cannot patrol into {$cond} hex {$targetHex} [SPI 16.17].", 'events' => []];
        }

        $totalPoints = 0;
        $pointsPerHex = [];
        $allRecce = true;
        $patrolSide = null;

        foreach ($patrolSpecs as $spec) {
            $uid = (string) ($spec['unit_id'] ?? '');
            $pts = (int) ($spec['points'] ?? 0);
            $u = $state->unit($uid);
            if ($u === null || $pts <= 0 || empty($u['hex'])) {
                return ['ok' => false, 'error' => "Invalid patrol spec for {$uid}.", 'events' => []];
            }
            if (!$this->isUnitPatrolEligible($u)) {
                return ['ok' => false, 'error' => "{$u['name']} is not eligible to patrol [SPI 16.11, E-010].", 'events' => []];
            }
            if ((int) ($u['cohesion'] ?? 0) <= -8) {
                return ['ok' => false, 'error' => "{$u['name']} at cohesion <= -8 cannot patrol [SPI 16.15].", 'events' => []];
            }
            if ($state->unitStrength($uid) < $pts) {
                return ['ok' => false, 'error' => "{$u['name']} lacks {$pts} TOE points to patrol.", 'events' => []];
            }
            $uHex = (string) $u['hex'];
            if ($map->distance($uHex, $targetHex) > 5) {
                return ['ok' => false, 'error' => "{$u['name']} is beyond 5-hex patrol range [SPI 16.22].", 'events' => []];
            }
            $patrolSide ??= (string) $u['side'];
            $pointsPerHex[$uHex] = ($pointsPerHex[$uHex] ?? 0) + $pts;
            if ($pointsPerHex[$uHex] > 2) {
                return ['ok' => false, 'error' => "At most 2 patrol points may leave hex {$uHex} [SPI 16.14].", 'events' => []];
            }
            $totalPoints += $pts;
            if (($u['unit_type'] ?? '') !== 'recce') {
                $allRecce = false;
            }
        }

        if ($totalPoints < 1 || $totalPoints > 3) {
            return ['ok' => false, 'error' => 'Total patrol points against one target hex must be 1..3 [SPI 16.14].', 'events' => []];
        }

        $targetSide = GameState::enemySide((string) $patrolSide);
        $targetUnits = $state->unitsInHex($targetHex, $targetSide, true);
        if ($targetUnits === []) {
            return ['ok' => false, 'error' => "No enemy units in {$targetHex} to patrol.", 'events' => []];
        }

        // Pay patrol supply cost: 1 ammo + 2 fuel per patrol point (SPI 16.16)
        foreach ($patrolSpecs as $spec) {
            $uid = (string) $spec['unit_id'];
            $pts = (int) $spec['points'];
            $u = $state->unit($uid);
            if ($u !== null) {
                $u['supplies']['ammo'] = max(0.0, (float) ($u['supplies']['ammo'] ?? 0.0) - $pts);
                $u['supplies']['fuel'] = max(0.0, (float) ($u['supplies']['fuel'] ?? 0.0) - ($pts * 2));
                $state->setUnit($uid, $u);
            }
        }

        $rng = $state->getRng();

        // Step 1: Patrol Survival Table (skipped if no combat units in target hex, SPI 16.31)
        $hasCombatDefenders = false;
        foreach ($targetUnits as $tu) {
            if ($state->isCombatUnit($tu) && !in_array($tu['unit_type'] ?? '', ['anti-aircraft', 'engineer'], true)) {
                $hasCombatDefenders = true;
                break;
            }
        }

        $patrolKilled = 0;
        $patrolCaptured = 0;
        $survivalRoll = null;

        if ($hasCombatDefenders) {
            $survTable = $data->table('patrol-survival', true);
            $rawDie = isset($options['forced_survival_roll']) ? (int) $options['forced_survival_roll'] : $rng->d6();
            $modDie = $allRecce ? max(0, $rawDie - 1) : $rawDie;
            $survivalRoll = $modDie;
            foreach (($survTable['rows'] ?? []) as $row) {
                if ($modDie >= (int) $row['die']['from'] && $modDie <= (int) $row['die']['to']) {
                    $patrolKilled = (int) $row['killed'];
                    $patrolCaptured = (int) $row['captured'];
                    break;
                }
            }
        }

        $patrolLosses = min($totalPoints, $patrolKilled + $patrolCaptured);
        $netPoints = $totalPoints - $patrolLosses;

        // Deduct patrol losses from first patrolling unit(s)
        $patrolEvents = [];
        $remLoss = $patrolLosses;
        foreach ($patrolSpecs as $spec) {
            if ($remLoss <= 0) {
                break;
            }
            $uid = (string) $spec['unit_id'];
            $u = $state->unit($uid);
            if ($u !== null) {
                $uHex = (string) ($u['hex'] ?? '');
                $take = min($remLoss, (int) $spec['points'], $state->unitStrength($uid));
                $u = $this->applyToeLoss($u, $take);
                if (($u['strength_points'] ?? 0) <= 0 && !in_array($u['unit_type'] ?? '', ['hq', 'commander'], true)) {
                    $u['status'] = 'eliminated';
                    $u['hex'] = null;
                    $patrolEvents[] = $state->recordEvent(
                        'combat',
                        $targetSide,
                        "{$u['name']} ({$uid}) eliminated on patrol against {$targetHex}.",
                        'SPI 16.31',
                        ['hex' => $uHex, 'status' => 'active'],
                        ['hex' => null, 'status' => 'eliminated'],
                        'unit_eliminated',
                        ['unit_id' => $uid, 'hex' => $uHex, 'reason' => 'patrol']
                    );
                }
                $state->setUnit($uid, $u);
                $remLoss -= $take;
            }
        }
        if ($patrolCaptured > 0) {
            $this->addPrisoners($state, $targetSide, $targetHex, min($totalPoints, $patrolCaptured), 'patrol-captured');
        }

        // Step 2: Reconnaissance Table (only if patrol survived, SPI 16.31)
        $reconRoll = null;
        $revealedIds = [];
        if ($netPoints > 0) {
            $reconTable = $data->table('patrol-reconnaissance', true);
            $reconRoll = isset($options['forced_recon_roll']) ? (int) $options['forced_recon_roll'] : $rng->d6();
            $revealCount = 0;
            foreach (($reconTable['rows'] ?? []) as $row) {
                if ((int) ($row['die'] ?? 0) === $reconRoll) {
                    $val = $row['units_revealed'][(string) $netPoints] ?? 0;
                    $revealCount = ($val === 'all') ? count($targetUnits) : (int) $val;
                    break;
                }
            }

            // Reveal up to $revealCount units, preferring combat battalions over HQ/AA (SPI 16.53)
            $candidates = array_keys($targetUnits);
            usort($candidates, static function (string $a, string $b) use ($targetUnits): int {
                $aLow = in_array($targetUnits[$a]['unit_type'] ?? '', ['hq', 'anti-aircraft'], true) ? 1 : 0;
                $bLow = in_array($targetUnits[$b]['unit_type'] ?? '', ['hq', 'anti-aircraft'], true) ? 1 : 0;
                return $aLow <=> $bLow;
            });

            foreach (array_slice($candidates, 0, $revealCount) as $rId) {
                $tu = $state->unit($rId);
                if ($tu !== null) {
                    $tu['spotted_by'][(string) $patrolSide] = true;
                    $tu['patrol_revealed'] = true;
                    $tu['reported_strength'] = $state->unitStrength($rId);
                    $state->setUnit($rId, $tu);
                    $revealedIds[] = $rId;
                }
            }
        }

        // Step 3: Objective Loss Table (always rolled regardless of patrol survival, SPI 16.32)
        $objTable = $data->table('objective-loss', true);
        $objRoll = isset($options['forced_obj_roll']) ? (int) $options['forced_obj_roll'] : $rng->d6();
        $objKilled = 0;
        $objCaptured = 0;
        foreach (($objTable['rows'] ?? []) as $row) {
            if ($objRoll >= (int) $row['die']['from'] && $objRoll <= (int) $row['die']['to']) {
                $objKilled = (int) $row['killed'];
                $objCaptured = (int) $row['captured'];
                break;
            }
        }
        // If patrol was wiped out, captured counts as killed (SPI 16.32)
        if ($netPoints <= 0 && $objCaptured > 0) {
            $objKilled += $objCaptured;
            $objCaptured = 0;
        }
        if (($objKilled + $objCaptured) > 0) {
            $victimId = (string) array_key_first($targetUnits);
            $victim = $state->unit($victimId);
            if ($victim !== null) {
                $vHex = (string) ($victim['hex'] ?? $targetHex);
                $victim = $this->applyToeLoss($victim, $objKilled + $objCaptured);
                if (($victim['strength_points'] ?? 0) <= 0 && !in_array($victim['unit_type'] ?? '', ['hq', 'commander'], true)) {
                    $victim['status'] = 'eliminated';
                    $victim['hex'] = null;
                    $patrolEvents[] = $state->recordEvent(
                        'combat',
                        (string) $patrolSide,
                        "{$victim['name']} ({$victimId}) eliminated by patrol raid at {$vHex}.",
                        'SPI 16.32',
                        ['hex' => $vHex, 'status' => 'active'],
                        ['hex' => null, 'status' => 'eliminated'],
                        'unit_eliminated',
                        ['unit_id' => $victimId, 'hex' => $vHex, 'reason' => 'patrol_objective']
                    );
                }
                $state->setUnit($victimId, $victim);
                if ($objCaptured > 0) {
                    $this->addPrisoners($state, (string) $patrolSide, $targetHex, $objCaptured, 'patrol-obj-' . $victimId);
                }
            }
        }

        $state->syncRng($rng);

        $ev = $state->recordEvent(
            'combat',
            (string) $patrolSide,
            "Patrol ({$totalPoints} pts" . ($allRecce ? ', all-recce' : '') . ") against {$targetHex}: {$netPoints} survived, revealed " . count($revealedIds) . " unit(s), objective lost " . ($objKilled + $objCaptured) . " SP.",
            'SPI 16.3, 16.6-16.8, E-010',
            null,
            [
                'target_hex' => $targetHex,
                'net_points' => $netPoints,
                'revealed' => $revealedIds,
                'patrol_losses' => $patrolLosses,
                'objective_losses' => $objKilled + $objCaptured,
            ]
        );

        return [
            'ok' => true,
            'total_points' => $totalPoints,
            'net_points' => $netPoints,
            'all_recce' => $allRecce,
            'survival_roll' => $survivalRoll,
            'patrol_killed' => $patrolKilled,
            'patrol_captured' => $patrolCaptured,
            'recon_roll' => $reconRoll,
            'revealed_units' => $revealedIds,
            'objective_roll' => $objRoll,
            'objective_killed' => $objKilled,
            'objective_captured' => $objCaptured,
            'events' => array_merge([$ev], $patrolEvents),
        ];
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $unit
     */
    public function isUnitPatrolEligible(array $unit): bool
    {
        $type = (string) ($unit['unit_type'] ?? '');
        if ($type === 'recce') {
            return true;
        }
        // Motorised & mechanised infantry (E-010)
        if ($type === 'infantry' && (!empty($unit['motorized']) || !empty($unit['ratings']['halftrack']))) {
            return true;
        }
        // Light tanks: CV/33, L/6, Mk VI Light, Stuart, Pz I (SPI 16.11 + Errata E-010)
        if ($type === 'tank') {
            foreach (($unit['toe'] ?? []) as $t) {
                $w = strtolower((string) ($t['weapon'] ?? ''));
                if (str_contains($w, 'cv/33') || str_contains($w, 'l6') || str_contains($w, 'l/6')
                    || str_contains($w, 'mk vi') || str_contains($w, 'mark vi')
                    || str_contains($w, 'stuart') || str_contains($w, 'm3')
                    || str_contains($w, 'pz i') || str_contains($w, 'panzer i') || str_contains($w, 'light')) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * @param string[] $features
     */
    private function isAntiArmourProhibitedByHexside(array $features, ?string $upHex, string $targetHex): bool
    {
        $hasRoad = in_array('road', $features, true);
        $hasTrack = in_array('track', $features, true);
        if (in_array('escarpment', $features, true)) {
            if ($upHex === $targetHex) {
                return true; // Up escarpment unconditionally prohibited (SPI 14.34)
            }
            if (!$hasTrack && !$hasRoad) {
                return true; // Down escarpment without track prohibited
            }
        }
        if (in_array('ridge', $features, true) && !$hasRoad && !$hasTrack) {
            return true;
        }
        if (in_array('slope', $features, true) && $upHex !== $targetHex && !$hasRoad && !$hasTrack) {
            return true; // Down slope without road/track prohibited
        }
        return false;
    }

    /**
     * @param string[] $features
     */
    private function hexsideAntiArmourShift(array $features, ?string $upHex, string $targetHex): int
    {
        $shift = 0;
        if (in_array('ridge', $features, true)) {
            $shift = min($shift, -2);
        }
        if (in_array('escarpment', $features, true) && $upHex !== $targetHex) {
            $shift = min($shift, -2);
        }
        if (in_array('slope', $features, true)) {
            $shift = min($shift, -1);
        }
        return $shift;
    }

    /**
     * @param array<string, mixed> $tec
     */
    private function bestBarrageShift(GameState $state, MapGraph $map, array $tec, string $hexId): int
    {
        $hexInfo = $map->hex($hexId);
        $terrain = (string) ($hexInfo['terrain'] ?? 'clear');
        $best = 0;

        foreach (($tec['rows'] ?? []) as $row) {
            if (($row['kind'] ?? '') === 'hex' && ($row['terrain'] ?? '') === $terrain && is_array($row['shifts'] ?? null)) {
                $best = min($best, (int) ($row['shifts']['barrage'] ?? 0));
            }
        }

        $fortLevel = $this->fortificationLevel($state, $map, $hexId);
        if ($fortLevel > 0) {
            $fShift = $fortLevel >= 2 ? -2 : -1;
            $best = min($best, $fShift);
        }

        return $best;
    }

    /**
     * @param array<string, mixed> $tec
     */
    private function bestAntiArmourInHexShift(GameState $state, MapGraph $map, array $tec, string $hexId): int
    {
        $hexInfo = $map->hex($hexId);
        $terrain = (string) ($hexInfo['terrain'] ?? 'clear');
        $best = 0;

        foreach (($tec['rows'] ?? []) as $row) {
            if (($row['kind'] ?? '') === 'hex' && ($row['terrain'] ?? '') === $terrain && is_array($row['shifts'] ?? null)) {
                $best = min($best, (int) ($row['shifts']['anti_armour'] ?? 0));
            }
        }
        $fortLevel = $this->fortificationLevel($state, $map, $hexId);
        if ($fortLevel > 0) {
            $best = min($best, $fortLevel >= 2 ? -2 : -1);
        }
        return $best;
    }

    /**
     * Cumulative terrain, hexside, fortification, minefield, and engineer close-assault shifts (SPI 15.3, 23.24, 26.25).
     *
     * @param array<string, mixed> $tec
     * @param array<string, array<string, mixed>> $attackers
     */
    private function closeAssaultTerrainShift(GameState $state, MapGraph $map, array $tec, array $attackers, string $targetHex): int
    {
        $hexInfo = $map->hex($targetHex);
        $terrain = (string) ($hexInfo['terrain'] ?? 'clear');
        $shift = 0;

        foreach (($tec['rows'] ?? []) as $row) {
            if (($row['kind'] ?? '') === 'hex' && ($row['terrain'] ?? '') === $terrain && is_array($row['shifts'] ?? null)) {
                $shift += (int) ($row['shifts']['close_assault'] ?? 0);
            }
        }

        // Fortification shift
        $fortLevel = $this->fortificationLevel($state, $map, $targetHex);
        if ($fortLevel > 0) {
            $shift += match ($fortLevel) {
                1 => -2,
                2 => -3,
                default => -4,
            };
            // Unpinned engineer battalion / E-HQ attacking non-city fort gives +1 column (SPI 23.24)
            $isMajorCity = ($hexInfo['settlement'] ?? null) === 'major-city' || $terrain === 'major-city';
            if (!$isMajorCity) {
                foreach ($attackers as $au) {
                    $aHex = (string) ($au['hex'] ?? '');
                    if ($aHex !== '' && $state->hasEngineerInHex($aHex, (string) $au['side'], true)) {
                        $shift += 1;
                        break;
                    }
                }
            }
        }

        // Minefield shift (SPI 26.25): defender in friendly minefield or attacker in enemy minefield -> -1
        $markers = $state->markers();
        $firstAtt = reset($attackers);
        $attSide = (string) ($firstAtt['side'] ?? 'axis');
        $mineShift = 0;
        if (isset($markers['minefields'][$targetHex]) && ($markers['minefields'][$targetHex]['side'] ?? '') !== $attSide && empty($markers['minefields'][$targetHex]['dummy'])) {
            $mineShift = -1;
        } else {
            foreach ($attackers as $au) {
                $aHex = (string) ($au['hex'] ?? '');
                if (isset($markers['minefields'][$aHex]) && ($markers['minefields'][$aHex]['side'] ?? '') !== $attSide && empty($markers['minefields'][$aHex]['dummy'])) {
                    $mineShift = -1;
                    break;
                }
            }
        }
        $shift += $mineShift;

        // Hexside shifts across attacking hexes (SPI 15.32-15.34)
        $worstNegHexside = 0;
        $bestPosHexside = 0;
        foreach ($attackers as $au) {
            $aHex = (string) ($au['hex'] ?? '');
            if ($aHex === '') {
                continue;
            }
            $edge = $map->hexsideFeatures($aHex, $targetHex);
            $feats = $edge['features'] ?? [];
            $upHex = $edge['up'] ?? null;

            foreach ($feats as $f) {
                $val = match ($f) {
                    'ridge' => -2,
                    'wadi' => -1,
                    'minor-river' => -2,
                    'major-river' => -6,
                    'slope' => ($upHex === $targetHex) ? -2 : 1,
                    'escarpment' => ($upHex === $targetHex) ? -3 : 1,
                    default => 0,
                };
                if ($val < $worstNegHexside) {
                    $worstNegHexside = $val;
                }
                if ($val > $bestPosHexside) {
                    $bestPosHexside = $val;
                }
            }
        }

        return $shift + $worstNegHexside + $bestPosHexside;
    }

    private function fortificationLevel(GameState $state, MapGraph $map, string $hexId): int
    {
        $markers = $state->markers();
        if (isset($markers['fortifications'][$hexId]['level'])) {
            return (int) $markers['fortifications'][$hexId]['level'];
        }
        if ($this->isLevel3City($state, $map, $hexId)) {
            return 3;
        }
        $hexInfo = $map->hex($hexId);
        if (($hexInfo['settlement'] ?? null) === 'major-city' || ($hexInfo['terrain'] ?? '') === 'major-city') {
            return 2;
        }
        return 0;
    }

    private function isLevel3City(GameState $state, MapGraph $map, string $hexId): bool
    {
        // Alexandria (E3613, E3714) & Cairo (E1730, E1829, E1830, E1930, E1931) are level 3 (Errata E-031, SPI 25.11)
        return in_array($hexId, ['E3613', 'E3714', 'E1730', 'E1829', 'E1830', 'E1930', 'E1931'], true);
    }

    /**
     * @param list<array<string, mixed>> $columns
     */
    private function findColumnIndexByValue(array $columns, int $value): int
    {
        foreach ($columns as $idx => $col) {
            $min = $col['min'] === null ? PHP_INT_MIN : (int) $col['min'];
            $max = $col['max'] === null ? PHP_INT_MAX : (int) $col['max'];
            if ($value >= $min && $value <= $max) {
                return $idx;
            }
        }
        return count($columns) - 1;
    }

    /**
     * @param array<string, mixed> $table
     */
    private function lookupBarrageResult(array $table, string $class, string $colId, int $roll): string
    {
        foreach (($table['rows'] ?? []) as $row) {
            if (($row['class'] ?? '') !== $class || ($row['column'] ?? '') !== $colId) {
                continue;
            }
            if ($roll >= (int) $row['dice']['from'] && $roll <= (int) $row['dice']['to']) {
                return (string) $row['result'];
            }
        }
        return 'no-effect';
    }

    /**
     * Looks up damage on anti-armour-results.json.
     *
     * @param array<string, mixed> $table
     */
    private function lookupAntiArmourDamage(array $table, int $d66, int $colValue, bool $isPhasing): int
    {
        $rows = $table['rows'] ?? [];
        // Map d66 to row index: tens 1..6 (0..5), units 1-2 -> 0, 3-4 -> 1, 5-6 -> 2
        $d1 = intdiv($d66, 10);
        $d2 = $d66 % 10;
        $rowIdx = (($d1 - 1) * 3) + intdiv($d2 - 1, 2);
        if ($isPhasing) {
            // Phasing player reads ONE row lower; 11/12 stays at 0 (SPI 14.6)
            $rowIdx = max(0, $rowIdx - 1);
        }
        $rowIdx = max(0, min(count($rows) - 1, $rowIdx));
        $colKey = $colValue >= 16 ? '16+' : (string) max(0, $colValue);

        $val = $rows[$rowIdx]['damage'][$colKey] ?? null;
        return $val === null ? 0 : (int) $val;
    }

    /**
     * Applies anti-armour damage points to armoured units using armour protection rating,
     * respecting Errata E-003 (SP guns), Errata E-004 & R-177 (halftracks cap=2 & doubled APR if sole target),
     * and creating destroyed-tank markers (SPI 14.45).
     *
     * @param array<string, array<string, mixed>> $units
     * @return array{points_lost: int, destroyed_tank_markers: string[], halftracks_lost: int}
     */
    private function applyAntiArmourDamageToUnits(GameState $state, array $units, int $damage, ?string $markerHex): array
    {
        if ($damage <= 0 || $units === []) {
            return ['points_lost' => 0, 'destroyed_tank_markers' => [], 'halftracks_lost' => 0];
        }

        // Identify eligible armoured targets (back SP guns untouched per E-003; unmounted halftracks untouched per R-177)
        $targets = [];
        $hasNonHalftrackArmor = false;
        foreach ($units as $uid => $u) {
            $apr = (int) ($u['ratings']['armour_protection'] ?? 0);
            if ($apr <= 0) {
                continue;
            }
            if (($u['unit_type'] ?? '') === 'artillery' && ($u['gun_position'] ?? 'forward') === 'back') {
                continue; // Errata E-003: back SP gun untouched
            }
            $isHalftrack = !empty($u['ratings']['halftrack']);
            if ($isHalftrack) {
                $trucks = $u['trucks_assigned'] ?? ['light' => 0, 'medium' => 0, 'heavy' => 0];
                $tTotal = (int) (($trucks['light'] ?? 0) + ($trucks['medium'] ?? 0) + ($trucks['heavy'] ?? 0));
                if (empty($u['motorized']) && $tTotal === 0) {
                    continue; // On foot: no armour protection (R-177)
                }
            } else {
                $hasNonHalftrackArmor = true;
            }
            if ($state->unitStrength($uid) > 0) {
                $targets[$uid] = ['unit' => $u, 'apr' => $apr, 'halftrack' => $isHalftrack];
            }
        }

        if ($targets === []) {
            return ['points_lost' => 0, 'destroyed_tank_markers' => [], 'halftracks_lost' => 0];
        }

        // If only halftracks are present, their APR is doubled (SPI 14.48, R-177)
        if (!$hasNonHalftrackArmor) {
            foreach ($targets as $uid => $info) {
                $targets[$uid]['apr'] = $info['apr'] * 2;
            }
        }

        // Sort lowest APR first to absorb efficiently
        uasort($targets, static fn (array $a, array $b): int => $a['apr'] <=> $b['apr']);

        $remainingDamage = $damage;
        $pointsLost = 0;
        $halftracksLost = 0;
        $dtMarkers = [];
        $eliminated = [];
        $markers = $state->markers();

        foreach ($targets as $uid => $info) {
            if ($remainingDamage <= 0) {
                break;
            }
            $u = $state->unit($uid);
            if ($u === null) {
                continue;
            }
            $apr = max(1, (int) $info['apr']);
            $sp = $state->unitStrength($uid);
            $ptsNeeded = (int) ceil($remainingDamage / $apr);
            $take = min($sp, $ptsNeeded);

            if ($info['halftrack']) {
                // Errata E-004: max 2 halftrack points lost per segment
                $capLeft = max(0, 2 - $halftracksLost);
                $take = min($take, $capLeft);
                $halftracksLost += $take;
            }

            if ($take <= 0) {
                continue;
            }

            $weaponName = (string) ($u['toe'][0]['weapon'] ?? $u['unit_type']);
            $uHex = $markerHex ?? (string) ($u['hex'] ?? '');
            $u = $this->applyToeLoss($u, $take);
            if ($info['halftrack']) {
                $u = $this->applyTruckLoss($u, $take);
            }
            if ($u['strength_points'] <= 0 && !in_array($u['unit_type'] ?? '', ['hq', 'commander'], true)) {
                $u['status'] = 'eliminated';
                $u['hex'] = null;
                $eliminated[] = ['unit_id' => $uid, 'name' => (string) ($u['name'] ?? $uid), 'hex' => $uHex];
            }
            $state->setUnit($uid, $u);

            // Destroyed tanks leave destroyed-tank markers (SPI 14.45)
            if (($u['unit_type'] ?? '') === 'tank' && $uHex !== '') {
                $mId = 'dt-' . $uid . '-' . $state->turn() . '-' . $state->opstage() . '-' . $pointsLost;
                $markers['broken_vehicles'][$mId] = [
                    'id' => $mId,
                    'hex' => $uHex,
                    'side' => (string) $u['side'],
                    'nation' => (string) $u['nation'],
                    'unit_type' => 'tank',
                    'weapon' => $weaponName,
                    'points' => $take,
                    'destroyed' => true,
                    'towed_this_stage' => false,
                ];
                $dtMarkers[] = $mId;
            }

            $pointsLost += $take;
            $remainingDamage -= ($take * $apr);
        }

        if ($dtMarkers !== []) {
            $state->setMarkers($markers);
        }

        return [
            'points_lost' => $pointsLost,
            'destroyed_tank_markers' => $dtMarkers,
            'halftracks_lost' => $halftracksLost,
            'eliminated' => $eliminated,
        ];
    }

    /**
     * Computes formation size shift via assault-size-shifts.json (SPI 15.53, Errata E-006).
     *
     * @param array<string, mixed> $sizeTable
     * @param array<string, array<string, mixed>> $attackers
     * @param array<string, array<string, mixed>> $defenders
     */
    private function computeSizeShift(
        GameState $state,
        array $sizeTable,
        array $attackers,
        array $defenders,
        string $targetHex,
        MapGraph $map
    ): int {
        $attSize = $this->largestUnitSizeKey($state, $attackers, $map);
        $defSize = $this->largestUnitSizeKey($state, $defenders, $map);
        if ($attSize === $defSize) {
            return 0;
        }

        $rank = ['company' => 1, 'battalion' => 2, 'brigade-2' => 3, 'brigade-3' => 4, 'division' => 5];
        $attRank = $rank[$attSize] ?? 2;
        $defRank = $rank[$defSize] ?? 2;
        if ($attRank === $defRank) {
            return 0;
        }

        $attLarger = $attRank > $defRank;
        $larger = $attLarger ? $attSize : $defSize;
        $smaller = $attLarger ? $defSize : $attSize;

        $shift = 0;
        foreach (($sizeTable['rows'] ?? []) as $row) {
            $rLarge = (string) ($row['larger'] ?? '');
            $rSmall = (string) ($row['smaller'] ?? '');
            $largeMatch = ($rLarge === $larger) || ($rLarge === 'brigade' && str_starts_with($larger, 'brigade'));
            $smallMatch = ($rSmall === $smaller) || ($rSmall === 'brigade' && str_starts_with($smaller, 'brigade'));
            if ($largeMatch && $smallMatch) {
                $shift = (int) ($row['shift'] ?? 0);
                break;
            }
        }

        return $attLarger ? $shift : -$shift;
    }

    /**
     * @param array<string, array<string, mixed>> $units
     */
    private function largestUnitSizeKey(GameState $state, array $units, MapGraph $map): string
    {
        $maxSp = 0.0;
        foreach ($units as $u) {
            $sp = $state->unitStackingPoints($u, $u['hex'] ?? null, $map);
            if ($sp > $maxSp) {
                $maxSp = $sp;
            }
        }
        if ($maxSp >= 5.0) {
            return 'division';
        }
        if ($maxSp >= 3.0) {
            return 'brigade-3';
        }
        if ($maxSp >= 2.0) {
            return 'brigade-2';
        }
        if ($maxSp >= 1.0) {
            return 'battalion';
        }
        return 'company';
    }

    /**
     * Resolves a side's Morale Modification Table check (SPI 17.2, R-024, Rommel +1).
     *
     * @param array<string, mixed> $moraleTable
     * @param array<string, array<string, mixed>> $units
     * @return array{roll: int, modifier: int, adjusted: int, surrender: bool}
     */
    private function resolveMoraleCheck(
        GameState $state,
        array $moraleTable,
        string $side,
        int $basicMorale,
        int $cohesion,
        int $roll,
        int $ownRaw,
        int $enemyRaw,
        array $units
    ): array {
        $clampedCoh = max(-17, min(8, $cohesion));
        $matchedMod = '0';

        // Ruling R-024: cohesion -4 reading 56 -> -2
        if ($clampedCoh === -4 && $roll === 56) {
            $matchedMod = '-2';
        } else {
            foreach (($moraleTable['rows'] ?? []) as $row) {
                if ((int) ($row['level'] ?? 0) !== $clampedCoh) {
                    continue;
                }
                foreach (($row['modifier'] ?? []) as $modKey => $range) {
                    if ($range === null) {
                        continue;
                    }
                    if ($roll >= (int) $range['from'] && $roll <= (int) $range['to']) {
                        $matchedMod = (string) $modKey;
                        break 2;
                    }
                }
            }
        }

        $surrender = ($matchedMod === 'surrender');
        $modVal = $surrender ? -4 : (int) $matchedMod;

        // SPI 17.26: Basic morale +1 or better ignores Surrender (treats as -4) UNLESS cohesion <= -11 or 3:1 enemy odds
        if ($surrender && $basicMorale >= 1 && $cohesion > -11 && !($ownRaw > 0 && $enemyRaw >= ($ownRaw * 3))) {
            $surrender = false;
            $modVal = -4;
        }

        $adjusted = max(-3, min(3, $basicMorale + $modVal));

        // Rommel +1 adjusted morale bonus (may exceed +3, SPI 17.28)
        if ($side === 'axis') {
            $rommel = $state->findRommel();
            if ($rommel !== null && !empty($rommel['hex']) && ($rommel['status'] ?? 'active') === 'active') {
                foreach ($units as $u) {
                    if (($u['hex'] ?? '') === $rommel['hex']) {
                        $adjusted += 1;
                        break;
                    }
                }
            }
        }

        return [
            'roll' => $roll,
            'modifier' => $modVal,
            'adjusted' => $adjusted,
            'surrender' => $surrender,
        ];
    }

    /**
     * @param array<string, mixed> $crt
     * @return array<string, mixed>
     */
    private function resolveCloseAssaultColumn(array $crt, int $diff): array
    {
        $cols = $crt['columns'] ?? [];
        foreach ($cols as $col) {
            $min = $col['min'] === null ? PHP_INT_MIN : (int) $col['min'];
            $max = $col['max'] === null ? PHP_INT_MAX : (int) $col['max'];
            if ($diff >= $min && $diff <= $max) {
                return $col;
            }
        }
        return $diff < 0 ? $cols[0] : $cols[count($cols) - 1];
    }

    /**
     * Looks up percentage loss on close-assault-results.json (includes R-023 gap fix for defender +2 readings 34-36 = 5%).
     *
     * @param array<string, mixed> $crt
     */
    private function lookupCloseAssaultPercent(array $crt, string $half, string $colId, int $d66): int
    {
        // Ruling R-023: defender +2 column readings 34, 35, 36 inflict 5%
        if ($half === 'defender' && $colId === '+2' && $d66 >= 34 && $d66 <= 36) {
            return 5;
        }

        $rows = $crt['losses'][$half] ?? [];
        foreach ($rows as $pctKey => $cols) {
            $range = $cols[$colId] ?? null;
            if ($range === null) {
                continue;
            }
            if ($d66 >= (int) $range['from'] && $d66 <= (int) $range['to']) {
                return (int) $pctKey;
            }
        }
        return 0;
    }

    /**
     * @param array<string, mixed> $table
     */
    private function lookupPrisonerPercent(array $table, int $die): int
    {
        foreach (($table['rows'] ?? []) as $row) {
            if ($die >= (int) $row['die']['from'] && $die <= (int) $row['die']['to']) {
                return (int) $row['percent'];
            }
        }
        return 25;
    }

    /**
     * Applies raw close-assault losses to TOE points + forward gun vulnerability losses (SPI 15.83-15.84).
     *
     * @param array<string, array<string, mixed>> $units
     * @param list<array{unit_id: string, name: string, hex: string}> $eliminatedOut
     */
    private function applyRawCloseAssaultLosses(
        GameState $state,
        array $units,
        int $rawLost,
        string $ratingKey,
        bool $isOverrun,
        array &$eliminatedOut = []
    ): int {
        if ($rawLost <= 0 || $units === []) {
            return 0;
        }

        $remRaw = $rawLost;
        $totalPointsLost = 0;

        foreach (array_keys($units) as $uid) {
            if ($remRaw <= 0) {
                break;
            }
            $u = $state->unit($uid);
            if ($u === null || $state->unitStrength($uid) <= 0) {
                continue;
            }
            // Back guns untouched unless overrun (SPI 12.14, 15.84)
            if (($u['unit_class'] ?? '') === 'gun' && ($u['gun_position'] ?? 'back') === 'back' && !$isOverrun) {
                continue;
            }

            $uHex = (string) ($u['hex'] ?? '');
            $rating = max(1, (int) ($u['ratings'][$ratingKey] ?? 1));
            $sp = $state->unitStrength($uid);
            $pts = min($sp, (int) ceil($remRaw / $rating));
            $u = $this->applyToeLoss($u, $pts);
            if ($u['strength_points'] <= 0 && !in_array($u['unit_type'] ?? '', ['hq', 'commander'], true)) {
                $u['status'] = 'eliminated';
                $u['hex'] = null;
                $eliminatedOut[] = ['unit_id' => $uid, 'name' => (string) ($u['name'] ?? $uid), 'hex' => $uHex];
            }
            $state->setUnit($uid, $u);
            $totalPointsLost += $pts;
            $remRaw -= ($pts * $rating);
        }

        // Forward gun vulnerability loss: absorb ceil(rawLost / 2), min 1 (SPI 15.84)
        $vulnNeed = max(1, (int) ceil($rawLost / 2));
        foreach (array_keys($units) as $uid) {
            if ($vulnNeed <= 0) {
                break;
            }
            $u = $state->unit($uid);
            if ($u === null || ($u['unit_class'] ?? '') !== 'gun' || ($u['unit_type'] ?? '') === 'anti-aircraft') {
                continue;
            }
            if (($u['gun_position'] ?? 'back') !== 'forward' && !$isOverrun) {
                continue;
            }
            $vuln = max(1, (int) ($u['ratings']['vulnerability'] ?? 2));
            if ($ratingKey === 'close_assault_offence') {
                $vuln = (int) ceil($vuln / 2); // Forward gun in offensive assault has vuln halved rounded up (SPI 12.18)
            }
            $sp = $state->unitStrength($uid);
            if ($sp <= 0) {
                continue;
            }
            $uHex = (string) ($u['hex'] ?? '');
            $pts = min($sp, (int) ceil($vulnNeed / $vuln));
            $u = $this->applyToeLoss($u, $pts);
            if ($u['strength_points'] <= 0 && !in_array($u['unit_type'] ?? '', ['hq', 'commander'], true)) {
                $u['status'] = 'eliminated';
                $u['hex'] = null;
                $eliminatedOut[] = ['unit_id' => $uid, 'name' => (string) ($u['name'] ?? $uid), 'hex' => $uHex];
            }
            $state->setUnit($uid, $u);
            $totalPointsLost += $pts;
            $vulnNeed -= ($pts * $vuln);
        }

        return $totalPointsLost;
    }

    /**
     * Finds a valid retreat path of up to `$steps` hexes moving away from attackers and avoiding enemy ZOC.
     *
     * @param array<string, array<string, mixed>> $attackers
     * @return string[]
     */
    private function findRetreatPath(
        GameState $state,
        MapGraph $map,
        string $startHex,
        string $defSide,
        array $attackers,
        int $steps
    ): array {
        $attHexes = [];
        foreach ($attackers as $au) {
            if (!empty($au['hex'])) {
                $attHexes[] = (string) $au['hex'];
            }
        }

        $path = [$startHex];
        $curr = $startHex;
        $visited = [$startHex => true];

        for ($s = 0; $s < $steps; $s++) {
            $bestHex = null;
            $bestDist = -1;
            foreach ($map->neighbors($curr) as $nb) {
                $nHex = (string) ($nb['hex'] ?? '');
                if ($nHex === '' || isset($visited[$nHex])) {
                    continue;
                }
                $info = $map->hex($nHex);
                if ($info === null || in_array($info['terrain'] ?? '', ['sea', 'all-sea', 'lake', 'swamp', 'impassable'], true)) {
                    continue;
                }
                if ($state->enemyUnitsInHex($nHex, $defSide) !== []) {
                    continue;
                }
                if ($state->isInEnemyZoc($map, $nHex, $defSide, false)) {
                    continue;
                }
                $minDistToAtt = 999;
                foreach ($attHexes as $ah) {
                    $minDistToAtt = min($minDistToAtt, $map->distance($ah, $nHex));
                }
                if ($minDistToAtt > $bestDist) {
                    $bestDist = $minDistToAtt;
                    $bestHex = $nHex;
                }
            }
            if ($bestHex === null) {
                break;
            }
            $path[] = $bestHex;
            $visited[$bestHex] = true;
            $curr = $bestHex;
            // Stopping in a major city satisfies remaining retreat (SPI 15.82)
            $cInfo = $map->hex($curr);
            if (($cInfo['settlement'] ?? null) === 'major-city' || ($cInfo['terrain'] ?? '') === 'major-city') {
                break;
            }
        }

        return $path;
    }

    /**
     * Largest-unit rule for side cohesion level (SPI 6.27-6.29).
     *
     * @param array<string, array<string, mixed>> $units
     */
    private function sideCohesionLevel(GameState $state, array $units, ?string $hexId, MapGraph $map): int
    {
        $maxSp = -1.0;
        $largest = [];
        foreach ($units as $u) {
            $sp = $state->unitStackingPoints($u, $hexId ?? ($u['hex'] ?? null), $map);
            if ($sp > $maxSp) {
                $maxSp = $sp;
                $largest = [(int) ($u['cohesion'] ?? 0)];
            } elseif (abs($sp - $maxSp) < 1e-6) {
                $largest[] = (int) ($u['cohesion'] ?? 0);
            }
        }
        return $largest === [] ? 0 : (int) round(array_sum($largest) / count($largest));
    }

    /**
     * Largest-unit rule for side basic morale (SPI 17.27).
     *
     * @param array<string, array<string, mixed>> $units
     */
    private function sideBasicMorale(GameState $state, array $units, MapGraph $map): int
    {
        $maxSp = -1.0;
        $largest = [];
        foreach ($units as $u) {
            $sp = $state->unitStackingPoints($u, $u['hex'] ?? null, $map);
            if ($sp > $maxSp) {
                $maxSp = $sp;
                $largest = [(int) ($u['basic_morale'] ?? 0)];
            } elseif (abs($sp - $maxSp) < 1e-6) {
                $largest[] = (int) ($u['basic_morale'] ?? 0);
            }
        }
        return $largest === [] ? 0 : (int) round(array_sum($largest) / count($largest));
    }

    /**
     * @param array<string, array<string, mixed>> $units
     */
    private function surrenderUnits(GameState $state, array $units, string $captorSide, string $hex): int
    {
        $prisoners = 0;
        foreach (array_keys($units) as $uid) {
            $u = $state->unit($uid);
            if ($u === null) {
                continue;
            }
            $sp = $state->unitStrength($uid);
            if (($u['unit_class'] ?? 'infantry') === 'infantry') {
                $prisoners += $sp;
            }
            $u['status'] = 'surrendered';
            $u['hex'] = null;
            $state->setUnit($uid, $u);
        }
        if ($prisoners > 0) {
            $this->addPrisoners($state, $captorSide, $hex, $prisoners, 'morale-surrender-' . $hex);
        }
        return $prisoners;
    }

    /**
     * Awards +3 RP (capped at +10) to victorious assaulting units (SPI 6.23, 6.24).
     *
     * @param array<string, array<string, mixed>> $attackers
     */
    private function awardVictoryCohesion(GameState $state, array $attackers): void
    {
        foreach (array_keys($attackers) as $aid) {
            $au = $state->unit($aid);
            if ($au !== null && ($au['status'] ?? '') === 'active') {
                $au['cohesion'] = min(10, (int) ($au['cohesion'] ?? 0) + 3);
                $state->setUnit($aid, $au);
            }
        }
    }

    /**
     * Moves the winning attackers in, up to the hex's stacking ceiling (SPI 9.14). The rest stay where they are.
     *
     * @param array<string, array<string, mixed>> $attackers
     */
    private function advanceIntoVacatedHex(GameState $state, MapGraph $map, DataLoader $data, array $attackers, string $targetHex, bool $shouldAdvance): bool
    {
        if (!$shouldAdvance) {
            return false;
        }
        $moved = false;
        $advSide = null;
        $info = $map->hex($targetHex);
        $terrain = ($info['settlement'] ?? null) === 'major-city' ? 'major-city' : (string) ($info['terrain'] ?? 'clear');
        $ceiling = 6.0;
        foreach ($data->table('terrain-effects', true)['rows'] ?? [] as $row) {
            if (($row['kind'] ?? '') === 'hex' && ($row['terrain'] ?? '') === $terrain) {
                $ceiling = (float) ($row['stacking'] ?? 6);
            }
        }
        foreach (array_keys($attackers) as $aid) {
            $au = $state->unit($aid);
            if ($au !== null && ($au['status'] ?? '') === 'active') {
                $state->setUnit($aid, ['hex' => $targetHex, 'engaged' => false] + $au);
                if ($state->stackingPointsInHex($targetHex, (string) $au['side'], false, $map) > $ceiling + 1e-6) {
                    $state->setUnit($aid, $au);
                    continue;
                }
                $moved = true;
                $advSide = (string) ($au['side'] ?? $advSide);
            }
        }
        if ($moved && $advSide !== null) {
            $state->updateHexControl($targetHex, $advSide, true);
        }
        return $moved;
    }

    private function addPrisoners(GameState $state, string $captorSide, string $hex, int $points, string $tag): void
    {
        $markers = $state->markers();
        $bucket = $captorSide === 'axis' ? 'axis_held' : 'cw_held';
        $markers['prisoners'][$bucket][] = [
            'id' => 'pow-' . $tag . '-' . $state->turn() . '-' . count($markers['prisoners'][$bucket] ?? []),
            'hex' => $hex,
            'points' => $points,
            'guards' => 0,
        ];
        $state->setMarkers($markers);
    }

    /**
     * @param array<string, array<string, mixed>> $units
     */
    private function totalToe(GameState $state, array $units): int
    {
        $sum = 0;
        foreach (array_keys($units) as $uid) {
            $sum += $state->unitStrength($uid);
        }
        return $sum;
    }

    /**
     * @param array<string, mixed> $unit
     */
    private function unitHasAmmo(GameState $state, array $unit): bool
    {
        if (empty($state->rulesOptions()['full_logistics'])) {
            return true;
        }
        return (float) ($unit['supplies']['ammo'] ?? 0.0) > 0.0;
    }

    private function spendAmmo(GameState $state, string $unitId, float $amount): void
    {
        $u = $state->unit($unitId);
        if ($u === null) {
            return;
        }
        $u['supplies']['ammo'] = max(0.0, round((float) ($u['supplies']['ammo'] ?? 0.0) - $amount, 2));
        $state->setUnit($unitId, $u);
    }

    private function chargeCombatCp(GameState $state, string $unitId, int $cost): void
    {
        $u = $state->unit($unitId);
        if ($u === null) {
            return;
        }
        $effCpa = $state->unitEffectiveCpa($u, false);
        $u['cpa_used'] = round((float) ($u['cpa_used'] ?? 0.0) + $cost, 2);
        $prevExcess = (int) ($u['cpa_excess'] ?? 0);
        $newExcess = max(0, (int) ceil($u['cpa_used']) - $effCpa);
        if ($newExcess > $prevExcess) {
            $u['cohesion'] = (int) ($u['cohesion'] ?? 0) - ($newExcess - $prevExcess);
            $u['cpa_excess'] = $newExcess;
        }
        $state->setUnit($unitId, $u);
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
     * @param array<string, mixed> $unit
     * @return array<string, mixed>
     */
    private function applyTruckLoss(array $unit, int $points): array
    {
        $trucks = $unit['trucks_assigned'] ?? ['light' => 0, 'medium' => 0, 'heavy' => 0];
        $rem = $points;
        foreach (['light', 'medium', 'heavy'] as $k) {
            if ($rem <= 0) {
                break;
            }
            $have = (int) ($trucks[$k] ?? 0);
            $take = min($have, $rem);
            $trucks[$k] = $have - $take;
            $rem -= $take;
        }
        $unit['trucks_assigned'] = $trucks;
        return $unit;
    }
}
