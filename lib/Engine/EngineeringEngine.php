<?php

declare(strict_types=1);

namespace CNA\Engine;

use CNA\Data\DataLoader;
use CNA\Data\MapGraph;

/**
 * Engineering, Construction, Demolition, Vehicle Repair, Destroyed Tank Recovery,
 * and Well Poisoning/Sweetening Engine (SPI §§21.6, 22–26, 52.8
 * + Errata E-017..E-022 + Rulings R-016..R-018, R-021, R-131, R-133, R-134).
 */
final class EngineeringEngine
{
    /**
     * Starts a construction project in `$unit`'s hex using construction.json (SPI §24, R-018, R-134).
     *
     * Supported items:
     * - 'real-minefield', 'fake-minefield' (R-134: clear, gravel, rough only; 1 stage)
     * - 'fortification' (3 stages, 30 stores, max level 2 outside Cairo/Alexandria)
     * - 'road' (unfinished-road -> built road; 1 stage)
     * - 'railroad' (build/rebuild rail hex; 1 stage)
     * - 'airfield', 'air-landing-strip' (3 / 1 stages)
     * - 'temporary-repair-facility' (max 2 per side)
     * - 'real-supply-dump' (3 CP + 10 stores per R-018, immediate)
     * - 'fake-supply-dump' (2 CP per R-018, immediate)
     * - 'water-pipeline' (1 stage, 10 stores)
     *
     * @param array<string, mixed> $options ['road_edge' => ?string]
     * @return array<string, mixed>
     */
    public function startConstruction(
        GameState $state,
        MapGraph $map,
        DataLoader $data,
        string $unitId,
        string $item,
        array $options = []
    ): array {
        $unit = $state->unit($unitId);
        if ($unit === null || empty($unit['hex'])) {
            return ['ok' => false, 'error' => "Unit {$unitId} not found on map.", 'events' => []];
        }

        $hex = (string) $unit['hex'];
        $side = (string) $unit['side'];
        $hexInfo = $map->hex($hex);
        if ($hexInfo === null) {
            return ['ok' => false, 'error' => "Invalid hex {$hex}.", 'events' => []];
        }
        $terrain = (string) ($hexInfo['terrain'] ?? 'clear');
        $isMajorCity = ($hexInfo['settlement'] ?? null) === 'major-city' || $terrain === 'major-city';

        $table = $data->table('construction', true);
        $row = null;
        foreach (($table['rows'] ?? []) as $r) {
            if (($r['item'] ?? '') === $item) {
                $row = $r;
                break;
            }
        }
        if ($row === null) {
            return ['ok' => false, 'error' => "Unknown construction item: {$item}.", 'events' => []];
        }

        // Immediate CP-based supply dumps (Ruling R-018: real = 3 CP + 10 stores, dummy = 2 CP)
        if ($item === 'real-supply-dump' || $item === 'fake-supply-dump') {
            if (empty($state->rulesOptions()['full_logistics'])) {
                return ['ok' => false, 'error' => 'Supply dumps are not constructed under abstract supply [R-131].', 'events' => []];
            }
            $isFake = $item === 'fake-supply-dump';
            $cpCost = $isFake ? 2 : 3;
            $storesCost = $isFake ? 0.0 : 10.0;
            if ($storesCost > 0.0 && (float) ($unit['supplies']['stores'] ?? 0.0) < $storesCost) {
                return ['ok' => false, 'error' => 'Insufficient stores (10 required) to construct real supply dump [R-018].', 'events' => []];
            }
            $unit['cpa_used'] = round((float) ($unit['cpa_used'] ?? 0.0) + $cpCost, 2);
            if ($storesCost > 0.0) {
                $unit['supplies']['stores'] = round((float) $unit['supplies']['stores'] - $storesCost, 2);
            }
            $state->setUnit($unitId, $unit);

            $log = $state->logistics();
            $dumpId = "dump:{$side}:{$hex}-" . count($log['dumps'] ?? []);
            $log['dumps'][$dumpId] = [
                'id' => $dumpId,
                'side' => $side,
                'hex' => $hex,
                'type' => $isFake ? 'dummy' : 'real',
                'constructed' => true,
                'fuel' => 0.0,
                'water' => 0.0,
                'ammo' => 0.0,
                'stores' => 0.0,
                'max_capacity' => 500.0,
                'created_turn' => $state->turn(),
                'revealed' => false,
            ];
            $state->setLogistics($log);

            $ev = $state->recordEvent(
                'logistics',
                $side,
                "{$unit['name']} constructed {$item} ({$dumpId}) at {$hex} ({$cpCost} CP" . ($storesCost > 0 ? ", {$storesCost} stores" : '') . ').',
                'SPI 24.9, R-018',
                null,
                $log['dumps'][$dumpId]
            );
            return ['ok' => true, 'completed' => true, 'dump_id' => $dumpId, 'events' => [$ev]];
        }

        // Enemy ZOC check (SPI 24.17 chart note)
        if (empty($row['enemy_zoc_allowed']) && $state->isInEnemyZoc($map, $hex, $side, true)) {
            return ['ok' => false, 'error' => "Cannot construct {$item} in an enemy ZOC [SPI 24.17].", 'events' => []];
        }

        // Terrain restrictions (incl. Ruling R-134: minefields only in clear, gravel, rough — NOT salt-marsh)
        if ($item === 'real-minefield' || $item === 'fake-minefield') {
            if ($isMajorCity || !in_array($terrain, ['clear', 'gravel', 'rough'], true)) {
                return ['ok' => false, 'error' => "Minefields may only be laid in clear, gravel, or rough terrain (not {$terrain}) [SPI 24.35, R-134].", 'events' => []];
            }
            if (!$state->hasEngineerInHex($hex, $side, false)) {
                return ['ok' => false, 'error' => 'Engineer unit or E-HQ required to lay minefields [SPI 24.31].', 'events' => []];
            }
        } elseif ($item === 'fortification') {
            if ($isMajorCity || in_array($terrain, ['mountain', 'salt-marsh', 'desert', 'delta'], true)) {
                return ['ok' => false, 'error' => "Cannot build fortifications in {$terrain} [SPI 24.44].", 'events' => []];
            }
            $curFort = (int) ($state->markers()['fortifications'][$hex]['level'] ?? 0);
            if ($curFort >= 2) {
                return ['ok' => false, 'error' => "Hex {$hex} is already at maximum built fortification level 2 [SPI 24.43].", 'events' => []];
            }
        } elseif ($item === 'temporary-repair-facility') {
            if (!$isMajorCity && ($hexInfo['settlement'] ?? null) !== 'village') {
                return ['ok' => false, 'error' => 'Temporary repair facility requires a major city or village hex [SPI 24.82].', 'events' => []];
            }
            $tempCount = 0;
            foreach (($state->markers()['repair_facilities']['temporary'] ?? []) as $tf) {
                if (($tf['side'] ?? '') === $side) {
                    $tempCount++;
                }
            }
            if ($tempCount >= 2) {
                return ['ok' => false, 'error' => 'Maximum two temporary repair facilities per side [SPI 24.82].', 'events' => []];
            }
        }

        // Spend supplies upfront if full logistics enabled (Ruling R-133: free under abstract supply)
        $suppliesRequired = $row['supplies'] ?? [];
        $hotWater = (($state->weather()['condition'] ?? 'normal') === 'hot')
            ? (int) ($table['hot_weather_extra_water'] ?? 10)
            : 0;

        if (!empty($state->rulesOptions()['full_logistics'])) {
            foreach ($suppliesRequired as $resKey => $amount) {
                if ((float) ($unit['supplies'][$resKey] ?? 0.0) < (float) $amount) {
                    return ['ok' => false, 'error' => "Insufficient {$resKey} ({$amount} needed) to build {$item} [SPI 24.14].", 'events' => []];
                }
            }
            if ($hotWater > 0 && (float) ($unit['supplies']['water'] ?? 0.0) < $hotWater) {
                return ['ok' => false, 'error' => "Hot weather requires {$hotWater} extra water to start construction [SPI 24.21].", 'events' => []];
            }
            foreach ($suppliesRequired as $resKey => $amount) {
                $unit['supplies'][$resKey] = round((float) $unit['supplies'][$resKey] - (float) $amount, 2);
            }
            if ($hotWater > 0) {
                $unit['supplies']['water'] = round((float) $unit['supplies']['water'] - $hotWater, 2);
            }
        }

        $stagesNeeded = max(1, (int) ($row['stages'] ?? 1));
        $unit['constructing'] = true;
        $state->setUnit($unitId, $unit);

        $markers = $state->markers();
        $projId = "proj:{$item}:{$hex}:" . count($markers['construction'] ?? []);
        $markers['construction'][$projId] = [
            'id' => $projId,
            'item' => $item,
            'side' => $side,
            'hex' => $hex,
            'unit_id' => $unitId,
            'stages_done' => 0,
            'stages_needed' => $stagesNeeded,
            'road_edge' => $options['road_edge'] ?? null,
        ];
        $state->setMarkers($markers);

        $ev = $state->recordEvent(
            'system',
            $side,
            "{$unit['name']} began constructing {$item} at {$hex} ({$stagesNeeded} stage(s)).",
            'SPI 24.1, 24.17',
            null,
            $markers['construction'][$projId]
        );

        return ['ok' => true, 'project_id' => $projId, 'stages_needed' => $stagesNeeded, 'events' => [$ev]];
    }

    /**
     * Advances all active construction projects by 1 stage (weather & CP expenditure checked, SPI 24.1-24.2).
     *
     * @return array{completed: string[], stalled: string[], events: list<array<string, mixed>>}
     */
    public function advanceConstruction(GameState $state, MapGraph $map, DataLoader $data): array
    {
        $markers = $state->markers();
        $weather = $state->weather();
        $cond = (string) ($weather['condition'] ?? 'normal');
        $affected = $weather['affected_sheets'] ?? [];

        $completed = [];
        $stalled = [];
        $events = [];

        foreach (($markers['construction'] ?? []) as $projId => $proj) {
            $hex = (string) $proj['hex'];
            $uid = (string) $proj['unit_id'];
            $unit = $state->unit($uid);

            // Builder must still be in hex, unpinned, and spent 0 CP (SPI 24.12, 24.23)
            if ($unit === null || ($unit['hex'] ?? '') !== $hex || ($unit['status'] ?? '') === 'pinned' || (float) ($unit['cpa_used'] ?? 0.0) > 0.0) {
                $stalled[] = $projId;
                continue;
            }

            // Sandstorm / rainstorm stalls construction (SPI 24.22)
            if (in_array($cond, ['sandstorm', 'rainstorm'], true) && in_array(substr($hex, 0, 1), $affected, true)) {
                $stalled[] = $projId;
                continue;
            }

            $proj['stages_done'] = (int) $proj['stages_done'] + 1;
            if ($proj['stages_done'] < (int) $proj['stages_needed']) {
                $markers['construction'][$projId] = $proj;
                continue;
            }

            // Project complete! Apply map change
            $item = (string) $proj['item'];
            $side = (string) $proj['side'];
            unset($markers['construction'][$projId]);
            $unit['constructing'] = false;
            $state->setUnit($uid, $unit);

            if ($item === 'real-minefield' || $item === 'fake-minefield') {
                $markers['minefields'][$hex] = [
                    'side' => $side,
                    'points' => 1,
                    'dummy' => $item === 'fake-minefield',
                    'revealed' => false,
                ];
            } elseif ($item === 'fortification') {
                $curLvl = (int) ($markers['fortifications'][$hex]['level'] ?? 0);
                $markers['fortifications'][$hex] = ['side' => $side, 'level' => min(2, $curLvl + 1)];
            } elseif ($item === 'road') {
                if (!empty($proj['road_edge'])) {
                    $markers['road_hexsides_built'][] = (string) $proj['road_edge'];
                }
                $markers['damaged_roads'] = array_values(array_filter(
                    $markers['damaged_roads'] ?? [],
                    static fn (string $h): bool => $h !== $hex
                ));
            } elseif ($item === 'railroad') {
                $log = $state->logistics();
                $log['railroad']['damaged_hexes'] = array_values(array_filter(
                    $log['railroad']['damaged_hexes'] ?? [],
                    static fn (string $h): bool => $h !== $hex
                ));
                if ($side === 'cw') {
                    $log['railroad']['cw_railhead'] = $hex;
                }
                $state->setLogistics($log);
            } elseif ($item === 'water-pipeline') {
                $log = $state->logistics();
                $log['pipeline']['end_hex'] = $hex;
                $log['pipeline']['damaged_hexes'] = array_values(array_filter(
                    $log['pipeline']['damaged_hexes'] ?? [],
                    static fn (string $h): bool => $h !== $hex
                ));
                $state->setLogistics($log);
            } elseif ($item === 'temporary-repair-facility') {
                $markers['repair_facilities']['temporary'][$hex] = ['hex' => $hex, 'side' => $side];
            } elseif ($item === 'airfield' || $item === 'air-landing-strip') {
                $air = $state->air();
                $fId = "fac:{$side}:{$hex}";
                $air['facilities'][$fId] = [
                    'id' => $fId,
                    'name' => ($item === 'airfield' ? 'Airfield ' : 'Landing Strip ') . $hex,
                    'side' => $side,
                    'hex' => $hex,
                    'area' => 'on_map',
                    'kind' => $item === 'airfield' ? 'airfield' : 'landing_strip',
                    'max_capacity' => $item === 'airfield' ? 3 : 1,
                    'damage' => 0,
                    'sgsus' => 0,
                ];
                $state->setAir($air);
            }

            $completed[] = $projId;
            $events[] = $state->recordEvent(
                'system',
                $side,
                "Construction complete: {$item} at {$hex}.",
                'SPI 24.1',
                null,
                ['item' => $item, 'hex' => $hex]
            );
        }

        $state->setMarkers($markers);
        return ['completed' => $completed, 'stalled' => $stalled, 'events' => $events];
    }

    /**
     * Clears a real minefield when an engineer/E-HQ/Scorpion unit spends a full stage with 0 CP spent (SPI 23.22, 26.14).
     *
     * @return array{ok: bool, error?: string, events: list<array<string, mixed>>}
     */
    public function clearMinefield(GameState $state, string $unitId, string $hexId): array
    {
        $unit = $state->unit($unitId);
        if ($unit === null || ($unit['hex'] ?? '') !== $hexId) {
            return ['ok' => false, 'error' => 'Unit must be in the minefield hex.', 'events' => []];
        }
        $side = (string) $unit['side'];
        if (!$state->hasEngineerInHex($hexId, $side, false)) {
            return ['ok' => false, 'error' => 'Only engineers, E-HQs, or Scorpion tanks may clear a real minefield [SPI 26.14].', 'events' => []];
        }
        if ((float) ($unit['cpa_used'] ?? 0.0) > 0.0) {
            return ['ok' => false, 'error' => 'Clearing a minefield requires spending 0 CP on movement all stage [SPI 26.14].', 'events' => []];
        }

        $markers = $state->markers();
        if (!isset($markers['minefields'][$hexId])) {
            return ['ok' => false, 'error' => "No minefield in {$hexId}.", 'events' => []];
        }

        $prev = $markers['minefields'][$hexId];
        unset($markers['minefields'][$hexId]);
        $state->setMarkers($markers);

        $ev = $state->recordEvent('system', $side, "{$unit['name']} cleared minefield at {$hexId}.", 'SPI 23.22, 26.14', $prev, null);
        return ['ok' => true, 'events' => [$ev]];
    }

    /**
     * Demolishes or dismantles a facility according to demolition.json (SPI 24.18).
     *
     * @return array<string, mixed>
     */
    public function demolishFacility(
        GameState $state,
        MapGraph $map,
        DataLoader $data,
        string $unitId,
        string $item,
        string $hexId
    ): array {
        $unit = $state->unit($unitId);
        if ($unit === null || ($unit['hex'] ?? '') !== $hexId) {
            return ['ok' => false, 'error' => 'Unit must occupy the target hex.', 'events' => []];
        }

        $table = $data->table('demolition', true);
        $row = null;
        foreach (($table['rows'] ?? []) as $r) {
            if (($r['item'] ?? '') === $item) {
                $row = $r;
                break;
            }
        }
        if ($row === null) {
            return ['ok' => false, 'error' => "Unknown demolition item: {$item}.", 'events' => []];
        }
        if (empty($row['by_units'])) {
            return ['ok' => false, 'error' => "{$item} cannot be demolished by ground units (only bombing/barrage) [SPI 24.18].", 'events' => []];
        }

        $side = (string) $unit['side'];
        $recovered = [];

        if ($item === 'railroad') {
            $log = $state->logistics();
            if (!in_array($hexId, $log['railroad']['damaged_hexes'] ?? [], true)) {
                $log['railroad']['damaged_hexes'][] = $hexId;
            }
            $state->setLogistics($log);
        } elseif ($item === 'water-pipeline') {
            $log = $state->logistics();
            if (!in_array($hexId, $log['pipeline']['damaged_hexes'] ?? [], true)) {
                $log['pipeline']['damaged_hexes'][] = $hexId;
            }
            $state->setLogistics($log);
        } elseif ($item === 'repair-facility') {
            $markers = $state->markers();
            if (!isset($markers['repair_facilities']['temporary'][$hexId])) {
                return ['ok' => false, 'error' => "No temporary repair facility at {$hexId}.", 'events' => []];
            }
            unset($markers['repair_facilities']['temporary'][$hexId]);
            $state->setMarkers($markers);
            // Recovers 120 stores + 25 fuel (SPI 24.85, demolition.json)
            $recovered = $row['recovers'] ?? ['fuel' => 25, 'stores' => 120];
            $unit['supplies']['fuel'] = round((float) ($unit['supplies']['fuel'] ?? 0.0) + (float) ($recovered['fuel'] ?? 25), 2);
            $unit['supplies']['stores'] = round((float) ($unit['supplies']['stores'] ?? 0.0) + (float) ($recovered['stores'] ?? 120), 2);
            $state->setUnit($unitId, $unit);
        }

        $ev = $state->recordEvent(
            'system',
            $side,
            "{$unit['name']} demolished/dismantled {$item} at {$hexId}.",
            'SPI 24.18',
            null,
            ['item' => $item, 'hex' => $hexId, 'recovered' => $recovered]
        );
        return ['ok' => true, 'recovered' => $recovered, 'events' => [$ev]];
    }

    /**
     * Blows a supply dump (costs 1/3 CPA, SPI 6.3, 24.18).
     *
     * @return array<string, mixed>
     */
    public function blowSupplyDump(GameState $state, string $unitId, string $dumpId): array
    {
        $unit = $state->unit($unitId);
        $log = $state->logistics();
        if ($unit === null || !isset($log['dumps'][$dumpId])) {
            return ['ok' => false, 'error' => 'Unit or supply dump not found.', 'events' => []];
        }
        $dump = $log['dumps'][$dumpId];
        if (($unit['hex'] ?? '') !== ($dump['hex'] ?? '')) {
            return ['ok' => false, 'error' => 'Unit must be in the dump hex.', 'events' => []];
        }

        $cpCost = round($state->unitEffectiveCpa($unit, false) / 3.0, 2);
        $unit['cpa_used'] = round((float) ($unit['cpa_used'] ?? 0.0) + $cpCost, 2);
        $state->setUnit($unitId, $unit);

        unset($log['dumps'][$dumpId]);
        $state->setLogistics($log);

        $ev = $state->recordEvent('logistics', (string) $unit['side'], "{$unit['name']} blew supply dump {$dumpId} at {$dump['hex']} ({$cpCost} CP).", 'SPI 6.3, 24.18', $dump, null);
        return ['ok' => true, 'cp_spent' => $cpCost, 'events' => [$ev]];
    }

    /**
     * Tows a broken-down vehicle or destroyed tank marker toward a repair facility (SPI 21.6, 22.6).
     * Regular tow: 10 CP per repair phase; with Tank Delivery Squadron: 20 CP (up to 3 tank points).
     *
     * @param string[] $path
     * @return array<string, mixed>
     */
    public function towBrokenVehicles(
        GameState $state,
        MapGraph $map,
        string $markerId,
        array $path,
        ?string $tdsUnitId = null
    ): array {
        $markers = $state->markers();
        $bv = $markers['broken_vehicles'][$markerId] ?? null;
        if ($bv === null) {
            return ['ok' => false, 'error' => "Vehicle marker {$markerId} not found.", 'events' => []];
        }
        $startHex = (string) ($bv['hex'] ?? '');
        $side = (string) ($bv['side'] ?? 'axis');

        if ($state->isInEnemyZoc($map, $startHex, $side, false)) {
            return ['ok' => false, 'error' => 'Cannot tow out of an enemy-controlled hex without friendly combat unit [SPI 21.65].', 'events' => []];
        }

        if ($path === [] || ($path[0] !== $startHex && count($path) < 1)) {
            return ['ok' => false, 'error' => 'Invalid tow path.', 'events' => []];
        }
        if ($path[0] !== $startHex) {
            array_unshift($path, $startHex);
        }

        $towCap = $tdsUnitId !== null ? 20.0 : 10.0;
        $cpSpent = (count($path) - 1) * 2.0; // Simplified medium-truck rate (2 CP clear / 0.5 road)
        if ($cpSpent > $towCap) {
            return ['ok' => false, 'error' => "Tow exceeds {$towCap} CP allowance ({$cpSpent} CP) [SPI 21.62, 22.65].", 'events' => []];
        }

        $destHex = $path[count($path) - 1];
        $markers['broken_vehicles'][$markerId]['hex'] = $destHex;
        $markers['broken_vehicles'][$markerId]['towed_this_stage'] = true;
        $state->setMarkers($markers);

        $ev = $state->recordEvent(
            'system',
            $side,
            "Towed vehicle marker {$markerId} ({$bv['points']} {$bv['weapon']}) {$startHex} -> {$destHex} ({$cpSpent} CP).",
            'SPI 21.6',
            ['hex' => $startHex],
            ['hex' => $destHex, 'towed_this_stage' => true]
        );
        return ['ok' => true, 'hex' => $destHex, 'cp_spent' => $cpSpent, 'events' => [$ev]];
    }

    /**
     * Attempts repair of a broken-down vehicle marker using vehicle-repair.json (SPI 22.1-22.3 + Errata E-017).
     *
     * @param string $facilityType 'field'|'temporary'|'major'
     * @param array<string, mixed> $options ['forced_roll' => ?int, 'fort_levels_lost' => int, 'has_tds' => bool]
     * @return array<string, mixed>
     */
    public function repairBrokenVehicles(
        GameState $state,
        MapGraph $map,
        DataLoader $data,
        string $markerId,
        string $facilityType = 'field',
        array $options = []
    ): array {
        $markers = $state->markers();
        $bv = $markers['broken_vehicles'][$markerId] ?? null;
        if ($bv === null) {
            return ['ok' => false, 'error' => "Vehicle marker {$markerId} not found.", 'events' => []];
        }
        if (!empty($bv['destroyed'])) {
            return ['ok' => false, 'error' => 'Destroyed tanks must use repairDestroyedTank() [SPI 22.4].', 'events' => []];
        }
        if (!empty($bv['towed_this_stage'])) {
            return ['ok' => false, 'error' => 'Vehicles towed this repair phase cannot also be repaired this phase [SPI 22.14].', 'events' => []];
        }

        $hex = (string) ($bv['hex'] ?? '');
        $side = (string) ($bv['side'] ?? 'axis');

        // Weather & ZOC bars (major facilities ignore both, SPI 22.14, 22.37)
        if ($facilityType !== 'major') {
            if ($state->isInEnemyZoc($map, $hex, $side, true)) {
                return ['ok' => false, 'error' => 'No field/temporary repair possible in an enemy-controlled hex [SPI 22.14].', 'events' => []];
            }
            $weather = $state->weather();
            $cond = (string) ($weather['condition'] ?? 'normal');
            if (in_array($cond, ['rainstorm', 'sandstorm'], true) && in_array(substr($hex, 0, 1), $weather['affected_sheets'] ?? [], true)) {
                return ['ok' => false, 'error' => "No field/temporary repair during {$cond} [SPI 22.14].", 'events' => []];
            }
        }

        $table = $data->table('vehicle-repair', true);
        $rng = $state->getRng();
        $rawDie = isset($options['forced_roll']) ? (int) $options['forced_roll'] : $rng->d6();
        $state->syncRng($rng);

        // Die modifiers per SPI 22.34 & 22.61 (Errata E-017: use 22.34, not chart's void note)
        $mod = 0;
        $fortLevelsLost = (int) ($options['fort_levels_lost'] ?? 0);
        if ($fortLevelsLost === 1) {
            $mod += 1;
        } elseif ($fortLevelsLost >= 2) {
            $mod += 2;
        }
        if ($facilityType === 'field' && !empty($options['has_tds'])) {
            $mod -= 1; // Tank Delivery Squadron -1 field bonus (SPI 22.61)
        }

        $effDie = max(0, min(8, $rawDie + $mod));
        $row = null;
        foreach (($table['rows'] ?? []) as $r) {
            if ($effDie >= (int) $r['die']['from'] && $effDie <= (int) $r['die']['to']) {
                $row = $r;
                break;
            }
        }

        $points = (int) ($bv['points'] ?? 0);
        $unitType = (string) ($bv['unit_type'] ?? 'tank');
        $repaired = 0;

        if ($row !== null && $points > 0) {
            $ignoreTenCols = $row['single_point_ignores_ten_percent'] ?? [];
            if ($facilityType === 'field') {
                if ($unitType === 'truck') {
                    $repaired = min($points, (int) ($row['field_truck'] ?? 0));
                } elseif ($unitType === 'recce') {
                    $repaired = min($points, (int) ($row['field_armoured_car'] ?? 0));
                } else {
                    $pct = (int) ($row['field_tank_percent'] ?? 0);
                    if ($points === 1 && $pct === 10 && in_array('field_tank_percent', $ignoreTenCols, true)) {
                        $pct = 0;
                    }
                    $repaired = $pct > 0 ? min($points, (int) ceil($points * ($pct / 100.0))) : 0;
                }
            } else {
                $colKey = $facilityType === 'major' ? 'major_facility_percent' : 'temporary_facility_percent';
                $pct = (int) ($row[$colKey] ?? 0);
                if ($points === 1 && $pct === 10 && in_array($colKey, $ignoreTenCols, true)) {
                    $pct = 0;
                }
                $repaired = $pct > 0 ? min($points, (int) ceil($points * ($pct / 100.0))) : 0;
            }
        }

        // Update marker & add repaired vehicles to side's replacement pool (SPI 22.5)
        if ($repaired > 0) {
            $remaining = $points - $repaired;
            if ($remaining <= 0) {
                unset($markers['broken_vehicles'][$markerId]);
            } else {
                $markers['broken_vehicles'][$markerId]['points'] = $remaining;
            }
            $state->setMarkers($markers);

            $log = $state->logistics();
            $poolKey = match ($unitType) {
                'truck' => 'truck',
                'recce' => 'armoured-recce',
                default => 'tank',
            };
            $log['production'][$side]['pools'][$poolKey] = (int) ($log['production'][$side]['pools'][$poolKey] ?? 0) + $repaired;
            $state->setLogistics($log);
        }

        $ev = $state->recordEvent(
            'system',
            $side,
            "Vehicle repair ({$facilityType}) on {$markerId} (die {$rawDie}" . ($mod !== 0 ? sprintf('%+d', $mod) : '') . "={$effDie}): repaired {$repaired}/{$points} {$bv['weapon']}.",
            'SPI 22.2, 22.3, 22.8, E-017',
            ['points' => $points],
            ['repaired' => $repaired, 'remaining' => max(0, $points - $repaired)]
        );

        return [
            'ok' => true,
            'raw_die' => $rawDie,
            'effective_die' => $effDie,
            'repaired' => $repaired,
            'remaining' => max(0, $points - $repaired),
            'events' => [$ev],
        ];
    }

    /**
     * Attempts repair of destroyed tank points using destroyed-tank-repair.json (SPI 22.4, 22.44).
     *
     * @param string $facilityType 'field'|'temporary'|'major'
     * @param array<string, mixed> $options ['forced_rolls' => ?int[]]
     * @return array<string, mixed>
     */
    public function repairDestroyedTank(
        GameState $state,
        MapGraph $map,
        DataLoader $data,
        string $markerId,
        string $facilityType = 'major',
        array $options = []
    ): array {
        $markers = $state->markers();
        $bv = $markers['broken_vehicles'][$markerId] ?? null;
        if ($bv === null || empty($bv['destroyed'])) {
            return ['ok' => false, 'error' => "Destroyed tank marker {$markerId} not found.", 'events' => []];
        }
        if (!empty($bv['towed_this_stage'])) {
            return ['ok' => false, 'error' => 'Cannot repair tanks towed in the same repair phase [SPI 22.14].', 'events' => []];
        }

        $side = (string) ($bv['side'] ?? 'axis');
        $tankNation = (string) ($bv['nation'] ?? ($side === 'cw' ? 'cw' : 'de'));
        $points = (int) ($bv['points'] ?? 0);

        $colKey = 'cw_facility';
        if ($facilityType === 'field') {
            $colKey = 'field';
        } elseif ($side === 'axis') {
            $colKey = match ($tankNation) {
                'de' => 'axis_facility_german',
                'it' => 'axis_facility_italian',
                default => 'axis_facility_commonwealth',
            };
        }

        $table = $data->table('destroyed-tank-repair', true);
        $rng = $state->getRng();

        $repaired = 0;
        $junked = 0;
        $rolls = [];

        for ($i = 0; $i < $points; $i++) {
            $raw = isset($options['forced_rolls'][$i]) ? (int) $options['forced_rolls'][$i] : $rng->d6();
            // Add +1 at minor/temporary repair facility (SPI 22.44 chart note)
            $eff = min(7, $raw + ($facilityType === 'temporary' ? 1 : 0));
            $rolls[] = $eff;

            $outcome = null;
            foreach (($table['rows'] ?? []) as $row) {
                if ($eff >= (int) $row['die']['from'] && $eff <= (int) $row['die']['to']) {
                    $outcome = $row[$colKey] ?? null;
                    break;
                }
            }
            if ($outcome === 'repaired') {
                $repaired++;
            } elseif ($outcome === 'junked') {
                $junked++;
            }
        }
        $state->syncRng($rng);

        $remaining = $points - $repaired - $junked;
        if ($remaining <= 0) {
            unset($markers['broken_vehicles'][$markerId]);
        } else {
            $markers['broken_vehicles'][$markerId]['points'] = $remaining;
        }
        $state->setMarkers($markers);

        if ($repaired > 0) {
            $log = $state->logistics();
            $log['production'][$side]['pools']['tank'] = (int) ($log['production'][$side]['pools']['tank'] ?? 0) + $repaired;
            $state->setLogistics($log);
        }

        $ev = $state->recordEvent(
            'system',
            $side,
            "Destroyed tank repair ({$facilityType}) on {$markerId}: {$repaired} repaired, {$junked} junked, {$remaining} awaiting retry.",
            'SPI 22.4, 22.44',
            ['points' => $points],
            ['repaired' => $repaired, 'junked' => $junked, 'remaining' => $remaining, 'rolls' => $rolls]
        );

        return [
            'ok' => true,
            'rolls' => $rolls,
            'repaired' => $repaired,
            'junked' => $junked,
            'remaining' => $remaining,
            'events' => [$ev],
        ];
    }

    /**
     * Attempts to poison a village or bir well using well-poisoning.json (SPI 52.8, 52.16: 1 CP, succeeds on 1, no retry same stage).
     *
     * @param array<string, mixed> $options ['forced_roll' => ?int]
     * @return array<string, mixed>
     */
    public function poisonWell(GameState $state, DataLoader $data, string $unitId, string $hexId, array $options = []): array
    {
        $unit = $state->unit($unitId);
        if ($unit === null || ($unit['hex'] ?? '') !== $hexId) {
            return ['ok' => false, 'error' => 'Unit must be in the well hex.', 'events' => []];
        }

        $table = $data->table('well-poisoning', true);
        $row = $this->findWellRow($table, 'poison');
        $cp = (int) ($row['cp'] ?? 1);
        $successOn = $row['success_on'] ?? [1];

        $log = $state->logistics();
        $well = $log['wells'][$hexId] ?? ['status' => 'working', 'capacity' => 20.0];
        $stageKey = $state->turn() . ':' . $state->opstage();
        if (($well['poison_attempted_stage'] ?? null) === $stageKey) {
            return ['ok' => false, 'error' => 'Well poisoning already failed here this Operations Stage [SPI 52.16].', 'events' => []];
        }

        $unit['cpa_used'] = round((float) ($unit['cpa_used'] ?? 0.0) + $cp, 2);
        $state->setUnit($unitId, $unit);

        $rng = $state->getRng();
        $roll = isset($options['forced_roll']) ? (int) $options['forced_roll'] : $rng->d6();
        $state->syncRng($rng);

        $succeeded = in_array($roll, $successOn, true);
        $well['poison_attempted_stage'] = $stageKey;
        if ($succeeded) {
            $well['status'] = 'poisoned';
        }
        $log['wells'][$hexId] = $well;
        $state->setLogistics($log);

        $ev = $state->recordEvent(
            'logistics',
            (string) $unit['side'],
            "{$unit['name']} attempted to poison well at {$hexId} (rolled {$roll}): " . ($succeeded ? 'POISONED' : 'failed') . '.',
            'SPI 52.8, 52.16',
            null,
            ['roll' => $roll, 'succeeded' => $succeeded, 'status' => $well['status']]
        );

        return ['ok' => true, 'roll' => $roll, 'succeeded' => $succeeded, 'status' => $well['status'], 'events' => [$ev]];
    }

    /**
     * Attempts to sweeten a poisoned well using well-poisoning.json (SPI 52.8, 52.17, R-021: 5 CP, succeeds on 1-3, one unit per well per stage).
     *
     * @param array<string, mixed> $options ['forced_roll' => ?int]
     * @return array<string, mixed>
     */
    public function sweetenWell(GameState $state, DataLoader $data, string $unitId, string $hexId, array $options = []): array
    {
        $unit = $state->unit($unitId);
        if ($unit === null || ($unit['hex'] ?? '') !== $hexId) {
            return ['ok' => false, 'error' => 'Unit must be in the well hex.', 'events' => []];
        }

        $table = $data->table('well-poisoning', true);
        $row = $this->findWellRow($table, 'sweeten');
        $cp = (int) ($row['cp'] ?? 5);
        $successOn = $row['success_on'] ?? [1, 2, 3];

        $log = $state->logistics();
        $well = $log['wells'][$hexId] ?? ['status' => 'poisoned', 'capacity' => 20.0];
        $stageKey = $state->turn() . ':' . $state->opstage();

        // Ruling R-021: only ONE unit per well per OpStage may attempt sweetening
        if (($well['sweeten_stage'] ?? null) === $stageKey && ($well['sweeten_unit'] ?? $unitId) !== $unitId) {
            return ['ok' => false, 'error' => 'Only one unit per well per Operations Stage may attempt sweetening [R-021].', 'events' => []];
        }

        $effCpa = $state->unitEffectiveCpa($unit, false);
        if ((float) ($unit['cpa_used'] ?? 0.0) + $cp > $effCpa + 1e-6) {
            return ['ok' => false, 'error' => 'Unit CPA caps sweetening retries [SPI 52.17].', 'events' => []];
        }

        $unit['cpa_used'] = round((float) ($unit['cpa_used'] ?? 0.0) + $cp, 2);
        $state->setUnit($unitId, $unit);

        $rng = $state->getRng();
        $roll = isset($options['forced_roll']) ? (int) $options['forced_roll'] : $rng->d6();
        $state->syncRng($rng);

        $succeeded = in_array($roll, $successOn, true);
        $well['sweeten_stage'] = $stageKey;
        $well['sweeten_unit'] = $unitId;
        if ($succeeded) {
            $well['status'] = 'working';
        }
        $log['wells'][$hexId] = $well;
        $state->setLogistics($log);

        $ev = $state->recordEvent(
            'logistics',
            (string) $unit['side'],
            "{$unit['name']} attempted to sweeten well at {$hexId} (rolled {$roll}): " . ($succeeded ? 'SWEETENED' : 'failed') . '.',
            'SPI 52.8, 52.17, R-021',
            null,
            ['roll' => $roll, 'succeeded' => $succeeded, 'status' => $well['status']]
        );

        return ['ok' => true, 'roll' => $roll, 'succeeded' => $succeeded, 'status' => $well['status'], 'events' => [$ev]];
    }

    /**
     * @param array<string, mixed> $table
     * @return array<string, mixed>
     */
    private function findWellRow(array $table, string $attempt): array
    {
        foreach (($table['rows'] ?? []) as $r) {
            if (($r['attempt'] ?? '') === $attempt) {
                return $r;
            }
        }
        return [];
    }
}
