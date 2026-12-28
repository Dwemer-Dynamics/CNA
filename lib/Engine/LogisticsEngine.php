<?php

declare(strict_types=1);

namespace CNA\Engine;

use CNA\Data\DataLoader;
use CNA\Data\MapGraph;

/**
 * Full 1979 Logistics Engine (§§48-58, §20).
 *
 * Implements Fuel (§49, R-040..R-043), Ammunition & Stores (§§50-51, R-050..R-053),
 * Water & Italian Pasta Rule (§52, R-020..R-022, R-060..R-062),
 * Trucks, Convoys, Supply Dumps & Salt Marsh Abandonment (§§53-54, E-032, R-018, R-070..R-073),
 * Ports, Axis Naval Convoys, Coastal Shipping, Railroads (§§54.4/E-033, 55-56, R-025..R-027, R-080..R-083),
 * Strategic Production (§20, E-014, E-015), and Supply Route Tracing (§64.7).
 */
final class LogisticsEngine
{
    private const array UNLIMITED_BOXES = ['tunis', 'gabes', 'tripoli', 'tripolitania', 'cairo', 'alexandria'];
    private const array IMMUNE_BLOCK_PORTS = ['tripoli', 'bizerta', 'alexandria', 'alexandria-east', 'alexandria-west', 'aboukir', 'rosetta'];
    private const array AXIS_MAJOR_PORTS = ['tripoli', 'bizerta', 'benghazi', 'tobruk', 'derna', 'bardia', 'sollum'];

    // =========================================================================
    // STATE ACCESS & RNG HELPERS (Compatible with any ARCHITECTURE.md GameState)
    // =========================================================================

    /**
     * @return array<string, mixed>
     */
    public static function readState(GameState $state): array
    {
        return $state->toArray();
    }

    /**
     * Persists mutated state array back into the GameState instance in-place.
     *
     * @param array<string, mixed> $data
     */
    public static function writeState(GameState $state, array $data): void
    {
        foreach (['replaceFromArray', 'loadFromArray', 'updateFromArray', 'setData', 'applyArray'] as $method) {
            if (method_exists($state, $method)) {
                $state->{$method}($data);
                return;
            }
        }

        $ref = new \ReflectionObject($state);
        if ($ref->hasProperty('data')) {
            $prop = $ref->getProperty('data');
            $prop->setValue($state, $data);
            return;
        }

        foreach ($data as $key => $val) {
            if ($ref->hasProperty($key)) {
                $ref->getProperty($key)->setValue($state, $val);
            }
        }
    }

    /**
     * Deterministic 1d6 roll advancing $data['rng'] via CNA\Engine\Rng and incrementing stats.dice_rolled.
     *
     * @param array<string, mixed> $data
     */
    public static function rollD6(array &$data): int
    {
        $rng = Rng::fromArray($data['rng'] ?? []);
        $val = $rng->d6();
        $data['rng'] = $rng->toArray();
        $data['stats']['dice_rolled'] = (int) ($data['rng']['calls'] ?? 0);
        return $val;
    }

    /**
     * Deterministic 2d6 sum (2..12).
     *
     * @param array<string, mixed> $data
     */
    public static function roll2D6(array &$data): int
    {
        $rng = Rng::fromArray($data['rng'] ?? []);
        $val = $rng->twoD6();
        $data['rng'] = $rng->toArray();
        $data['stats']['dice_rolled'] = (int) ($data['rng']['calls'] ?? 0);
        return $val;
    }

    /**
     * Deterministic sequential 2d6 (11..66).
     *
     * @param array<string, mixed> $data
     */
    public static function rollD66(array &$data): int
    {
        $rng = Rng::fromArray($data['rng'] ?? []);
        $val = $rng->d66();
        $data['rng'] = $rng->toArray();
        $data['stats']['dice_rolled'] = (int) ($data['rng']['calls'] ?? 0);
        return $val;
    }

    /**
     * Builds a structured causal event matching ARCHITECTURE.md §4 & §7.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public static function makeEvent(
        array &$data,
        string $category,
        string $actor,
        string $ruleRef,
        string $summary,
        string $cause,
        mixed $prev = null,
        mixed $next = null,
        array $payload = []
    ): array {
        $data['stats']['events_total'] = (int) ($data['stats']['events_total'] ?? 0) + 1;
        return [
            'turn' => (int) ($data['turn'] ?? 1),
            'opstage' => (int) ($data['opstage'] ?? 1),
            'phase' => (string) ($data['phase'] ?? ''),
            'category' => $category,
            'actor' => $actor,
            'rule_ref' => $ruleRef,
            'summary' => $summary,
            'cause' => $cause,
            'prev' => $prev,
            'next' => $next,
            'payload' => $payload,
        ];
    }

    // =========================================================================
    // §49 FUEL: CAPACITY, CONSUMPTION, SIPHONING & EVAPORATION
    // =========================================================================

    /**
     * Computes a unit's total organic fuel consumption rate per 5-CP movement block (§49.13).
     *
     * @param array<string, mixed> $unit
     */
    public function unitFuelRate(array $unit, DataLoader $data): float
    {
        $status = (string) ($unit['status'] ?? 'active');
        if (in_array($status, ['broken_down', 'eliminated', 'surrendered', 'withdrawn'], true)) {
            return 0.0;
        }

        $unitType = strtolower((string) ($unit['unit_type'] ?? ''));
        if ($unitType === 'motorcycle') {
            return 0.0;
        }

        $weaponsTable = $data->table('weapon-systems');
        $weaponRates = $this->indexWeaponFuelRates($weaponsTable);
        $truckTable = $data->table('truck-characteristics');
        $truckSpecs = $this->indexTruckSpecs($truckTable);

        $rate = 0.0;
        $toe = $unit['toe'] ?? [];
        if (is_array($toe) && $toe !== []) {
            foreach ($toe as $entry) {
                $pts = (int) ($entry['current'] ?? 0);
                if ($pts <= 0) {
                    continue;
                }
                $wName = strtolower(trim((string) ($entry['weapon'] ?? '')));
                if ($wName !== '' && isset($weaponRates[$wName])) {
                    $rate += $pts * $weaponRates[$wName];
                } elseif (in_array((string) ($unit['unit_class'] ?? ''), ['armor', 'gun', 'truck'], true)) {
                    $rate += $pts * 1.0;
                }
            }
        } elseif (in_array((string) ($unit['unit_class'] ?? ''), ['armor', 'gun', 'truck'], true) || !empty($unit['motorized'])) {
            $sp = max(0, (int) ($unit['strength_points'] ?? 0));
            $rate += $sp * 1.0;
        }

        // Attached first-line trucks burn fuel as vehicles (§49.12, §54.2)
        $trucks = $unit['trucks_assigned'] ?? [];
        foreach (['light', 'medium', 'heavy'] as $cls) {
            $cnt = (int) ($trucks[$cls] ?? 0);
            if ($cnt > 0) {
                $rate += $cnt * (float) ($truckSpecs[$cls]['fuel_consumption'] ?? 1.0);
            }
        }

        return $rate;
    }

    /**
     * Calculates a unit's organic fuel tank capacity (§49.14, R-043: ceil(CPA / 5) * rate).
     *
     * @param array<string, mixed> $unit
     */
    public function calculateFuelCapacity(array $unit, DataLoader $data): float
    {
        $cpa = max(0, (int) ($unit['cpa_base'] ?? 0));
        if ($cpa === 0) {
            return 0.0;
        }

        $weaponsTable = $data->table('weapon-systems');
        $weaponRates = $this->indexWeaponFuelRates($weaponsTable);
        $truckTable = $data->table('truck-characteristics');
        $truckSpecs = $this->indexTruckSpecs($truckTable);

        $blocks = (int) ceil($cpa / 5);
        $cap = 0.0;

        $toe = $unit['toe'] ?? [];
        if (is_array($toe) && $toe !== []) {
            foreach ($toe as $entry) {
                $pts = (int) ($entry['current'] ?? 0);
                if ($pts <= 0) {
                    continue;
                }
                $wName = strtolower(trim((string) ($entry['weapon'] ?? '')));
                $wRate = $weaponRates[$wName] ?? (in_array((string) ($unit['unit_class'] ?? ''), ['armor', 'gun'], true) ? 1.0 : 0.0);
                $cap += $blocks * $wRate * $pts;
            }
        } elseif (in_array((string) ($unit['unit_class'] ?? ''), ['armor', 'gun'], true)) {
            $cap += $blocks * max(0, (int) ($unit['strength_points'] ?? 0));
        }

        $trucks = $unit['trucks_assigned'] ?? [];
        foreach (['light', 'medium', 'heavy'] as $cls) {
            $cnt = (int) ($trucks[$cls] ?? 0);
            if ($cnt > 0) {
                $tCap = (float) ($truckSpecs[$cls]['fuel_capacity'] ?? 6.0);
                $cap += $cnt * $tCap;
            }
        }

        return $cap;
    }

    /**
     * Fuel burned for a movement segment (§49.13, R-041: part-blocks of 5 CP round UP per segment).
     *
     * @param array<string, mixed> $unit
     */
    public function calculateFuelConsumption(array $unit, float $cpSpentMoving, DataLoader $data): float
    {
        if ($cpSpentMoving <= 0.0) {
            return 0.0;
        }
        $rate = $this->unitFuelRate($unit, $data);
        if ($rate <= 0.0) {
            return 0.0;
        }
        $blocks = (int) ceil($cpSpentMoving / 5.0);
        return $blocks * $rate;
    }

    /**
     * Draws and deducts fuel for a unit's movement segment from hex dumps or organic tanks (§49.15-49.16).
     *
     * @return array{ok: bool, fuel_spent: float, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function consumeFuelForMove(GameState $state, DataLoader $data, string $unitId, float $cpSpentMoving): array
    {
        $arr = self::readState($state);
        if (!($arr['rules_options']['full_logistics'] ?? true)) {
            return ['ok' => true, 'fuel_spent' => 0.0, 'events' => [], 'error' => null];
        }
        if (!isset($arr['units'][$unitId])) {
            return ['ok' => false, 'fuel_spent' => 0.0, 'events' => [], 'error' => "Unknown unit: {$unitId}"];
        }

        $unit = $arr['units'][$unitId];
        $needed = $this->calculateFuelConsumption($unit, $cpSpentMoving, $data);
        if ($needed <= 0.0) {
            return ['ok' => true, 'fuel_spent' => 0.0, 'events' => [], 'error' => null];
        }

        $hex = (string) ($unit['hex'] ?? '');
        $side = (string) ($unit['side'] ?? 'cw');
        $events = [];

        // Check unlimited off-map / base hexes (Cairo, Alexandria in Italian campaign, Tripoli/Tunisia boxes)
        if ($this->isUnlimitedSupplyLocation($arr, $hex, $side)) {
            $events[] = self::makeEvent(
                $arr,
                'logistics',
                $unitId,
                '49.15',
                "Unit {$unitId} drew {$needed} fuel from unlimited base at {$hex}.",
                'movement_fuel_draw',
                null,
                ['fuel_spent' => $needed]
            );
            self::writeState($state, $arr);
            return ['ok' => true, 'fuel_spent' => $needed, 'events' => $events, 'error' => null];
        }

        // First check total available in hex (dumps + organic tanks; NEVER un-offloaded 2nd/3rd-line convoys §49.16)
        $availableInDumps = $this->hexDumpSupply($arr, $hex, 'fuel');
        $organic = (float) ($unit['supplies']['fuel'] ?? 0.0);
        if (($availableInDumps + $organic) + 1e-6 < $needed) {
            return [
                'ok' => false,
                'fuel_spent' => 0.0,
                'events' => [],
                'error' => "Insufficient fuel for {$unitId}: needs {$needed}, has " . ($availableInDumps + $organic) . " in hex {$hex}.",
            ];
        }

        $remaining = $needed;
        if ($availableInDumps > 0.0) {
            $drawnFromDump = $this->deductFromHexDumps($arr, $hex, 'fuel', $remaining);
            $remaining -= $drawnFromDump;
        }
        if ($remaining > 0.0) {
            $prevFuel = (float) ($arr['units'][$unitId]['supplies']['fuel'] ?? 0.0);
            $arr['units'][$unitId]['supplies']['fuel'] = max(0.0, $prevFuel - $remaining);
        }

        $events[] = self::makeEvent(
            $arr,
            'logistics',
            $unitId,
            '49.13',
            "Unit {$unitId} consumed {$needed} Fuel Points for {$cpSpentMoving} CP movement.",
            'movement_fuel_consumption',
            ['fuel' => $organic],
            ['fuel' => (float) ($arr['units'][$unitId]['supplies']['fuel'] ?? 0.0)],
            ['unit_id' => $unitId, 'hex' => $hex, 'cp' => $cpSpentMoving, 'fuel_spent' => $needed]
        );

        self::writeState($state, $arr);
        return ['ok' => true, 'fuel_spent' => $needed, 'events' => $events, 'error' => null];
    }

    /**
     * Emergency fuel siphoning between two units in the same hex (§49.17: both pay 3 CP).
     *
     * @return array{ok: bool, transferred: float, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function siphonFuel(GameState $state, DataLoader $data, string $donorUnitId, string $receiverUnitId, float $amount): array
    {
        $arr = self::readState($state);
        if (!isset($arr['units'][$donorUnitId], $arr['units'][$receiverUnitId])) {
            return ['ok' => false, 'transferred' => 0.0, 'events' => [], 'error' => 'Invalid donor or receiver unit.'];
        }
        $donor = $arr['units'][$donorUnitId];
        $receiver = $arr['units'][$receiverUnitId];

        if (($donor['hex'] ?? null) === null || $donor['hex'] !== $receiver['hex']) {
            return ['ok' => false, 'transferred' => 0.0, 'events' => [], 'error' => 'Units must occupy the same hex to siphon fuel (§49.17).'];
        }
        if ((float) ($receiver['supplies']['fuel'] ?? 0.0) > 0.0) {
            return ['ok' => false, 'transferred' => 0.0, 'events' => [], 'error' => 'Receiver must be dry to siphon fuel (§49.17).'];
        }

        $donorFuel = (float) ($donor['supplies']['fuel'] ?? 0.0);
        $recCap = (float) ($receiver['supply_caps']['fuel'] ?? $this->calculateFuelCapacity($receiver, $data));
        $transfer = min($amount, $donorFuel, $recCap > 0.0 ? $recCap : $amount);
        if ($transfer <= 0.0) {
            return ['ok' => false, 'transferred' => 0.0, 'events' => [], 'error' => 'No fuel available to siphon.'];
        }

        $arr['units'][$donorUnitId]['supplies']['fuel'] = $donorFuel - $transfer;
        $arr['units'][$receiverUnitId]['supplies']['fuel'] = (float) ($receiver['supplies']['fuel'] ?? 0.0) + $transfer;
        $arr['units'][$donorUnitId]['cpa_used'] = (float) ($donor['cpa_used'] ?? 0.0) + 3.0;
        $arr['units'][$receiverUnitId]['cpa_used'] = (float) ($receiver['cpa_used'] ?? 0.0) + 3.0;

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                $receiverUnitId,
                '49.17',
                "Siphoned {$transfer} Fuel Points from {$donorUnitId} to {$receiverUnitId} (3 CP each).",
                'fuel_siphon',
                ['donor_fuel' => $donorFuel, 'receiver_fuel' => 0.0],
                ['donor_fuel' => $donorFuel - $transfer, 'receiver_fuel' => $transfer]
            ),
        ];

        self::writeState($state, $arr);
        return ['ok' => true, 'transferred' => $transfer, 'events' => $events, 'error' => null];
    }

    /**
     * Fuel and Water Evaporation (§49.3, §52.44, R-040, R-042) using `fuel-evaporation.json`.
     *
     * - Standard per-turn ($hotWeather = false): Axis 6%, CW 9% (Sep 1940..Aug 1941 inclusive) / 6% after.
     *   Applies to dumps, convoys, AND units' own tanks/water; sea convoys exempt. Rounds DOWN.
     * - Hot weather ($hotWeather = true): 5% both sides, rounds DOWN, dumps & convoys ONLY (spares units' tanks & sea convoys).
     *
     * @return array<int, array<string, mixed>>
     */
    public function applyFuelEvaporation(GameState $state, DataLoader $data, bool $hotWeather = false): array
    {
        $arr = self::readState($state);
        if (!($arr['rules_options']['full_logistics'] ?? true)) {
            return [];
        }

        $evapTable = $data->table('fuel-evaporation');
        $rates = [];
        foreach (($evapTable['rows'] ?? []) as $row) {
            $rates[(string) ($row['id'] ?? '')] = (int) ($row['percent'] ?? 0);
        }

        $standardPct = $rates['standard'] ?? 6;
        $cwEarlyPct = $rates['commonwealth-1940-41'] ?? 9;
        $hotPct = $rates['hot-weather'] ?? 5;

        $turn = (int) ($arr['turn'] ?? 1);
        $isCwLeakyPeriod = $this->isCwLeakyContainerTurn($turn, $data);

        $pctForSide = static function (string $side) use ($hotWeather, $hotPct, $standardPct, $cwEarlyPct, $isCwLeakyPeriod): int {
            if ($hotWeather) {
                return $hotPct;
            }
            if ($side === 'cw' && $isCwLeakyPeriod) {
                return $cwEarlyPct;
            }
            return $standardPct;
        };

        $totalFuelLost = ['axis' => 0.0, 'cw' => 0.0];
        $totalWaterLost = ['axis' => 0.0, 'cw' => 0.0];

        // 1. Supply dumps (exclude dummy dumps & unlimited boxes)
        if (isset($arr['logistics']['dumps']) && is_array($arr['logistics']['dumps'])) {
            foreach ($arr['logistics']['dumps'] as $dumpId => &$dump) {
            if (($dump['type'] ?? 'real') === 'dummy') {
                continue;
            }
            $side = (string) ($dump['side'] ?? 'cw');
            $hex = (string) ($dump['hex'] ?? '');
            if ($this->isUnlimitedSupplyLocation($arr, $hex, $side)) {
                continue;
            }
            $pct = $pctForSide($side);
            $fuel = (float) ($dump['fuel'] ?? 0.0);
            $fuelLoss = floor($fuel * $pct / 100.0);
            if ($fuelLoss > 0.0) {
                $dump['fuel'] = max(0.0, $fuel - $fuelLoss);
                $totalFuelLost[$side] = ($totalFuelLost[$side] ?? 0.0) + $fuelLoss;
            }
            // §52.44: water stored in dumps evaporates at same rate as fuel
            $water = (float) ($dump['water'] ?? 0.0);
            $waterLoss = floor($water * $pct / 100.0);
            if ($waterLoss > 0.0) {
                $dump['water'] = max(0.0, $water - $waterLoss);
                $totalWaterLost[$side] = ($totalWaterLost[$side] ?? 0.0) + $waterLoss;
            }
            }
            unset($dump);
        }

        // 2. Truck convoys on land (sea convoys are exempt per R-042)
        if (isset($arr['logistics']['convoys']) && is_array($arr['logistics']['convoys'])) {
            foreach ($arr['logistics']['convoys'] as $convoyId => &$convoy) {
            $side = (string) ($convoy['side'] ?? 'cw');
            $pct = $pctForSide($side);
            $fuel = (float) ($convoy['cargo']['fuel'] ?? 0.0);
            $fuelLoss = floor($fuel * $pct / 100.0);
            if ($fuelLoss > 0.0) {
                $convoy['cargo']['fuel'] = max(0.0, $fuel - $fuelLoss);
                $totalFuelLost[$side] = ($totalFuelLost[$side] ?? 0.0) + $fuelLoss;
            }
            $water = (float) ($convoy['cargo']['water'] ?? 0.0);
            $waterLoss = floor($water * $pct / 100.0);
            if ($waterLoss > 0.0) {
                $convoy['cargo']['water'] = max(0.0, $water - $waterLoss);
                $totalWaterLost[$side] = ($totalWaterLost[$side] ?? 0.0) + $waterLoss;
            }
            }
            unset($convoy);
        }

        // 3. Units' own tanks & water (§49.3 / R-040: standard per-turn applies; hot-weather SPARES unit tanks!)
        if (!$hotWeather && isset($arr['units']) && is_array($arr['units'])) {
            foreach ($arr['units'] as $uid => &$unit) {
                if (($unit['hex'] ?? null) === null) {
                    continue;
                }
                if (in_array((string) ($unit['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
                    continue;
                }
                $side = (string) ($unit['side'] ?? 'cw');
                $pct = $pctForSide($side);
                $fuel = (float) ($unit['supplies']['fuel'] ?? 0.0);
                $fuelLoss = floor($fuel * $pct / 100.0);
                if ($fuelLoss > 0.0) {
                    $unit['supplies']['fuel'] = max(0.0, $fuel - $fuelLoss);
                    $totalFuelLost[$side] = ($totalFuelLost[$side] ?? 0.0) + $fuelLoss;
                }
                $water = (float) ($unit['supplies']['water'] ?? 0.0);
                $waterLoss = floor($water * $pct / 100.0);
                if ($waterLoss > 0.0) {
                    $unit['supplies']['water'] = max(0.0, $water - $waterLoss);
                    $totalWaterLost[$side] = ($totalWaterLost[$side] ?? 0.0) + $waterLoss;
                }
            }
            unset($unit);
        }

        $logEntry = [
            'turn' => $turn,
            'opstage' => (int) ($arr['opstage'] ?? 1),
            'kind' => $hotWeather ? 'hot_weather' : 'game_turn',
            'rates' => ['axis' => $pctForSide('axis'), 'cw' => $pctForSide('cw')],
            'fuel_lost' => $totalFuelLost,
            'water_lost' => $totalWaterLost,
        ];
        $arr['logistics']['evaporation_log'][] = $logEntry;

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                'system',
                $hotWeather ? '29.34/49.3' : '49.3',
                sprintf(
                    '%s evaporation: Axis -%dF/-%dW (%d%%), CW -%dF/-%dW (%d%%).',
                    $hotWeather ? 'Hot weather' : 'Game-Turn',
                    (int) $totalFuelLost['axis'],
                    (int) $totalWaterLost['axis'],
                    $pctForSide('axis'),
                    (int) $totalFuelLost['cw'],
                    (int) $totalWaterLost['cw'],
                    $pctForSide('cw')
                ),
                $hotWeather ? 'hot_weather_evaporation' : 'turn_fuel_evaporation',
                null,
                $logEntry,
                $logEntry
            ),
        ];

        self::writeState($state, $arr);
        return $events;
    }

    // =========================================================================
    // §§50-51 AMMUNITION & STORES
    // =========================================================================

    /**
     * Reads `ammunition-consumption.json` (Logistics Game played mode) for action ammo cost.
     */
    public function calculateAmmoCost(string $action, int $strengthPoints, DataLoader $data): float
    {
        if ($strengthPoints <= 0) {
            return 0.0;
        }
        $table = $data->table('ammunition-consumption');
        $normalized = match (strtolower($action)) {
            'attack_barrage', 'barrage', 'flak' => 'barrage',
            'attack_anti_armor', 'anti_armor', 'anti-armour', 'anti-armor' => 'anti-armour',
            'attack_close_assault', 'close_assault', 'close-assault', 'assault' => 'close-assault',
            'anti-air', 'aa' => 'anti-air',
            'rearm-squadron-tacair' => 'rearm-squadron-tacair',
            'rearm-plane-bombs-torpedoes-mines' => 'rearm-plane-bombs-torpedoes-mines',
            default => strtolower($action),
        };

        foreach (($table['rows'] ?? []) as $row) {
            if (($row['mode'] ?? '') === 'played' && ($row['action'] ?? '') === $normalized) {
                $perSp = is_numeric($row['ammo'] ?? null) ? (float) $row['ammo'] : 1.0;
                return $perSp * $strengthPoints;
            }
        }

        // Standard fallback per §50.2
        $fallback = match ($normalized) {
            'barrage' => 4.0,
            'anti-armour' => 3.0,
            'close-assault', 'anti-air' => 2.0,
            default => 1.0,
        };
        return $fallback * $strengthPoints;
    }

    /**
     * Consumes ammunition for combat action (§50.12-50.15, R-050).
     *
     * @return array{ok: bool, ammo_spent: float, out_of_ammo: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function consumeAmmunition(GameState $state, DataLoader $data, string $unitId, string $action, ?int $strengthPoints = null): array
    {
        $arr = self::readState($state);
        if (!($arr['rules_options']['full_logistics'] ?? true)) {
            return ['ok' => true, 'ammo_spent' => 0.0, 'out_of_ammo' => false, 'events' => [], 'error' => null];
        }
        if (!isset($arr['units'][$unitId])) {
            return ['ok' => false, 'ammo_spent' => 0.0, 'out_of_ammo' => true, 'events' => [], 'error' => "Unknown unit: {$unitId}"];
        }

        $unit = $arr['units'][$unitId];
        $sp = $strengthPoints ?? max(1, (int) ($unit['strength_points'] ?? 1));
        $needed = $this->calculateAmmoCost($action, $sp, $data);
        $hex = (string) ($unit['hex'] ?? '');
        $side = (string) ($unit['side'] ?? 'cw');

        if ($this->isUnlimitedSupplyLocation($arr, $hex, $side)) {
            return ['ok' => true, 'ammo_spent' => $needed, 'out_of_ammo' => false, 'events' => [], 'error' => null];
        }

        $dumpAmmo = $this->hexDumpSupply($arr, $hex, 'ammo');
        $unitAmmo = (float) ($unit['supplies']['ammo'] ?? 0.0);
        if (($dumpAmmo + $unitAmmo) + 1e-6 < $needed) {
            $outOfAmmo = ($dumpAmmo + $unitAmmo) <= 0.0;
            $arr['units'][$unitId]['out_of_ammo'] = $outOfAmmo;
            self::writeState($state, $arr);
            return [
                'ok' => false,
                'ammo_spent' => 0.0,
                'out_of_ammo' => $outOfAmmo,
                'events' => [],
                'error' => "Unit {$unitId} lacks ammunition for {$action}: needs {$needed}, available " . ($dumpAmmo + $unitAmmo) . " (§50.12).",
            ];
        }

        $rem = $needed;
        if ($dumpAmmo > 0.0) {
            $rem -= $this->deductFromHexDumps($arr, $hex, 'ammo', $rem);
        }
        if ($rem > 0.0) {
            $arr['units'][$unitId]['supplies']['ammo'] = max(0.0, $unitAmmo - $rem);
        }
        $leftAfter = $this->hexDumpSupply($arr, $hex, 'ammo') + (float) ($arr['units'][$unitId]['supplies']['ammo'] ?? 0.0);
        $arr['units'][$unitId]['out_of_ammo'] = ($leftAfter <= 0.0);

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                $unitId,
                '50.13',
                "Unit {$unitId} expended {$needed} Ammo Points for {$action} ({$sp} SP).",
                'combat_ammo_expenditure',
                ['ammo' => $unitAmmo],
                ['ammo' => (float) ($arr['units'][$unitId]['supplies']['ammo'] ?? 0.0)],
                ['unit_id' => $unitId, 'action' => $action, 'sp' => $sp, 'ammo_spent' => $needed]
            ),
        ];

        self::writeState($state, $arr);
        return ['ok' => true, 'ammo_spent' => $needed, 'out_of_ammo' => ($leftAfter <= 0.0), 'events' => $events, 'error' => null];
    }

    /**
     * Computes usable share of captured enemy supplies (§50.16, §51.16, R-051).
     */
    public function captureSupplies(string $supplyType, float $amount): float
    {
        if ($amount <= 0.0) {
            return 0.0;
        }
        return match (strtolower($supplyType)) {
            'ammo' => (float) ceil($amount / 3.0),
            'stores' => (float) ceil($amount / 2.0),
            default => $amount, // Fuel & water 100% usable (§49.19)
        };
    }

    /**
     * Game-Turn Stores Expenditure (§51, R-052, R-053) + Prisoner upkeep.
     *
     * @param string[] $halfRationUnitIds
     * @return array<int, array<string, mixed>>
     */
    public function processStoresExpenditure(GameState $state, DataLoader $data, MapGraph $map, array $halfRationUnitIds = []): array
    {
        $arr = self::readState($state);
        if (!($arr['rules_options']['full_logistics'] ?? true)) {
            return [];
        }

        $events = [];

        // 1. Prisoners fed FIRST (§51.12 / R-053: 1 store per 5 prisoner points rounded up, from nearest dump)
        $events = array_merge($events, $this->feedPrisonersInternal($arr, $map));

        // 2. Active on-map units (§51.11, §51.21-51.23, §52.3)
        if (!isset($arr['units']) || !is_array($arr['units'])) {
            $arr['units'] = [];
        }
        // §51.23: a hex whose dumps cannot cover full rations puts its units on half, so everybody eats.
        $hexShortfall = [];
        foreach ($arr['units'] as $unit) {
            $hex = (string) ($unit['hex'] ?? '');
            $uType = strtolower((string) ($unit['unit_type'] ?? ''));
            if ($hex === '' || $uType === 'commander'
                || in_array((string) ($unit['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
                continue;
            }
            $full = in_array($uType, ['hq', 'engineer'], true) ? 1.0 : max(1.0, (int) ($unit['strength_points'] ?? 0) * 4.0);
            $hexShortfall[$hex] = ($hexShortfall[$hex] ?? -$this->hexDumpSupply($arr, $hex, 'stores'))
                + max(0.0, $full - (float) ($unit['supplies']['stores'] ?? 0.0));
        }

        foreach ($arr['units'] as $uid => &$unit) {
            $hex = (string) ($unit['hex'] ?? '');
            if ($hex === '' || in_array((string) ($unit['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
                continue;
            }
            $side = (string) ($unit['side'] ?? 'cw');
            $hexInfo = $map->hex($hex);
            $terrain = strtolower((string) ($hexInfo['terrain'] ?? ''));

            // §52.3: Oases provide free ordinary stores upkeep
            if ($terrain === 'oasis' || $this->isUnlimitedSupplyLocation($arr, $hex, $side)) {
                $unit['unfed_turns'] = 0;
                $unit['half_rations'] = false;
                continue;
            }

            $uType = strtolower((string) ($unit['unit_type'] ?? ''));
            $sp = max(0, (int) ($unit['strength_points'] ?? 0));

            // Exempt commanders (e.g. Rommel) and 0-SP non-combat markers from stores starvation attrition
            if ($uType === 'commander' || $uid === 'unit:de:rommel') {
                $unit['unfed_turns'] = 0;
                $unit['half_rations'] = false;
                continue;
            }

            $availDump = $this->hexDumpSupply($arr, $hex, 'stores');
            $availUnit = (float) ($unit['supplies']['stores'] ?? 0.0);
            $isHalfRation = false;

            if (in_array($uType, ['hq', 'engineer'], true)) {
                $needed = 1.0;
            } else {
                $isHalfRation = in_array($uid, $halfRationUnitIds, true)
                    || (($hexShortfall[$hex] ?? 0.0) > 1e-6 && $availUnit + 1e-6 < $sp * 4.0);
                $rate = $isHalfRation ? 2.0 : 4.0;
                $needed = max(1.0, $sp * $rate);
            }

            if (($availDump + $availUnit) + 1e-6 >= $needed) {
                $rem = $needed;
                if ($availDump > 0.0) {
                    $rem -= $this->deductFromHexDumps($arr, $hex, 'stores', $rem);
                }
                if ($rem > 0.0) {
                    $unit['supplies']['stores'] = max(0.0, $availUnit - $rem);
                }
                $unit['unfed_turns'] = 0;
                $unit['half_rations'] = $isHalfRation;
            } else {
                // Unfed unit (§51.21-51.22, R-052)
                $unfed = (int) ($unit['unfed_turns'] ?? 0) + 1;
                $unit['unfed_turns'] = $unfed;
                $unit['half_rations'] = false;
                $prevCoh = (int) ($unit['cohesion'] ?? 0);
                $unit['cohesion'] = $prevCoh - 1;

                $attritionLost = 0;
                $eliminated = false;
                // R-052: even consecutive unfed turns lose (unfed)% of infantry-type SP, rounded to nearest
                if ($unfed >= 2 && ($unfed % 2) === 0 && (string) ($unit['unit_class'] ?? '') === 'infantry' && $sp > 0 && !in_array($uType, ['hq', 'commander'], true)) {
                    $pct = (float) $unfed; // 2% at 2, 4% at 4, 6% at 6...
                    $attritionLost = (int) round($sp * ($pct / 100.0));
                    if ($attritionLost > 0) {
                        $eliminated = $this->applyInfantryLoss($unit, $attritionLost);
                    }
                }

                $events[] = self::makeEvent(
                    $arr,
                    'logistics',
                    $uid,
                    '51.21',
                    "Unit {$uid} unfed (turn {$unfed}): cohesion {$prevCoh} -> {$unit['cohesion']}" . ($attritionLost > 0 ? ", attrition -{$attritionLost} SP." : '.'),
                    'stores_shortage',
                    ['cohesion' => $prevCoh, 'strength_points' => $sp],
                    ['cohesion' => $unit['cohesion'], 'strength_points' => (int) ($unit['strength_points'] ?? 0)],
                    ['unit_id' => $uid, 'unfed_turns' => $unfed, 'attrition_lost' => $attritionLost]
                );
                if ($eliminated) {
                    $events[] = self::makeEvent(
                        $arr,
                        'logistics',
                        $uid,
                        '51.22',
                        "Unit {$uid} eliminated by starvation attrition at {$hex}.",
                        'unit_eliminated',
                        ['hex' => $hex, 'status' => 'active'],
                        ['hex' => null, 'status' => 'eliminated'],
                        ['unit_id' => $uid, 'hex' => $hex, 'reason' => 'stores_attrition']
                    );
                }
            }
        }
        unset($unit);

        self::writeState($state, $arr);
        return $events;
    }

    // =========================================================================
    // §52 WATER, WELLS, PIPELINES & ITALIAN PASTA RULE (§52.6)
    // =========================================================================

    /**
     * Draws water from a well/oasis/major city/pipeline (§52.11-52.15, R-020).
     *
     * @return array{ok: bool, water_drawn: float, depleted: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function drawWaterFromWell(GameState $state, DataLoader $data, MapGraph $map, string $unitId, string $hex): array
    {
        $arr = self::readState($state);
        if (!isset($arr['units'][$unitId])) {
            return ['ok' => false, 'water_drawn' => 0.0, 'depleted' => false, 'events' => [], 'error' => "Unknown unit: {$unitId}"];
        }
        $unit = $arr['units'][$unitId];
        if ((string) ($unit['hex'] ?? '') !== $hex) {
            return ['ok' => false, 'water_drawn' => 0.0, 'depleted' => false, 'events' => [], 'error' => 'Unit must occupy the well hex (§52.12).'];
        }

        $side = (string) ($unit['side'] ?? 'cw');
        $arr['units'][$unitId]['cpa_used'] = (float) ($unit['cpa_used'] ?? 0.0) + 1.0;

        // Unlimited sources: major city, oasis, pipeline, working CW railway
        $hexInfo = $map->hex($hex);
        $terrain = strtolower((string) ($hexInfo['terrain'] ?? ''));
        $settlement = strtolower((string) ($hexInfo['settlement'] ?? ''));
        if (
            $terrain === 'oasis'
            || $settlement === 'major-city'
            || $this->isHexPipelineSupplied($state, $map, $hex, $side)
            || $this->isUnlimitedSupplyLocation($arr, $hex, $side)
        ) {
            $cap = max(100.0, (float) ($unit['supply_caps']['water'] ?? 100.0));
            $arr['units'][$unitId]['supplies']['water'] = $cap;
            $events = [
                self::makeEvent($arr, 'logistics', $unitId, '52.13', "Unit {$unitId} drew unlimited water at {$hex}.", 'water_draw'),
            ];
            self::writeState($state, $arr);
            return ['ok' => true, 'water_drawn' => $cap, 'depleted' => false, 'events' => $events, 'error' => null];
        }

        // Village (town) or bir well
        $sourceKind = match ($settlement) {
            'village', 'town' => 'town',
            'bir' => 'bir',
            default => null,
        };
        if ($sourceKind === null && isset($arr['logistics']['wells'][$hex])) {
            $sourceKind = (string) ($arr['logistics']['wells'][$hex]['kind'] ?? 'bir');
        }
        if ($sourceKind === null) {
            return ['ok' => false, 'water_drawn' => 0.0, 'depleted' => false, 'events' => [], 'error' => "Hex {$hex} has no well (§52.11)."];
        }

        $well = $arr['logistics']['wells'][$hex] ?? ['status' => 'working', 'capacity' => 0.0, 'kind' => $sourceKind];
        $stageKey = ($arr['turn'] ?? 1) . ':' . ($arr['opstage'] ?? 1);
        if (($well['last_drawn_stage'] ?? '') === $stageKey) {
            return ['ok' => false, 'water_drawn' => 0.0, 'depleted' => false, 'events' => [], 'error' => "Well at {$hex} already drawn this Operations Stage (R-020)."];
        }
        if (($well['status'] ?? 'working') !== 'working') {
            $well['revealed'] = true;
            $arr['logistics']['wells'][$hex] = $well;
            self::writeState($state, $arr);
            return ['ok' => false, 'water_drawn' => 0.0, 'depleted' => ($well['status'] === 'dry'), 'events' => [], 'error' => "Well at {$hex} is {$well['status']} (§52.14)."];
        }

        $table = $data->table('water-availability');
        $die = self::rollD6($arr);
        $points = 100.0;
        $depletionCheck = false;
        foreach (($table['rows'] ?? []) as $row) {
            if (($row['source'] ?? '') === $sourceKind) {
                foreach (($row['results'] ?? []) as $res) {
                    if ((int) ($res['die'] ?? 0) === $die) {
                        $points = (float) ($res['points'] ?? 100.0);
                        $depletionCheck = (bool) ($res['depletion_check'] ?? false);
                        break 2;
                    }
                }
            }
        }

        $depleted = false;
        if ($depletionCheck) {
            $depRoll = self::rollD6($arr);
            if ($depRoll === 1) {
                $depleted = true;
                $well['status'] = 'dry';
                $well['revealed'] = false; // Secret until enemy pays CP to draw (§52.14)
            }
        }

        $well['last_drawn_stage'] = $stageKey;
        $well['capacity'] = $points;
        $arr['logistics']['wells'][$hex] = $well;
        $arr['units'][$unitId]['supplies']['water'] = (float) ($arr['units'][$unitId]['supplies']['water'] ?? 0.0) + $points;

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                $unitId,
                '52.13',
                "Unit {$unitId} drew {$points} Water Points from {$sourceKind} well at {$hex} (die={$die}" . ($depleted ? ', DEPLETED' : '') . ').',
                'well_water_draw',
                null,
                ['water' => $points, 'depleted' => $depleted]
            ),
        ];

        self::writeState($state, $arr);
        return ['ok' => true, 'water_drawn' => $points, 'depleted' => $depleted, 'events' => $events, 'error' => null];
    }

    /**
     * Poison a village/bir well (§52.16, `well-poisoning.json`: 1 CP, 1 on 1d6).
     *
     * @return array{ok: bool, poisoned: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function poisonWell(GameState $state, DataLoader $data, MapGraph $map, string $unitId, string $hex): array
    {
        $arr = self::readState($state);
        if (!isset($arr['units'][$unitId]) || (string) ($arr['units'][$unitId]['hex'] ?? '') !== $hex) {
            return ['ok' => false, 'poisoned' => false, 'events' => [], 'error' => 'Unit must be in the well hex (§52.16).'];
        }
        $hexInfo = $map->hex($hex);
        $settlement = strtolower((string) ($hexInfo['settlement'] ?? ''));
        if ($settlement === 'major-city' || strtolower((string) ($hexInfo['terrain'] ?? '')) === 'oasis') {
            return ['ok' => false, 'poisoned' => false, 'events' => [], 'error' => 'Major cities and oases cannot be poisoned (§52.16).'];
        }

        $table = $data->table('well-poisoning');
        $successOn = [1];
        $cpCost = 1;
        foreach (($table['rows'] ?? []) as $row) {
            if (($row['attempt'] ?? '') === 'poison') {
                $successOn = $row['success_on'] ?? [1];
                $cpCost = (int) ($row['cp'] ?? 1);
            }
        }

        $arr['units'][$unitId]['cpa_used'] = (float) ($arr['units'][$unitId]['cpa_used'] ?? 0.0) + $cpCost;
        $die = self::rollD6($arr);
        $poisoned = in_array($die, $successOn, true);

        $well = $arr['logistics']['wells'][$hex] ?? ['status' => 'working', 'capacity' => 0.0];
        if ($poisoned) {
            $well['status'] = 'poisoned';
            $well['revealed'] = false;
        }
        $arr['logistics']['wells'][$hex] = $well;

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                $unitId,
                '52.16',
                "Unit {$unitId} attempted to poison well at {$hex} (die={$die}): " . ($poisoned ? 'POISONED.' : 'failed.'),
                'well_poison'
            ),
        ];

        self::writeState($state, $arr);
        return ['ok' => true, 'poisoned' => $poisoned, 'events' => $events, 'error' => null];
    }

    /**
     * Sweeten a poisoned well (§52.17, R-021, `well-poisoning.json`: 5 CP, 1-3 on 1d6).
     *
     * @return array{ok: bool, sweetened: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function sweetenWell(GameState $state, DataLoader $data, string $unitId, string $hex): array
    {
        $arr = self::readState($state);
        if (!isset($arr['units'][$unitId]) || (string) ($arr['units'][$unitId]['hex'] ?? '') !== $hex) {
            return ['ok' => false, 'sweetened' => false, 'events' => [], 'error' => 'Unit must be in the well hex (§52.17).'];
        }
        $well = $arr['logistics']['wells'][$hex] ?? null;
        if ($well === null || ($well['status'] ?? '') !== 'poisoned') {
            return ['ok' => false, 'sweetened' => false, 'events' => [], 'error' => 'Well is not poisoned.'];
        }

        $stageKey = ($arr['turn'] ?? 1) . ':' . ($arr['opstage'] ?? 1);
        if (($well['sweeten_stage'] ?? '') === $stageKey && ($well['sweeten_unit'] ?? '') !== $unitId) {
            return ['ok' => false, 'sweetened' => false, 'events' => [], 'error' => 'Only one unit per well per Operations Stage may attempt sweetening (R-021).'];
        }

        $unit = $arr['units'][$unitId];
        $cpaUsed = (float) ($unit['cpa_used'] ?? 0.0);
        $cpaBase = (int) ($unit['cpa_base'] ?? 10);
        if ($cpaUsed + 5.0 > $cpaBase) {
            return ['ok' => false, 'sweetened' => false, 'events' => [], 'error' => 'Unit cannot exceed CPA while sweetening a well (§52.17).'];
        }

        $arr['units'][$unitId]['cpa_used'] = $cpaUsed + 5.0;
        $well['sweeten_stage'] = $stageKey;
        $well['sweeten_unit'] = $unitId;

        $die = self::rollD6($arr);
        $sweetened = ($die >= 1 && $die <= 3);
        if ($sweetened) {
            $well['status'] = 'working';
        }
        $arr['logistics']['wells'][$hex] = $well;

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                $unitId,
                '52.17',
                "Unit {$unitId} attempted to sweeten well at {$hex} (die={$die}): " . ($sweetened ? 'CLEAN.' : 'still poisoned.'),
                'well_sweeten'
            ),
        ];

        self::writeState($state, $arr);
        return ['ok' => true, 'sweetened' => $sweetened, 'events' => $events, 'error' => null];
    }

    /**
     * Checks if a hex receives working pipeline water (§52.21-52.25, R-061).
     */
    public function isHexPipelineSupplied(GameState $state, MapGraph $map, string $hex, string $side): bool
    {
        $arr = self::readState($state);
        $damaged = array_flip($arr['logistics']['pipeline']['damaged_hexes'] ?? []);
        if (isset($damaged[$hex])) {
            return false;
        }
        $builtHexes = $arr['logistics']['pipeline']['hexes'] ?? [];
        if (in_array($hex, $builtHexes, true)) {
            // Check unbroken chain back to major city or pipeline start (§52.25 / R-061)
            $endHex = (string) ($arr['logistics']['pipeline']['end_hex'] ?? '');
            if ($endHex === '' || !isset($damaged[$hex])) {
                return true;
            }
        }
        // Commonwealth working railway acts as pipeline (§52.23)
        if ($side === 'cw') {
            $railDamaged = array_flip($arr['logistics']['railroad']['damaged_hexes'] ?? []);
            $cwRailHexes = $arr['logistics']['railroad']['cw_hexes'] ?? [];
            if (in_array($hex, $cwRailHexes, true) && !isset($railDamaged[$hex])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Processes Operations Stage water consumption, dehydration penalties, and the §52.6 Italian Pasta Rule!
     *
     * @return array<int, array<string, mixed>>
     */
    public function processWaterAndPasta(GameState $state, DataLoader $data, MapGraph $map, bool $forcePastaDue = false): array
    {
        $arr = self::readState($state);
        if (!($arr['rules_options']['full_logistics'] ?? true)) {
            return [];
        }

        $events = [];
        $waterMult = max(1, (int) ($arr['weather']['water_mult'] ?? 1));
        $pastaEnabled = (bool) ($arr['rules_options']['pasta_rule'] ?? true);
        $turn = (int) ($arr['turn'] ?? 1);
        $opstage = (int) ($arr['opstage'] ?? 1);

        // Prisoners need 1 store per 5 pts every OpStage (R-053)
        if ($opstage > 1) {
            $events = array_merge($events, $this->feedPrisonersInternal($arr, $map));
        }

        if (!isset($arr['units']) || !is_array($arr['units'])) {
            $arr['units'] = [];
        }
        foreach ($arr['units'] as $uid => &$unit) {
            $hex = (string) ($unit['hex'] ?? '');
            if ($hex === '' || in_array((string) ($unit['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
                continue;
            }

            $side = (string) ($unit['side'] ?? 'cw');
            $nation = strtolower((string) ($unit['nation'] ?? ($side === 'cw' ? 'cw' : 'it')));
            $unitType = strtolower((string) ($unit['unit_type'] ?? 'infantry'));
            $unitClass = strtolower((string) ($unit['unit_class'] ?? 'infantry'));
            $echelon = strtolower((string) ($unit['echelon'] ?? 'battalion'));
            $sp = max(0, (int) ($unit['strength_points'] ?? 0));
            $spentCpa = ((float) ($unit['cpa_used'] ?? 0.0) > 0.0) || !empty($unit['moved_this_stage']);

            // Exempt commanders (e.g. unit:de:rommel) from water dehydration elimination!
            if ($unitType === 'commander' || $uid === 'unit:de:rommel') {
                $unit['water_shortage_stages'] = 0;
                $unit['dehydrated'] = false;
                continue;
            }

            // Base water need (§52.41-52.43, R-022)
            $trucksTotal = (int) ($unit['trucks_assigned']['light'] ?? 0)
                + (int) ($unit['trucks_assigned']['medium'] ?? 0)
                + (int) ($unit['trucks_assigned']['heavy'] ?? 0);

            $baseWater = 0.0;
            if ($unitType === 'hq' && $sp <= 0) {
                $baseWater = $trucksTotal > 0 && $spentCpa ? (float) $trucksTotal : 0.0;
            } elseif ($unitClass === 'infantry' && empty($unit['motorized'])) {
                $baseWater = $sp > 0 ? 1.0 : 0.0; // Infantry battalion or company: 1 WP per stage
            } else {
                // Vehicles, guns (R-022), motorized units & trucks: 1 WP per SP/truck ONLY if CPA spent (§52.42)
                // A motorised HQ or engineer unit has no infantry battalion, so it drinks only when it moves.
                if ($unitClass === 'infantry' && $sp > 0 && ($spentCpa || !in_array($unitType, ['hq', 'engineer'], true))) {
                    $baseWater += 1.0;
                }
                if ($spentCpa) {
                    $baseWater += ($unitClass !== 'infantry' ? $sp : 0) + $trucksTotal;
                }
            }
            $waterNeeded = $baseWater * $waterMult;

            // §52.6 Italian Pasta Rule (R-060): 1 extra Water Point once per Game-Turn (OpStage 1 or while pasta_fed === false)
            $isItalianBattalion = $pastaEnabled && $nation === 'it' && $sp > 0 && in_array($echelon, ['battalion', 'regiment'], true) && !in_array($unitType, ['hq', 'commander'], true);
            $pastaDue = $isItalianBattalion && ($forcePastaDue || $opstage === 1 || !($unit['pasta_fed'] ?? true));
            $pastaWater = $pastaDue ? 1.0 : 0.0;

            $hexInfo = $map->hex($hex);
            $terrain = strtolower((string) ($hexInfo['terrain'] ?? ''));
            $settlement = strtolower((string) ($hexInfo['settlement'] ?? ''));
            $hasUnlimitedWater = ($terrain === 'oasis')
                || ($settlement === 'major-city')
                || $this->isUnlimitedSupplyLocation($arr, $hex, $side)
                || $this->isHexPipelineSupplied($state, $map, $hex, $side);

            // Step A: Regular water consumption (R-062: must be in unit's own hex)
            $waterMet = true;
            if ($waterNeeded > 0.0 && !$hasUnlimitedWater) {
                $availDump = $this->hexDumpSupply($arr, $hex, 'water');
                $availUnit = (float) ($unit['supplies']['water'] ?? 0.0);
                if (($availDump + $availUnit) + 1e-6 >= $waterNeeded) {
                    $rem = $waterNeeded;
                    if ($availDump > 0.0) {
                        $rem -= $this->deductFromHexDumps($arr, $hex, 'water', $rem);
                    }
                    if ($rem > 0.0) {
                        $unit['supplies']['water'] = max(0.0, $availUnit - $rem);
                    }
                } else {
                    $waterMet = false;
                }
            }

            if ($waterMet) {
                $unit['water_shortage_stages'] = 0;
                $unit['dehydrated'] = false;
            } else {
                $shortStages = (int) ($unit['water_shortage_stages'] ?? 0) + 1;
                $unit['water_shortage_stages'] = $shortStages;
                $unit['dehydrated'] = true;
                $prevCoh = (int) ($unit['cohesion'] ?? 0);
                $unit['cohesion'] = $prevCoh - 1;
                $spLost = 0;
                $eliminated = false;

                // §52.53: Infantry on foot (with SP > 0, never commander/HQ/0-SP non-combat) loses 1 TOE SP per dry stage after the first
                if ($unitClass === 'infantry' && empty($unit['motorized']) && $sp > 0 && !in_array($unitType, ['commander', 'hq', 'raider', 'recovery', 'sgsu'], true) && $shortStages >= 2) {
                    $spLost = 1;
                    $eliminated = $this->applyInfantryLoss($unit, 1);
                }

                $events[] = self::makeEvent(
                    $arr,
                    'logistics',
                    $uid,
                    $unitClass === 'infantry' ? '52.52' : '52.51',
                    "Unit {$uid} dehydrated (stage {$shortStages}, needed {$waterNeeded} WP): cohesion {$prevCoh} -> {$unit['cohesion']}" . ($spLost > 0 ? ', -1 SP.' : '.'),
                    'water_dehydration',
                    ['cohesion' => $prevCoh, 'water_shortage_stages' => $shortStages - 1],
                    ['cohesion' => $unit['cohesion'], 'water_shortage_stages' => $shortStages],
                    ['unit_id' => $uid, 'water_needed' => $waterNeeded, 'sp_lost' => $spLost]
                );

                if ($eliminated) {
                    $events[] = self::makeEvent(
                        $arr,
                        'logistics',
                        $uid,
                        '52.53',
                        "Unit {$uid} eliminated by dehydration at {$hex}.",
                        'unit_eliminated',
                        ['hex' => $hex, 'status' => 'active'],
                        ['hex' => null, 'status' => 'eliminated'],
                        ['unit_id' => $uid, 'hex' => $hex, 'reason' => 'dehydration']
                    );
                }
            }

            // Step B: §52.6 Italian Pasta Water Point!
            if ($pastaDue) {
                $pastaMet = false;
                if ($hasUnlimitedWater) {
                    $pastaMet = true;
                } else {
                    $availDump = $this->hexDumpSupply($arr, $hex, 'water');
                    $availUnit = (float) ($unit['supplies']['water'] ?? 0.0);
                    if (($availDump + $availUnit) + 1e-6 >= $pastaWater) {
                        $rem = $pastaWater;
                        if ($availDump > 0.0) {
                            $rem -= $this->deductFromHexDumps($arr, $hex, 'water', $rem);
                        }
                        if ($rem > 0.0) {
                            $unit['supplies']['water'] = max(0.0, $availUnit - $rem);
                        }
                        $pastaMet = true;
                    }
                }

                if ($pastaMet) {
                    $wasUnfed = !($unit['pasta_fed'] ?? true);
                    $unit['pasta_fed'] = true;
                    // §52.6.4 / R-060: restore cohesion on Pasta Point delivery (CPA cap still lasts all turn)
                    if ($wasUnfed && isset($unit['pasta_prev_cohesion'])) {
                        $prevCoh = (int) ($unit['cohesion'] ?? -26);
                        $unit['cohesion'] = (int) $unit['pasta_prev_cohesion'];
                        unset($unit['pasta_prev_cohesion']);
                        $events[] = self::makeEvent(
                            $arr,
                            'logistics',
                            $uid,
                            '52.6',
                            "Italian battalion {$uid} received its Pasta Water Point: cohesion restored {$prevCoh} -> {$unit['cohesion']}.",
                            'italian_pasta_restored',
                            ['cohesion' => $prevCoh, 'pasta_fed' => false],
                            ['cohesion' => $unit['cohesion'], 'pasta_fed' => true]
                        );
                    }
                } else {
                    $unit['pasta_fed'] = false;
                    $unit['pasta_cpa_capped_turn'] = $turn;
                    $prevCoh = (int) ($unit['cohesion'] ?? 0);
                    $collapsed = false;
                    // §52.6.3: At cohesion -10 or lower, missing Pasta Point drops cohesion immediately to -26!
                    if ($prevCoh <= -10 && !isset($unit['pasta_prev_cohesion'])) {
                        $unit['pasta_prev_cohesion'] = $prevCoh;
                        $unit['cohesion'] = -26;
                        $collapsed = true;
                    }
                    $events[] = self::makeEvent(
                        $arr,
                        'logistics',
                        $uid,
                        '52.6',
                        $collapsed
                            ? "Italian battalion {$uid} missed its Pasta Water Point at cohesion {$prevCoh}: immediately disorganized to -26!"
                            : "Italian battalion {$uid} missed its Pasta Water Point: cannot voluntarily exceed CPA for GT {$turn}.",
                        'italian_pasta_shortage',
                        ['cohesion' => $prevCoh, 'pasta_fed' => true],
                        ['cohesion' => (int) ($unit['cohesion'] ?? $prevCoh), 'pasta_fed' => false],
                        ['unit_id' => $uid, 'collapsed_to_minus_26' => $collapsed]
                    );
                }
            }
        }
        unset($unit);

        self::writeState($state, $arr);
        return $events;
    }

    /**
     * Resupplies an active unit's organic water (including §52.6 Italian pasta water!), fuel,
     * stores, and ammo from a friendly real dump stacked with or adjacent to the unit.
     *
     * @return array{ok: bool, drawn: array<string, float>, dump_id: ?string, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function resupplyUnitFromDumps(GameState $state, DataLoader $data, MapGraph $map, string $unitId): array
    {
        $arr = self::readState($state);
        $zeroDrawn = ['water' => 0.0, 'fuel' => 0.0, 'stores' => 0.0, 'ammo' => 0.0];

        if (!isset($arr['units'][$unitId])) {
            return ['ok' => false, 'drawn' => $zeroDrawn, 'dump_id' => null, 'events' => [], 'error' => "Unknown unit: {$unitId}"];
        }
        $unit = $arr['units'][$unitId];
        $hex = (string) ($unit['hex'] ?? '');
        if ($hex === '' || in_array((string) ($unit['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
            return ['ok' => false, 'drawn' => $zeroDrawn, 'dump_id' => null, 'events' => [], 'error' => "Unit {$unitId} is not active on the map."];
        }

        $side = (string) ($unit['side'] ?? 'cw');
        $nation = strtolower((string) ($unit['nation'] ?? ($side === 'cw' ? 'cw' : 'it')));
        $sp = max(0, (int) ($unit['strength_points'] ?? 0));
        $isMotorized = !empty($unit['motorized']) || in_array(strtolower((string) ($unit['unit_class'] ?? '')), ['armor', 'gun', 'truck'], true);

        $fuelCap = $isMotorized ? max((float) ($unit['supply_caps']['fuel'] ?? 40.0), $this->calculateFuelCapacity($unit, $data), 24.0) : 0.0;
        // Moving trucks need 1 Water Point each, doubled in hot weather (§52.42), so a unit must be able to carry that.
        $waterCap = max((float) ($unit['supply_caps']['water'] ?? 30.0), 16.0, $sp * 4.0, ($sp + array_sum($unit['trucks_assigned'] ?? [])) * 2.0);
        $storesCap = max((float) ($unit['supply_caps']['stores'] ?? 36.0), max(24.0, (float) ($sp * 6)));
        $ammoCap = max((float) ($unit['supply_caps']['ammo'] ?? 40.0), max(20.0, (float) ($sp * 4)));

        $caps = [
            'water' => $waterCap,
            'fuel' => $fuelCap,
            'stores' => $storesCap,
            'ammo' => $ammoCap,
        ];

        $events = [];
        $drawn = $zeroDrawn;
        $primaryDumpId = null;

        // Unlimited supply hex (Cairo / Alexandria in Italian campaign / Tripoli) tops off directly
        if ($this->isUnlimitedSupplyLocation($arr, $hex, $side)) {
            foreach ($caps as $k => $cap) {
                $cur = (float) ($unit['supplies'][$k] ?? 0.0);
                $add = max(0.0, $cap - $cur);
                if ($add > 0.0) {
                    $arr['units'][$unitId]['supplies'][$k] = round($cur + $add, 2);
                    $drawn[$k] = round($add, 2);
                }
            }
            $primaryDumpId = 'unlimited:' . $hex;
        } else {
            // Find friendly real dumps in unit's hex first, then adjacent hexes (distance <= 1)
            $candidateDumpIds = [];
            foreach ($arr['logistics']['dumps'] ?? [] as $did => $d) {
                if (($d['side'] ?? '') !== $side || ($d['type'] ?? 'real') === 'dummy') {
                    continue;
                }
                $dHex = (string) ($d['hex'] ?? '');
                if ($dHex === '' || !$map->hasHex($dHex)) {
                    continue;
                }
                $dist = $map->distance($hex, $dHex);
                if ($dist <= 1) {
                    $candidateDumpIds[] = ['id' => (string) $did, 'dist' => $dist];
                }
            }
            if ($candidateDumpIds === []) {
                return ['ok' => false, 'drawn' => $zeroDrawn, 'dump_id' => null, 'events' => [], 'error' => "No friendly real supply dump in or adjacent to {$hex} for {$unitId}."];
            }
            usort($candidateDumpIds, static fn (array $a, array $b): int => $a['dist'] <=> $b['dist']);
            $primaryDumpId = $candidateDumpIds[0]['id'];

            foreach ($caps as $k => $cap) {
                $cur = (float) ($arr['units'][$unitId]['supplies'][$k] ?? 0.0);
                $need = max(0.0, $cap - $cur);
                if ($need <= 0.0) {
                    continue;
                }
                foreach ($candidateDumpIds as $cd) {
                    if ($need <= 1e-6) {
                        break;
                    }
                    $did = $cd['id'];
                    $have = (float) ($arr['logistics']['dumps'][$did][$k] ?? 0.0);
                    $take = min($have, $need);
                    if ($take > 0.0) {
                        $arr['logistics']['dumps'][$did][$k] = max(0.0, round($have - $take, 2));
                        $arr['units'][$unitId]['supplies'][$k] = round((float) ($arr['units'][$unitId]['supplies'][$k] ?? 0.0) + $take, 2);
                        $drawn[$k] = round($drawn[$k] + $take, 2);
                        $need -= $take;
                    }
                }
            }
        }

        // Clear dehydration / out-of-ammo / unfed flags & restore §52.6 Italian pasta cohesion if water delivered!
        $totalDrawn = $drawn['water'] + $drawn['fuel'] + $drawn['stores'] + $drawn['ammo'];
        if ($drawn['water'] > 0.0 || (float) ($arr['units'][$unitId]['supplies']['water'] ?? 0.0) >= 2.0) {
            $arr['units'][$unitId]['dehydrated'] = false;
            $arr['units'][$unitId]['water_shortage_stages'] = 0;

            if ($nation === 'it' && !($arr['units'][$unitId]['pasta_fed'] ?? true) && (float) ($arr['units'][$unitId]['supplies']['water'] ?? 0.0) >= 1.0) {
                $arr['units'][$unitId]['supplies']['water'] = max(0.0, round((float) $arr['units'][$unitId]['supplies']['water'] - 1.0, 2));
                $arr['units'][$unitId]['pasta_fed'] = true;
                if (isset($arr['units'][$unitId]['pasta_prev_cohesion'])) {
                    $prevCoh = (int) ($arr['units'][$unitId]['cohesion'] ?? -26);
                    $arr['units'][$unitId]['cohesion'] = (int) $arr['units'][$unitId]['pasta_prev_cohesion'];
                    unset($arr['units'][$unitId]['pasta_prev_cohesion']);
                    $events[] = self::makeEvent(
                        $arr,
                        'logistics',
                        $unitId,
                        '52.6',
                        "Italian unit {$unitId} drew its Pasta Water Point from {$primaryDumpId}: cohesion restored {$prevCoh} -> {$arr['units'][$unitId]['cohesion']}.",
                        'italian_pasta_restored',
                        ['cohesion' => $prevCoh, 'pasta_fed' => false],
                        ['cohesion' => $arr['units'][$unitId]['cohesion'], 'pasta_fed' => true]
                    );
                }
            }
        }
        if ($drawn['ammo'] > 0.0 && (float) ($arr['units'][$unitId]['supplies']['ammo'] ?? 0.0) > 0.0) {
            $arr['units'][$unitId]['out_of_ammo'] = false;
        }
        if ($drawn['stores'] > 0.0 && (float) ($arr['units'][$unitId]['supplies']['stores'] ?? 0.0) >= max(1.0, (float) ($sp * 4))) {
            $arr['units'][$unitId]['unfed_turns'] = 0;
        }

        if ($totalDrawn <= 0.0) {
            return ['ok' => true, 'drawn' => $drawn, 'dump_id' => $primaryDumpId, 'events' => $events, 'error' => null];
        }

        $events[] = self::makeEvent(
            $arr,
            'logistics',
            $unitId,
            '49.15/52.4',
            sprintf(
                'Unit %s resupplied from %s (+%.1fW/+%.1fF/+%.1fS/+%.1fA).',
                $unitId,
                (string) $primaryDumpId,
                $drawn['water'],
                $drawn['fuel'],
                $drawn['stores'],
                $drawn['ammo']
            ),
            'unit_resupply',
            null,
            ['unit_id' => $unitId, 'dump_id' => $primaryDumpId, 'drawn' => $drawn],
            ['unit_id' => $unitId, 'dump_id' => $primaryDumpId, 'drawn' => $drawn]
        );

        self::writeState($state, $arr);
        return ['ok' => true, 'drawn' => $drawn, 'dump_id' => $primaryDumpId, 'events' => $events, 'error' => null];
    }

    // =========================================================================
    // §§53-54 TRUCKS, CONVOYS, SUPPLY DUMPS & SALT MARSH ABANDONMENT
    // =========================================================================

    /**
     * Creates a real (3 CP + 10 stores) or dummy (2 CP) supply dump (§54.11-54.13, R-018).
     *
     * @return array{ok: bool, dump_id: ?string, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function createDump(GameState $state, DataLoader $data, MapGraph $map, string $unitId, string $hex, bool $dummy = false): array
    {
        $arr = self::readState($state);
        if (!isset($arr['units'][$unitId])) {
            return ['ok' => false, 'dump_id' => null, 'events' => [], 'error' => "Unknown unit: {$unitId}"];
        }
        $unit = $arr['units'][$unitId];
        if ((string) ($unit['hex'] ?? '') !== $hex) {
            return ['ok' => false, 'dump_id' => null, 'events' => [], 'error' => 'Unit must occupy the hex to create a supply dump.'];
        }
        $side = (string) ($unit['side'] ?? 'cw');

        // R-073: Tunis/Tripoli boxes cannot hold dump counters
        if (in_array(strtolower($hex), ['tunis', 'gabes', 'tripoli', 'tripolitania'], true)) {
            return ['ok' => false, 'dump_id' => null, 'events' => [], 'error' => 'Tunis/Tripoli boxes are not supply dumps (R-073).'];
        }

        $cpCost = $dummy ? 2.0 : 3.0;
        if (!$dummy) {
            $availStores = $this->hexDumpSupply($arr, $hex, 'stores') + (float) ($unit['supplies']['stores'] ?? 0.0);
            if ($availStores + 1e-6 < 10.0 && !$this->isUnlimitedSupplyLocation($arr, $hex, $side)) {
                return ['ok' => false, 'dump_id' => null, 'events' => [], 'error' => 'Building a real supply dump requires 10 Stores Points (R-018).'];
            }
            if (!$this->isUnlimitedSupplyLocation($arr, $hex, $side)) {
                $rem = 10.0;
                $rem -= $this->deductFromHexDumps($arr, $hex, 'stores', $rem);
                if ($rem > 0.0) {
                    $arr['units'][$unitId]['supplies']['stores'] = max(0.0, (float) ($unit['supplies']['stores'] ?? 0.0) - $rem);
                }
            }
        }

        $arr['units'][$unitId]['cpa_used'] = (float) ($unit['cpa_used'] ?? 0.0) + $cpCost;
        $caps = $this->dumpCapacityForHex($data, $map, $hex, true);
        $dumpId = 'dump:' . $side . ':' . $hex . ':' . (count($arr['logistics']['dumps'] ?? []) + 1);

        $arr['logistics']['dumps'][$dumpId] = [
            'id' => $dumpId,
            'side' => $side,
            'hex' => $hex,
            'type' => $dummy ? 'dummy' : 'real',
            'constructed' => !$dummy,
            'fuel' => 0.0,
            'water' => 0.0,
            'ammo' => 0.0,
            'stores' => 0.0,
            'max_capacity' => $caps['fuel'] + $caps['ammo'] + $caps['stores'] + $caps['water'],
            'type_caps' => $caps,
            'created_turn' => (int) ($arr['turn'] ?? 1),
        ];

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                $unitId,
                '54.11/R-018',
                sprintf('Created %s supply dump %s at %s (%d CP%s).', $dummy ? 'dummy' : 'real', $dumpId, $hex, (int) $cpCost, $dummy ? '' : ', 10 stores'),
                'create_dump',
                null,
                $arr['logistics']['dumps'][$dumpId]
            ),
        ];

        self::writeState($state, $arr);
        return ['ok' => true, 'dump_id' => $dumpId, 'events' => $events, 'error' => null];
    }

    /**
     * Blowing / demolishing a supply dump (§54.14, §54.17, E-032).
     *
     * @return array{ok: bool, percent_destroyed: int, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function demolishDump(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $unitId,
        string $dumpId,
        int $extraThirds = 0,
        bool $justCaptured = false
    ): array {
        $arr = self::readState($state);
        if (!isset($arr['units'][$unitId])) {
            return ['ok' => false, 'percent_destroyed' => 0, 'events' => [], 'error' => "Unknown unit: {$unitId}"];
        }
        if (!isset($arr['logistics']['dumps'][$dumpId])) {
            return ['ok' => false, 'percent_destroyed' => 0, 'events' => [], 'error' => "Unknown dump: {$dumpId}"];
        }

        $unit = $arr['units'][$unitId];
        $dump = $arr['logistics']['dumps'][$dumpId];

        if (strtolower((string) ($unit['unit_class'] ?? '')) === 'gun') {
            return ['ok' => false, 'percent_destroyed' => 0, 'events' => [], 'error' => 'Gun-class units may not blow a supply dump (§54.14).'];
        }
        if ((string) ($unit['hex'] ?? '') !== (string) ($dump['hex'] ?? '')) {
            return ['ok' => false, 'percent_destroyed' => 0, 'events' => [], 'error' => 'Unit must occupy the dump hex to blow it (§54.14).'];
        }

        $extraThirds = max(0, min(2, $extraThirds));
        $cpaBase = max(1, (int) ($unit['cpa_base'] ?? 10));
        $thirdCp = (int) ceil($cpaBase / 3.0);
        $cpCost = min($cpaBase, $thirdCp * (1 + $extraThirds));
        if ((float) ($unit['cpa_used'] ?? 0.0) + $cpCost > $cpaBase) {
            return ['ok' => false, 'percent_destroyed' => 0, 'events' => [], 'error' => 'Unit may not exceed basic CPA to blow a supply dump (§54.14).'];
        }

        $arr['units'][$unitId]['cpa_used'] = (float) ($unit['cpa_used'] ?? 0.0) + $cpCost;

        // Dummy dump is simply removed
        if (($dump['type'] ?? 'real') === 'dummy') {
            unset($arr['logistics']['dumps'][$dumpId]);
            $events = [self::makeEvent($arr, 'logistics', $unitId, '54.12', "Dummy dump {$dumpId} revealed and removed.", 'dummy_dump_removed')];
            self::writeState($state, $arr);
            return ['ok' => true, 'percent_destroyed' => 100, 'events' => $events, 'error' => null];
        }

        // Compute §54.14 modifiers
        $mod = $extraThirds; // +1 per extra third of CPA
        $echelon = strtolower((string) ($unit['echelon'] ?? ''));
        $sp = (int) ($unit['strength_points'] ?? 0);
        if ($echelon === 'division' && $sp >= 10) {
            $mod += 1;
        } elseif ($sp <= 1) {
            $mod -= 1;
        }

        $hexInfo = $map->hex((string) $dump['hex']);
        $isMajorCity = strtolower((string) ($hexInfo['settlement'] ?? '')) === 'major-city';
        $totalPoints = (float) ($dump['fuel'] ?? 0) + (float) ($dump['water'] ?? 0) + (float) ($dump['ammo'] ?? 0) + (float) ($dump['stores'] ?? 0);
        if ($isMajorCity) {
            $mod -= 2;
        } elseif ($totalPoints <= 500.0) {
            $mod += 1;
        } elseif ($totalPoints >= 4000.0) {
            $mod -= 1;
        }

        if ($justCaptured) {
            $mod += 1;
        } else {
            // Check if nearest enemy unit is >= 20 hexes away (proxy for 20 CP by medium truck)
            $nearestEnemy = 9999;
            $side = (string) ($unit['side'] ?? 'cw');
            foreach ($arr['units'] ?? [] as $other) {
                if (($other['side'] ?? '') === $side || ($other['hex'] ?? null) === null) {
                    continue;
                }
                if (in_array((string) ($other['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
                    continue;
                }
                $d = $map->distance((string) $dump['hex'], (string) $other['hex']);
                if ($d < $nearestEnemy) {
                    $nearestEnemy = $d;
                }
            }
            if ($nearestEnemy >= 20) {
                $mod -= 1;
            }
        }

        $rawDie = self::rollD6($arr);
        $modifiedDie = $rawDie + $mod;

        // Read supply-dump-demolition.json (with E-032 errata: -1 => 0%, 7 => 100%)
        $table = $data->table('supply-dump-demolition', true);
        $percent = $this->lookupDumpDemolitionPercent($table, $modifiedDie);

        $prevDump = [
            'fuel' => (float) ($dump['fuel'] ?? 0.0),
            'water' => (float) ($dump['water'] ?? 0.0),
            'ammo' => (float) ($dump['ammo'] ?? 0.0),
            'stores' => (float) ($dump['stores'] ?? 0.0),
        ];
        foreach (['fuel', 'water', 'ammo', 'stores'] as $k) {
            $lost = round($prevDump[$k] * ($percent / 100.0), 2);
            $arr['logistics']['dumps'][$dumpId][$k] = max(0.0, $prevDump[$k] - $lost);
        }
        if ($percent >= 100) {
            unset($arr['logistics']['dumps'][$dumpId]);
        }

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                $unitId,
                '54.17/E-032',
                "Dump {$dumpId} demolition by {$unitId}: raw={$rawDie}, mod={$mod}, final={$modifiedDie} => {$percent}% destroyed.",
                'dump_demolition',
                $prevDump,
                $arr['logistics']['dumps'][$dumpId] ?? ['destroyed' => true],
                ['raw_die' => $rawDie, 'modifier' => $mod, 'modified_die' => $modifiedDie, 'percent' => $percent]
            ),
        ];

        self::writeState($state, $arr);
        return ['ok' => true, 'percent_destroyed' => $percent, 'events' => $events, 'error' => null];
    }

    /**
     * Loads supplies from a dump into a truck convoy (§53.24, §53.25 leapfrogging ban, §54.2).
     *
     * @param array<string, float> $cargoRequest ['fuel' => float, 'water' => float, 'ammo' => float, 'stores' => float]
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function loadConvoy(
        GameState $state,
        DataLoader $data,
        string $convoyId,
        string $sourceDumpId,
        array $cargoRequest,
        bool $freeOrgPhase = false
    ): array {
        $arr = self::readState($state);
        if (!isset($arr['logistics']['convoys'][$convoyId])) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown convoy: {$convoyId}"];
        }
        $convoy = $arr['logistics']['convoys'][$convoyId];
        $hex = (string) ($convoy['hex'] ?? '');
        $side = (string) ($convoy['side'] ?? 'cw');

        $unlimited = $this->isUnlimitedSupplyLocation($arr, $hex, $side);
        $map = $data->mapGraph();
        $hexInfo = $map->hex($hex);
        $terrain = strtolower((string) ($hexInfo['terrain'] ?? ''));
        $settlement = strtolower((string) ($hexInfo['settlement'] ?? ''));
        $isFriendlyPort = false;
        foreach (($arr['logistics']['ports'] ?? []) as $port) {
            if (($port['side'] ?? '') === $side && ($port['hex'] ?? '') === $hex) {
                $isFriendlyPort = true;
                break;
            }
        }
        // §52.23: Major cities, oases, friendly ports, CW pipeline/railhead, and unlimited bases provide unlimited water
        $unlimitedWater = $unlimited
            || $terrain === 'oasis'
            || $settlement === 'major-city'
            || $isFriendlyPort
            || $this->isHexPipelineSupplied($state, $map, $hex, $side);

        $onlyWaterRequested = ((float) ($cargoRequest['fuel'] ?? 0.0) <= 0.0)
            && ((float) ($cargoRequest['ammo'] ?? 0.0) <= 0.0)
            && ((float) ($cargoRequest['stores'] ?? 0.0) <= 0.0)
            && ((float) ($cargoRequest['water'] ?? 0.0) > 0.0);

        $dump = $arr['logistics']['dumps'][$sourceDumpId] ?? null;
        if (!$unlimited && !($unlimitedWater && $onlyWaterRequested)) {
            if ($dump === null) {
                return ['ok' => false, 'events' => [], 'error' => "Unknown source dump: {$sourceDumpId}"];
            }
            if ((string) ($dump['hex'] ?? '') !== $hex) {
                return ['ok' => false, 'events' => [], 'error' => 'Convoy and source dump must be in the same hex (§53.24).'];
            }
        }

        $extendedCpa = $this->convoyExtendedCpa($convoy, $data);
        $cpCost = $freeOrgPhase ? 0.0 : 2.0;
        $newCpaUsed = (float) ($convoy['cpa_used'] ?? 0.0) + $cpCost;

        // §53.25 LEAPFROGGING BAN: cargo unloaded earlier this OpStage carries its prior CP spent!
        $stageKey = ($arr['turn'] ?? 1) . ':' . ($arr['opstage'] ?? 1);
        $inheritedCp = 0.0;
        if ($dump !== null && ($dump['unloaded_stage'] ?? '') === $stageKey) {
            $priorCargoCp = (float) ($dump['unloaded_cp_used'] ?? 0.0);
            $priorMaxCpa = (int) ($dump['unloaded_origin_cpa'] ?? $extendedCpa);
            if ($priorCargoCp > 0.0) {
                $inheritedCp = $priorCargoCp;
                if ($priorCargoCp + $cpCost > $priorMaxCpa) {
                    return [
                        'ok' => false,
                        'events' => [],
                        'error' => "Leapfrogging prohibited (§53.25): cargo already travelled {$priorCargoCp}/{$priorMaxCpa} CP this Operations Stage.",
                    ];
                }
                $newCpaUsed = max($newCpaUsed, $priorCargoCp + $cpCost);
                $extendedCpa = min($extendedCpa, $priorMaxCpa);
            }
        }

        if ($newCpaUsed > $extendedCpa) {
            return [
                'ok' => false,
                'events' => [],
                'error' => "Loading would exceed convoy extended CPA ({$newCpaUsed} > {$extendedCpa}, §53.22/§53.24).",
            ];
        }

        // Check lift capacity using truck-characteristics.json (§54.2)
        $prospective = [
            'fuel' => (float) ($convoy['cargo']['fuel'] ?? 0.0) + max(0.0, (float) ($cargoRequest['fuel'] ?? 0.0)),
            'water' => (float) ($convoy['cargo']['water'] ?? 0.0) + max(0.0, (float) ($cargoRequest['water'] ?? 0.0)),
            'ammo' => (float) ($convoy['cargo']['ammo'] ?? 0.0) + max(0.0, (float) ($cargoRequest['ammo'] ?? 0.0)),
            'stores' => (float) ($convoy['cargo']['stores'] ?? 0.0) + max(0.0, (float) ($cargoRequest['stores'] ?? 0.0)),
        ];
        if (!$this->convoyCanCarry($convoy['trucks'] ?? [], $prospective, $data)) {
            return ['ok' => false, 'events' => [], 'error' => 'Requested load exceeds convoy truck lift capacity (§54.2).'];
        }

        // Verify source dump availability (water at §52.23 unlimited water sources does not deplete dumps)
        if (!$unlimited && $dump !== null) {
            foreach (['fuel', 'water', 'ammo', 'stores'] as $k) {
                if ($k === 'water' && $unlimitedWater) {
                    continue;
                }
                $req = max(0.0, (float) ($cargoRequest[$k] ?? 0.0));
                if ($req > (float) ($dump[$k] ?? 0.0) + 1e-6) {
                    return ['ok' => false, 'events' => [], 'error' => "Source dump {$sourceDumpId} lacks {$req} {$k}."];
                }
            }
            foreach (['fuel', 'water', 'ammo', 'stores'] as $k) {
                if ($k === 'water' && $unlimitedWater) {
                    continue;
                }
                $req = max(0.0, (float) ($cargoRequest[$k] ?? 0.0));
                $arr['logistics']['dumps'][$sourceDumpId][$k] = max(0.0, (float) ($dump[$k] ?? 0.0) - $req);
            }
        }

        $prevCargo = $convoy['cargo'] ?? [];
        $arr['logistics']['convoys'][$convoyId]['cargo'] = $prospective;
        $arr['logistics']['convoys'][$convoyId]['cpa_used'] = $newCpaUsed;
        $arr['logistics']['convoys'][$convoyId]['cpa_base'] = $extendedCpa;
        if ($inheritedCp > 0.0) {
            $arr['logistics']['convoys'][$convoyId]['leapfrog_locked'] = true;
        }

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                $convoyId,
                $inheritedCp > 0.0 ? '53.24/53.25' : '53.24',
                "Convoy {$convoyId} loaded supplies at {$hex}" . ($inheritedCp > 0.0 ? " (inherited {$inheritedCp} CP under §53.25 leapfrog cap)." : '.'),
                'convoy_load',
                $prevCargo,
                $prospective
            ),
        ];

        self::writeState($state, $arr);
        return ['ok' => true, 'events' => $events, 'error' => null];
    }

    /**
     * Moves a truck convoy along a path (§53.21-53.25, §49.2 fuel burn, §53.31 salt marsh abandonment).
     *
     * @param string[] $path Ordered hexes (excluding or including starting hex)
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function moveConvoy(GameState $state, DataLoader $data, MapGraph $map, string $convoyId, array $path): array
    {
        $arr = self::readState($state);
        if (!isset($arr['logistics']['convoys'][$convoyId])) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown convoy: {$convoyId}"];
        }
        $convoy = $arr['logistics']['convoys'][$convoyId];
        $curHex = (string) ($convoy['hex'] ?? '');
        if ($path === []) {
            return ['ok' => false, 'events' => [], 'error' => 'Convoy movement path cannot be empty.'];
        }
        if ($path[0] === $curHex) {
            array_shift($path);
        }
        if ($path === []) {
            return ['ok' => true, 'events' => [], 'error' => null];
        }

        $extendedCpa = $this->convoyExtendedCpa($convoy, $data);
        $cpaUsed = (float) ($convoy['cpa_used'] ?? 0.0);
        $stepCpTotal = 0.0;
        $abandonedInMarsh = false;
        $prevHex = $curHex;
        $events = [];

        foreach ($path as $nextHex) {
            if (!$map->hasHex($nextHex)) {
                return ['ok' => false, 'events' => [], 'error' => "Invalid hex in convoy path: {$nextHex}"];
            }
            $neighbors = $map->neighbors($curHex);
            $edge = null;
            foreach ($neighbors as $dir => $info) {
                if (($info['hex'] ?? '') === $nextHex) {
                    $edge = $info;
                    break;
                }
            }
            if ($edge === null) {
                return ['ok' => false, 'events' => [], 'error' => "Hex {$nextHex} is not adjacent to {$curHex}."];
            }

            $stepCost = $this->truckStepCpCost($map, $curHex, $nextHex, $edge, $arr['weather'] ?? []);
            if ($stepCost >= 999.0) {
                return ['ok' => false, 'events' => [], 'error' => "Hex {$nextHex} is impassable for trucks."];
            }
            if (($cpaUsed + $stepCpTotal + $stepCost) > $extendedCpa) {
                return [
                    'ok' => false,
                    'events' => [],
                    'error' => "Convoy {$convoyId} cannot exceed extended CPA ({$extendedCpa}, §53.22).",
                ];
            }

            $stepCpTotal += $stepCost;
            $curHex = $nextHex;

            // §53.31: Salt marsh off-road/off-track strands and abandons vehicles immediately!
            $hexInfo = $map->hex($curHex);
            $terrain = strtolower((string) ($hexInfo['terrain'] ?? ''));
            $features = $edge['features'] ?? [];
            $hasRoadOrTrack = in_array('road', $features, true) || in_array('track', $features, true);
            if ($terrain === 'salt-marsh' && !$hasRoadOrTrack) {
                $abandonedInMarsh = true;
                break;
            }
        }

        // Fuel consumption for moving trucks (§49.2: convoy may burn its own fuel cargo!)
        $truckSpecs = $this->indexTruckSpecs($data->table('truck-characteristics'));
        $fuelRate = 0.0;
        foreach (['light', 'medium', 'heavy'] as $cls) {
            $fuelRate += (int) ($convoy['trucks'][$cls] ?? 0) * (float) ($truckSpecs[$cls]['fuel_consumption'] ?? 1.0);
        }
        $fuelNeeded = (int) ceil($stepCpTotal / 5.0) * $fuelRate;
        if ($fuelNeeded > 0.0 && ($arr['rules_options']['full_logistics'] ?? true)) {
            $cargoFuel = (float) ($convoy['cargo']['fuel'] ?? 0.0);
            $startDumpFuel = $this->hexDumpSupply($arr, $prevHex, 'fuel');
            if ($startDumpFuel + $cargoFuel + 1e-6 < $fuelNeeded && !$this->isUnlimitedSupplyLocation($arr, $prevHex, (string) ($convoy['side'] ?? 'cw'))) {
                return ['ok' => false, 'events' => [], 'error' => "Convoy {$convoyId} lacks {$fuelNeeded} fuel for move (§49.2)."];
            }
            if (!$this->isUnlimitedSupplyLocation($arr, $prevHex, (string) ($convoy['side'] ?? 'cw'))) {
                $rem = $fuelNeeded;
                if ($startDumpFuel > 0.0) {
                    $rem -= $this->deductFromHexDumps($arr, $prevHex, 'fuel', $rem);
                }
                if ($rem > 0.0) {
                    $arr['logistics']['convoys'][$convoyId]['cargo']['fuel'] = max(0.0, $cargoFuel - $rem);
                }
            }
        }

        $arr['logistics']['convoys'][$convoyId]['hex'] = $curHex;
        $arr['logistics']['convoys'][$convoyId]['cpa_used'] = $cpaUsed + $stepCpTotal;
        $arr['logistics']['convoys'][$convoyId]['route'] = array_merge($convoy['route'] ?? [$prevHex], $path);

        $events[] = self::makeEvent(
            $arr,
            'logistics',
            $convoyId,
            '53.21',
            "Convoy {$convoyId} moved {$prevHex} -> {$curHex} ({$stepCpTotal} CP, {$fuelNeeded} fuel).",
            'convoy_move',
            ['hex' => $prevHex, 'cpa_used' => $cpaUsed],
            ['hex' => $curHex, 'cpa_used' => $cpaUsed + $stepCpTotal]
        );

        if ($abandonedInMarsh) {
            $arr['logistics']['convoys'][$convoyId]['status'] = 'abandoned';
            $totalTrucks = (int) ($convoy['trucks']['light'] ?? 0) + (int) ($convoy['trucks']['medium'] ?? 0) + (int) ($convoy['trucks']['heavy'] ?? 0);
            $arr['markers']['broken_vehicles']['abandoned:' . $convoyId] = [
                'hex' => $curHex,
                'nation' => (string) ($convoy['nation'] ?? 'cw'),
                'weapon' => 'truck',
                'points' => $totalTrucks,
                'abandoned_salt_marsh' => true,
            ];
            $events[] = self::makeEvent(
                $arr,
                'logistics',
                $convoyId,
                '53.31',
                "Convoy {$convoyId} entered off-road salt marsh at {$curHex}: vehicles abandoned immediately!",
                'salt_marsh_abandonment',
                ['hex' => $prevHex],
                ['hex' => $curHex, 'status' => 'abandoned']
            );
        }

        self::writeState($state, $arr);
        return ['ok' => true, 'events' => $events, 'error' => null];
    }

    /**
     * Unloads supplies from a convoy into a dump (or loose hex dump) (§53.24-53.25, §54.13).
     *
     * @param array<string, float> $cargoRequest
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function unloadConvoy(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $convoyId,
        ?string $targetDumpId,
        array $cargoRequest,
        bool $freeOrgPhase = false
    ): array {
        $arr = self::readState($state);
        if (!isset($arr['logistics']['convoys'][$convoyId])) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown convoy: {$convoyId}"];
        }
        $convoy = $arr['logistics']['convoys'][$convoyId];
        $hex = (string) ($convoy['hex'] ?? '');
        $side = (string) ($convoy['side'] ?? 'cw');

        $extendedCpa = $this->convoyExtendedCpa($convoy, $data);
        $cpCost = $freeOrgPhase ? 0.0 : 2.0;
        $newCpaUsed = (float) ($convoy['cpa_used'] ?? 0.0) + $cpCost;
        if ($newCpaUsed > $extendedCpa) {
            return [
                'ok' => false,
                'events' => [],
                'error' => "Unloading would exceed convoy extended CPA ({$newCpaUsed} > {$extendedCpa}, §53.24).",
            ];
        }

        // Validate cargo amounts
        foreach (['fuel', 'water', 'ammo', 'stores'] as $k) {
            $req = max(0.0, (float) ($cargoRequest[$k] ?? 0.0));
            if ($req > (float) ($convoy['cargo'][$k] ?? 0.0) + 1e-6) {
                return ['ok' => false, 'events' => [], 'error' => "Convoy {$convoyId} does not hold {$req} {$k}."];
            }
        }

        // Find or create loose dump in hex
        if ($targetDumpId === null || !isset($arr['logistics']['dumps'][$targetDumpId])) {
            $targetDumpId = 'loose:' . $side . ':' . $hex;
            if (!isset($arr['logistics']['dumps'][$targetDumpId])) {
                $caps = $this->dumpCapacityForHex($data, $map, $hex, false);
                $arr['logistics']['dumps'][$targetDumpId] = [
                    'id' => $targetDumpId,
                    'side' => $side,
                    'hex' => $hex,
                    'type' => 'loose',
                    'constructed' => false,
                    'fuel' => 0.0,
                    'water' => 0.0,
                    'ammo' => 0.0,
                    'stores' => 0.0,
                    'max_capacity' => $caps['fuel'] + $caps['ammo'] + $caps['stores'] + $caps['water'],
                    'type_caps' => $caps,
                    'created_turn' => (int) ($arr['turn'] ?? 1),
                ];
            }
        }

        $dump = $arr['logistics']['dumps'][$targetDumpId];
        if ((string) ($dump['hex'] ?? '') !== $hex) {
            return ['ok' => false, 'events' => [], 'error' => 'Convoy must be in the target dump hex to unload.'];
        }

        $caps = $dump['type_caps'] ?? $this->dumpCapacityForHex($data, $map, $hex, (bool) ($dump['constructed'] ?? false));
        foreach (['fuel', 'water', 'ammo', 'stores'] as $k) {
            $req = max(0.0, (float) ($cargoRequest[$k] ?? 0.0));
            if ($req <= 0.0) {
                continue;
            }
            $cap = (float) ($caps[$k] ?? 0.0);
            if (((float) ($dump[$k] ?? 0.0) + $req) > $cap + 1e-6) {
                return [
                    'ok' => false,
                    'events' => [],
                    'error' => "Dump {$targetDumpId} capacity exceeded for {$k} (max {$cap}, §54.13).",
                ];
            }
        }

        foreach (['fuel', 'water', 'ammo', 'stores'] as $k) {
            $req = max(0.0, (float) ($cargoRequest[$k] ?? 0.0));
            $arr['logistics']['convoys'][$convoyId]['cargo'][$k] = max(0.0, (float) ($convoy['cargo'][$k] ?? 0.0) - $req);
            $arr['logistics']['dumps'][$targetDumpId][$k] = (float) ($arr['logistics']['dumps'][$targetDumpId][$k] ?? 0.0) + $req;
        }

        // Stamp unloaded CP on the dump to enforce §53.25 Leapfrogging Ban for the rest of this OpStage!
        $stageKey = ($arr['turn'] ?? 1) . ':' . ($arr['opstage'] ?? 1);
        $stampedCp = ($arr['logistics']['dumps'][$targetDumpId]['unloaded_stage'] ?? '') === $stageKey
            ? (float) ($arr['logistics']['dumps'][$targetDumpId]['unloaded_cp_used'] ?? 0.0)
            : 0.0;
        $arr['logistics']['dumps'][$targetDumpId]['unloaded_stage'] = $stageKey;
        $arr['logistics']['dumps'][$targetDumpId]['unloaded_cp_used'] = max($stampedCp, $newCpaUsed);
        $arr['logistics']['dumps'][$targetDumpId]['unloaded_origin_cpa'] = $extendedCpa;
        $arr['logistics']['convoys'][$convoyId]['cpa_used'] = $newCpaUsed;

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                $convoyId,
                '53.24/53.25',
                "Convoy {$convoyId} unloaded cargo into {$targetDumpId} at {$hex} (stamped {$newCpaUsed} CP).",
                'convoy_unload',
                $convoy['cargo'] ?? [],
                $arr['logistics']['convoys'][$convoyId]['cargo']
            ),
        ];

        self::writeState($state, $arr);
        return ['ok' => true, 'events' => $events, 'error' => null];
    }

    /**
     * Checks salt marsh vehicle abandonment for any ground unit (§53.31).
     *
     * @return array<int, array<string, mixed>>
     */
    public function enforceSaltMarshAbandonment(GameState $state, MapGraph $map, string $unitId, bool $viaRoadOrTrack = false): array
    {
        $arr = self::readState($state);
        if ($viaRoadOrTrack || !isset($arr['units'][$unitId])) {
            return [];
        }
        $unit = $arr['units'][$unitId];
        $hex = (string) ($unit['hex'] ?? '');
        if ($hex === '') {
            return [];
        }
        $hexInfo = $map->hex($hex);
        if (strtolower((string) ($hexInfo['terrain'] ?? '')) !== 'salt-marsh') {
            return [];
        }

        $isVehicle = !empty($unit['motorized']) || in_array(strtolower((string) ($unit['unit_class'] ?? '')), ['armor', 'gun', 'truck'], true);
        if (!$isVehicle) {
            return [];
        }

        $side = (string) ($unit['side'] ?? 'cw');
        $enemyWithin3 = false;
        $friendlyWithin3 = false;
        foreach ($arr['units'] ?? [] as $otherId => $other) {
            if ($otherId === $unitId || ($other['hex'] ?? null) === null) {
                continue;
            }
            if (in_array((string) ($other['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
                continue;
            }
            $d = $map->distance($hex, (string) $other['hex']);
            if ($d <= 3) {
                if (($other['side'] ?? '') === $side) {
                    $friendlyWithin3 = true;
                } else {
                    $enemyWithin3 = true;
                }
            }
        }

        $arr['units'][$unitId]['motorized'] = false;
        $arr['units'][$unitId]['trucks_assigned'] = ['light' => 0, 'medium' => 0, 'heavy' => 0];

        $captured = ($enemyWithin3 && !$friendlyWithin3);
        if ($captured) {
            $arr['units'][$unitId]['status'] = 'surrendered';
        } elseif (in_array(strtolower((string) ($unit['unit_class'] ?? '')), ['armor', 'truck'], true)) {
            $arr['units'][$unitId]['status'] = 'broken_down';
        }

        $arr['markers']['broken_vehicles']['marsh:' . $unitId] = [
            'hex' => $hex,
            'nation' => (string) ($unit['nation'] ?? 'cw'),
            'weapon' => (string) ($unit['unit_class'] ?? 'vehicle'),
            'points' => (int) ($unit['strength_points'] ?? 1),
            'abandoned_salt_marsh' => true,
        ];

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                $unitId,
                '53.31',
                $captured
                    ? "Unit {$unitId} abandoned vehicles in salt marsh {$hex} and surrendered/captured (enemy within 3 hexes)."
                    : "Unit {$unitId} abandoned vehicles in salt marsh {$hex} (infantry continues on foot).",
                'salt_marsh_abandonment'
            ),
        ];

        self::writeState($state, $arr);
        return $events;
    }

    // =========================================================================
    // §§55-56 PORTS, AXIS NAVAL CONVOYS, COASTAL SHIPPING, RAILROADS & §20 PRODUCTION
    // =========================================================================

    /**
     * Initializes ports from `port-capacity.json`, enforcing Tobruk's San Giorgio blockship penalty (R-027, §55.25).
     */
    public function initPorts(GameState $state, DataLoader $data, MapGraph $map): void
    {
        $arr = self::readState($state);
        $portTable = $data->table('port-capacity');
        $portRows = [];
        foreach (($portTable['rows'] ?? []) as $row) {
            $portRows[strtolower((string) ($row['port'] ?? ''))] = $row;
        }

        $places = $map->places();
        $defaultSideByCountry = static fn (string $country): string => strtolower($country) === 'egypt' ? 'cw' : 'axis';

        foreach ($places as $place) {
            if (empty($place['port'])) {
                continue;
            }
            $pid = (string) ($place['id'] ?? '');
            if ($pid === '' || isset($arr['logistics']['ports'][$pid])) {
                continue;
            }
            $rowKey = match ($pid) {
                'alexandria-east', 'alexandria-west' => 'alexandria',
                default => strtolower($pid),
            };
            $spec = $portRows[$rowKey] ?? ($portRows['all-others'] ?? ['efficiency_level' => 1, 'max_tons' => 100, 'sp_in' => 0, 'sp_out' => 0]);

            $maxLevel = (int) ($spec['efficiency_level'] ?? 1);
            $blockPenalty = ($pid === 'tobruk') ? 3 : 0; // R-027 / §55.25 San Giorgio!
            $hex = (string) ($place['hex'] ?? ($place['hexes'][0] ?? ''));
            $hexInfo = $hex !== '' ? $map->hex($hex) : null;
            $side = $defaultSideByCountry((string) ($hexInfo['country'] ?? 'libya'));

            $arr['logistics']['ports'][$pid] = [
                'place_id' => $pid,
                'hex' => $hex,
                'side' => $side,
                'max_level' => $maxLevel,
                'efficiency' => max(0, $maxLevel - $blockPenalty),
                'damage' => 0,
                'mined' => false,
                'mines' => 0,
                'max_tons' => (float) ($spec['max_tons'] ?? 100),
                'sp_in' => (int) ($spec['sp_in'] ?? 0),
                'sp_out' => (int) ($spec['sp_out'] ?? 0),
                'tonnage_used_this_turn' => 0.0,
                'blockship_penalty' => $blockPenalty,
            ];
        }

        // Ensure off-map Axis ports (Tripoli & Bizerta) are always initialized
        foreach (['tripoli' => 'tripoli', 'bizerta' => 'tunisia'] as $pid => $boxHex) {
            if (!isset($arr['logistics']['ports'][$pid])) {
                $spec = $portRows[$pid] ?? ['efficiency_level' => 10, 'max_tons' => 15000, 'sp_in' => 10, 'sp_out' => 15];
                $arr['logistics']['ports'][$pid] = [
                    'place_id' => $pid,
                    'hex' => $boxHex,
                    'side' => 'axis',
                    'max_level' => (int) ($spec['efficiency_level'] ?? 10),
                    'efficiency' => (int) ($spec['efficiency_level'] ?? 10),
                    'damage' => 0,
                    'mined' => false,
                    'mines' => 0,
                    'max_tons' => (float) ($spec['max_tons'] ?? 15000),
                    'sp_in' => (int) ($spec['sp_in'] ?? 10),
                    'sp_out' => (int) ($spec['sp_out'] ?? 15),
                    'tonnage_used_this_turn' => 0.0,
                    'blockship_penalty' => 0,
                ];
            }
        }

        self::writeState($state, $arr);
    }

    /**
     * Computes a port's effective supply tonnage capacity (§55.12-55.14, R-027, §55.27).
     *
     * @param array<string, mixed> $port
     */
    public function effectivePortTonnage(array $port, DataLoader $data): float
    {
        $maxLevel = max(1, (int) ($port['max_level'] ?? 1));
        $maxTons = (float) ($port['max_tons'] ?? 0.0);
        if ($maxTons <= 0.0) {
            $table = $data->table('port-capacity');
            $pid = strtolower((string) ($port['place_id'] ?? ''));
            foreach (($table['rows'] ?? []) as $r) {
                if (strtolower((string) ($r['port'] ?? '')) === $pid) {
                    $maxTons = (float) ($r['max_tons'] ?? 100.0);
                    $maxLevel = max(1, (int) ($r['efficiency_level'] ?? $maxLevel));
                    break;
                }
            }
            if ($maxTons <= 0.0) {
                $maxTons = 100.0;
            }
        }

        $blockPenalty = (int) ($port['blockship_penalty'] ?? 0);
        $damage = (int) ($port['damage'] ?? 0);
        $mines = (int) ($port['mines'] ?? (!empty($port['mined']) ? 1 : 0));
        $effectiveLevel = min(
            (int) ($port['efficiency'] ?? ($maxLevel - $blockPenalty)),
            max(0, $maxLevel - $blockPenalty - $damage - $mines)
        );
        $effectiveLevel = max(0, $effectiveLevel);

        if ($effectiveLevel <= 0) {
            return 0.0;
        }
        return (float) ceil($maxTons * ($effectiveLevel / $maxLevel));
    }

    /**
     * Resolves Game-Turn Axis Naval Convoys (§56, §55.17 Bizerta, §41.6/§42.5 Malta interdiction, port unloading).
     *
     * @param array<int, array<string, mixed>> $plannedLanes Optional explicit lane allocation: [['lane' => 2, 'tons' => 6000, 'mix' => ['fuel'=>0.5,'ammo'=>0.25,'stores'=>0.25]]]
     * @return array<int, array<string, mixed>>
     */
    public function resolveAxisNavalConvoys(GameState $state, DataLoader $data, MapGraph $map, array $plannedLanes = []): array
    {
        $this->initPorts($state, $data, $map);
        $arr = self::readState($state);
        $turn = (int) ($arr['turn'] ?? 1);
        $events = [];

        // Coastal traffic of the previous stage must not count against this Game-Turn's convoys.
        foreach ($arr['logistics']['ports'] ?? [] as $pid => $port) {
            if (($port['side'] ?? '') === 'axis') {
                $arr['logistics']['ports'][$pid]['tonnage_used_this_turn'] = 0.0;
            }
        }

        // 1. Check Bizerta activation from GT 35 (§55.17: 2d6 == 12)
        if ($turn >= 35 && empty($arr['logistics']['shipping']['bizerta_open'])) {
            $roll = self::roll2D6($arr);
            if ($roll === 12) {
                $arr['logistics']['shipping']['bizerta_open'] = true;
                $events[] = self::makeEvent($arr, 'logistics', 'axis', '55.17', 'Bizerta activated for Axis naval convoys (rolled 12).', 'bizerta_open');
            }
        }

        // 2. Determine Axis Convoy Level & Capacity (§56.21, axis-convoy-level.json + axis-convoy-capacity.json)
        $cal = $this->calendarForTurn($turn, $data);
        $levelTable = $data->table('axis-convoy-level');
        $yearKey = (string) ($cal['year'] ?? 1940);
        $monthIdx = max(0, min(11, (int) ($cal['month'] ?? 9) - 1));
        $level = $levelTable['levels'][$yearKey][$monthIdx] ?? 'B';

        if ($level === null) {
            $arr['logistics']['shipping']['axis_planned_tons'] = 0.0;
            $arr['logistics']['shipping']['axis_arrived_tons'] = 0.0;
            $arr['logistics']['shipping']['axis_sunk_tons'] = 0.0;
            self::writeState($state, $arr);
            return $events;
        }

        $capTable = $data->table('axis-convoy-capacity');
        $fixed = 7000.0;
        $perPip = 1500.0;
        foreach (($capTable['rows'] ?? []) as $row) {
            if (($row['level'] ?? '') === $level) {
                $fixed = (float) ($row['fixed_tons'] ?? 7000.0);
                $perPip = (float) ($row['tons_per_pip'] ?? 1500.0);
                break;
            }
        }
        $roundTo = max(1, (int) ($capTable['round_up_to'] ?? 1000));
        $capDie = self::rollD6($arr);
        $plannedTons = (float) (ceil(($fixed + $perPip * $capDie) / $roundTo) * $roundTo);

        // 3. Build active lanes (validate against convoy-lanes.json)
        $lanesData = $data->table('convoy-lanes');
        $laneByNum = [];
        foreach (($lanesData['lanes'] ?? []) as $l) {
            $laneByNum[(int) ($l['lane'] ?? 0)] = $l;
        }

        if ($plannedLanes === []) {
            // Default allocation: prioritize Tobruk (lane 6) up to effective capacity, Benghazi (lane 3), remainder Tripoli (lane 2)
            $rem = $plannedTons;
            foreach ([6, 3, 2] as $ln) {
                if ($rem <= 0.0) {
                    break;
                }
                $laneDef = $laneByNum[$ln] ?? null;
                if ($laneDef === null) {
                    continue;
                }
                $destPort = (string) ($laneDef['destination']['port'] ?? 'tripoli');
                $port = $arr['logistics']['ports'][$destPort] ?? null;
                if ($port === null || ($port['side'] ?? 'cw') !== 'axis') {
                    continue;
                }
                $cap = $this->effectivePortTonnage($port, $data);
                if ($cap <= 0.0) {
                    continue;
                }
                $send = min($rem, $cap);
                $plannedLanes[] = [
                    'lane' => $ln,
                    'tons' => $send,
                    'mix' => ['fuel' => 0.45, 'ammo' => 0.25, 'stores' => 0.30],
                ];
                $rem -= $send;
            }
        }

        // 4. Resolve each convoy lane: opening check, CW capture cancel (§56.15), Malta recon + bombing, port unloading
        $totalArrived = 0.0;
        $totalSunk = 0.0;
        $maltaStatus = (string) ($arr['air']['malta']['status'] ?? 'active');
        $maltaAvail = (int) ($arr['air']['malta']['cw_availability'] ?? ($maltaStatus === 'active' ? 6 : ($maltaStatus === 'suppressed' ? 2 : 0)));
        $reconTable = $data->table('convoy-reconnaissance');
        $bombTable = $data->table('air-bombardment');
        $weights = $this->supplyTonWeights($data);

        foreach ($plannedLanes as $plan) {
            $ln = (int) ($plan['lane'] ?? 2);
            $tons = max(0.0, (float) ($plan['tons'] ?? 0.0));
            $laneDef = $laneByNum[$ln] ?? null;
            if ($laneDef === null || $tons <= 0.0) {
                continue;
            }
            $firstTurn = $laneDef['first_game_turn'] ?? null;
            if ($firstTurn !== null && $turn < (int) $firstTurn) {
                continue;
            }
            if (!empty($laneDef['activation_roll']) && empty($arr['logistics']['shipping']['bizerta_open'])) {
                continue;
            }

            $destPortId = (string) ($laneDef['destination']['port'] ?? 'tripoli');
            $port = $arr['logistics']['ports'][$destPortId] ?? null;
            if ($port === null || ($port['side'] ?? '') !== 'axis') {
                // §56.15: Convoy cancelled if CW captured destination port
                $events[] = self::makeEvent($arr, 'logistics', 'axis', '56.15', "Axis convoy on Lane {$ln} to {$destPortId} cancelled (port not Axis-held).", 'convoy_cancelled');
                continue;
            }

            // Malta Convoy Reconnaissance (§42.5 / convoy-reconnaissance.json)
            $reconPlanes = (int) ($plan['cw_recon_planes'] ?? ($maltaStatus === 'active' ? max(1, min(6, $maltaAvail)) : 0));
            $spotted = false;
            if ($reconPlanes > 0 && $maltaStatus !== 'neutralized') {
                $threshold = $this->lookupConvoyReconThreshold($reconTable, $reconPlanes);
                $reconRoll = self::rollD66($arr);
                $spotted = ($reconRoll <= $threshold);
            }

            // Convoy Bombing Interdiction (§41.6 / §56.16)
            $sunkTons = 0.0;
            $bombPct = 0;
            if ($spotted) {
                $convoyAa = (int) floor($tons / 1000.0); // §56.16: 1 AA per 1,000 tons
                $bombPoints = (int) ($plan['cw_bomb_points'] ?? ($maltaStatus === 'active' ? max(30, $maltaAvail * 12) : 15));
                $torpedoBonus = !empty($plan['torpedo_majority']);
                if ($torpedoBonus) {
                    $bombPoints = (int) ceil($bombPoints * 1.25); // §41.73: +25% rounded up
                }
                // Simple AA attrition reducing effective bomb points slightly if convoy AA is strong
                $effectiveBp = max(1, $bombPoints - min((int) floor($bombPoints * 0.3), $convoyAa * 2));
                $bombRoll = self::rollD66($arr);
                $bombPct = $this->lookupAirBombardmentResult($bombTable, 'axis-naval-convoy', $effectiveBp, $bombRoll);
                $sunkTons = (float) ceil($tons * ($bombPct / 100.0)); // §41.66 rounds UP
            }

            $survivingTons = max(0.0, $tons - $sunkTons);
            $portCap = $this->effectivePortTonnage($port, $data);
            $alreadyUsed = (float) ($port['tonnage_used_this_turn'] ?? 0.0);
            $remainingCap = max(0.0, $portCap - $alreadyUsed);
            $unloadedTons = min($survivingTons, $remainingCap);

            $arr['logistics']['ports'][$destPortId]['tonnage_used_this_turn'] = $alreadyUsed + $unloadedTons;
            $totalArrived += $unloadedTons;
            $totalSunk += $sunkTons;

            // Deposit cargo into destination port dump converted via equivalent-weights.json (§54.5, §56.28)
            $mix = $plan['mix'] ?? ['fuel' => 0.45, 'ammo' => 0.25, 'stores' => 0.30];
            $dumpId = 'port:' . $destPortId;
            if (!isset($arr['logistics']['dumps'][$dumpId])) {
                $arr['logistics']['dumps'][$dumpId] = [
                    'id' => $dumpId,
                    'side' => 'axis',
                    'hex' => (string) ($port['hex'] ?? $destPortId),
                    'type' => 'real',
                    'constructed' => true,
                    'fuel' => 0.0,
                    'water' => 0.0,
                    'ammo' => 0.0,
                    'stores' => 0.0,
                    'max_capacity' => 9999999.0,
                    'created_turn' => $turn,
                ];
            }
            foreach (['fuel', 'ammo', 'stores'] as $k) {
                $share = (float) ($mix[$k] ?? 0.0);
                if ($share > 0.0 && $unloadedTons > 0.0) {
                    $pts = floor(($unloadedTons * $share) / ($weights[$k] > 0.0 ? $weights[$k] : 1.0));
                    $arr['logistics']['dumps'][$dumpId][$k] = (float) ($arr['logistics']['dumps'][$dumpId][$k] ?? 0.0) + $pts;
                }
            }

            $events[] = self::makeEvent(
                $arr,
                'logistics',
                'axis',
                '56.21/55.14',
                sprintf(
                    'Axis Convoy Lane %d -> %s: sent %dt, %s, sunk %dt (%d%%), unloaded %dt (port cap %dt).',
                    $ln,
                    $destPortId,
                    (int) $tons,
                    $spotted ? 'spotted by Malta' : 'unspotted',
                    (int) $sunkTons,
                    $bombPct,
                    (int) $unloadedTons,
                    (int) $portCap
                ),
                'axis_convoy_arrival',
                null,
                [
                    'lane' => $ln,
                    'port' => $destPortId,
                    'sent_tons' => $tons,
                    'spotted' => $spotted,
                    'sunk_tons' => $sunkTons,
                    'unloaded_tons' => $unloadedTons,
                    'port_cap' => $portCap,
                ]
            );
        }

        $arr['logistics']['shipping']['axis_convoy_level'] = ord((string) $level) - ord('A') + 1;
        $arr['logistics']['shipping']['axis_convoy_level_letter'] = $level;
        $arr['logistics']['shipping']['axis_planned_tons'] = $plannedTons;
        $arr['logistics']['shipping']['axis_arrived_tons'] = $totalArrived;
        $arr['logistics']['shipping']['axis_sunk_tons'] = $totalSunk;

        self::writeState($state, $arr);
        return $events;
    }

    /**
     * Moves an Axis coastal ship counter between Axis-held African ports (§56.3, R-025, `axis-coastal-ships.json`).
     *
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function moveAxisCoastalShip(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $shipId,
        string $fromPortId,
        string $toPortId,
        string $supplyType,
        float $points
    ): array {
        $arr = self::readState($state);
        $shipsTable = $data->table('axis-coastal-ships');
        $shipSpec = null;
        foreach (($shipsTable['rows'] ?? []) as $r) {
            if (($r['id'] ?? '') === $shipId || ($r['counter'] ?? '') === $shipId) {
                $shipSpec = $r;
                break;
            }
        }
        if ($shipSpec === null) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown Axis coastal ship: {$shipId}"];
        }

        $fromPort = $arr['logistics']['ports'][$fromPortId] ?? null;
        $toPort = $arr['logistics']['ports'][$toPortId] ?? null;
        if ($fromPort === null || $toPort === null) {
            return ['ok' => false, 'events' => [], 'error' => 'Invalid origin or destination port.'];
        }
        if (($fromPort['side'] ?? '') !== 'axis' || ($toPort['side'] ?? '') !== 'axis') {
            return ['ok' => false, 'events' => [], 'error' => 'Coastal ships may only use Axis-held ports (§56.35).'];
        }
        if ($this->effectivePortTonnage($toPort, $data) <= 0.0) {
            return ['ok' => false, 'events' => [], 'error' => "Destination port {$toPortId} has efficiency 0 (§56.35)."];
        }

        $weights = $this->supplyTonWeights($data);
        $tons = $points * ($weights[$supplyType] ?? 1.0);
        $capTons = (float) ($shipSpec['capacity_tons'] ?? 1000.0);
        if ($tons > $capTons + 1e-6) {
            return ['ok' => false, 'events' => [], 'error' => "Cargo {$tons}t exceeds coastal ship capacity ({$capTons}t, §56.31)."];
        }

        $dist = ($fromPort['hex'] === 'tripoli' || $toPort['hex'] === 'tripoli')
            ? 25
            : $map->distance((string) $fromPort['hex'], (string) $toPort['hex']);
        $cpTotal = 5 + $dist + 5; // 5 CP load + sea hexes + 5 CP unload (§56.32)
        $stageKey = ($arr['turn'] ?? 1) . ':' . ($arr['opstage'] ?? 1);
        $sailed = $arr['logistics']['shipping']['coastal_cp'][$shipSpec['id']] ?? [];
        $cpSailed = $cpTotal + (($sailed['stage'] ?? '') === $stageKey ? (float) $sailed['cp'] : 0.0);
        if ($cpSailed > 50) {
            return ['ok' => false, 'events' => [], 'error' => "Coastal voyage requires {$cpSailed} CP this OpStage (exceeds CPA 50, §56.31)."];
        }
        // §55.3: port capacity covers everything loaded or unloaded there in the OpStage
        foreach ([$fromPortId => $fromPort, $toPortId => $toPort] as $pid => $port) {
            $portTons = (float) ($port['tonnage_used_this_turn'] ?? 0.0) + $tons;
            if (($port['hex'] ?? '') !== 'tripoli' && $portTons > $this->effectivePortTonnage($port, $data) + 1e-6) {
                return ['ok' => false, 'events' => [], 'error' => "Port {$pid} cannot handle {$portTons}t this OpStage (§55.3)."];
            }
            $arr['logistics']['ports'][$pid]['tonnage_used_this_turn'] = $portTons;
        }
        $arr['logistics']['shipping']['coastal_cp'][$shipSpec['id']] = ['stage' => $stageKey, 'cp' => $cpSailed];

        $fromHex = (string) $fromPort['hex'];
        if (!$this->isUnlimitedSupplyLocation($arr, $fromHex, 'axis')) {
            $avail = $this->hexDumpSupply($arr, $fromHex, $supplyType);
            if ($avail + 1e-6 < $points) {
                return ['ok' => false, 'events' => [], 'error' => "Origin port {$fromPortId} lacks {$points} {$supplyType}."];
            }
            $this->deductFromHexDumps($arr, $fromHex, $supplyType, $points);
        }

        $toDumpId = 'port:' . $toPortId;
        if (!isset($arr['logistics']['dumps'][$toDumpId])) {
            $arr['logistics']['dumps'][$toDumpId] = [
                'id' => $toDumpId,
                'side' => 'axis',
                'hex' => (string) $toPort['hex'],
                'type' => 'real',
                'constructed' => true,
                'fuel' => 0.0,
                'water' => 0.0,
                'ammo' => 0.0,
                'stores' => 0.0,
                'max_capacity' => 9999999.0,
                'created_turn' => (int) ($arr['turn'] ?? 1),
            ];
        }
        $arr['logistics']['dumps'][$toDumpId][$supplyType] = (float) ($arr['logistics']['dumps'][$toDumpId][$supplyType] ?? 0.0) + $points;

        $events = [
            self::makeEvent(
                $arr,
                'logistics',
                $shipId,
                '56.31/R-025',
                "Axis coastal ship {$shipId} shipped {$points} {$supplyType} ({$tons}t) from {$fromPortId} to {$toPortId} ({$cpTotal} CP).",
                'coastal_ship_move'
            ),
        ];

        self::writeState($state, $arr);
        return ['ok' => true, 'events' => $events, 'error' => null];
    }

    /**
     * Commonwealth & Axis Railroad Transport (§54.3, §54.4, E-033, R-071, R-072).
     *
     * @param string[] $unitIds
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function runRailTransport(
        GameState $state,
        DataLoader $data,
        MapGraph $map,
        string $side,
        string $fromHex,
        string $toHex,
        ?string $supplyType = null,
        float $points = 0.0,
        array $unitIds = []
    ): array {
        $arr = self::readState($state);
        $damaged = array_flip($arr['logistics']['railroad']['damaged_hexes'] ?? []);
        if (isset($damaged[$fromHex]) || isset($damaged[$toHex])) {
            return ['ok' => false, 'events' => [], 'error' => 'Cannot use damaged railway hexes (§54.3).'];
        }

        // Reject rail transport if origin or destination is enemy-occupied
        $enemySide = GameState::enemySide($side);
        $enemyHexes = [];
        foreach ($arr['units'] ?? [] as $eu) {
            $eHex = (string) ($eu['hex'] ?? '');
            if ($eHex === '' || ($eu['side'] ?? '') !== $enemySide) {
                continue;
            }
            if (in_array((string) ($eu['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
                continue;
            }
            if ((int) ($eu['strength_points'] ?? 0) > 0) {
                $enemyHexes[$eHex] = true;
            }
        }
        if (isset($enemyHexes[$toHex]) || isset($enemyHexes[$fromHex])) {
            return ['ok' => false, 'events' => [], 'error' => "Cannot run rail transport to or from enemy-occupied hex ({$fromHex} -> {$toHex}, §54.3)."];
        }

        // R-071: Single run carries supplies OR units, never both
        if ($supplyType !== null && $points > 0.0 && $unitIds !== []) {
            return ['ok' => false, 'events' => [], 'error' => 'Rail run cannot mix supplies and units (R-071).'];
        }
        // §54.32: Water is never carried by rail (rail acts as pipeline)
        if ($supplyType === 'water') {
            return ['ok' => false, 'events' => [], 'error' => 'Railway never carries water; working rail hexes act as pipeline (§54.32).'];
        }

        // Determine tonnage capacity & rail connectivity per side
        if ($side === 'cw') {
            if (!empty($arr['logistics']['railroad']['cw_water_hauling_stage'])) {
                return ['ok' => false, 'events' => [], 'error' => 'Commonwealth railway is hauling its own water this OpStage (§54.34).'];
            }
            if (!$this->isRailHex($map, $fromHex, $arr) || !$this->isRailHex($map, $toHex, $arr)) {
                return ['ok' => false, 'events' => [], 'error' => "Both rail endpoints ({$fromHex} -> {$toHex}) must lie on the railway line (§54.3)."];
            }
            // Verify unbroken rail path with no damaged or enemy-occupied hexes between origin and destination
            if ($fromHex !== $toHex && !$this->hasIntactRailPath($map, $arr, $fromHex, $toHex, $damaged, $enemyHexes)) {
                return ['ok' => false, 'events' => [], 'error' => "Rail line between {$fromHex} and {$toHex} is broken by damaged or enemy-occupied hexes (§54.3)."];
            }
            $maxTons = 1500.0;
        } else {
            // §54.4 / E-033 / R-072: Axis needs >=5 contiguous controlled rail hexes + rolling stock lots (300t each)
            $axisRailHexes = $arr['logistics']['railroad']['axis_controlled_hexes'] ?? [];
            $lots = (int) ($arr['logistics']['railroad']['axis_rolling_stock_lots'] ?? 0);
            if (count($axisRailHexes) < 5) {
                if ($lots > 0) {
                    $arr['logistics']['railroad']['axis_rolling_stock_lots'] = 0;
                    self::writeState($state, $arr);
                }
                return ['ok' => false, 'events' => [], 'error' => 'Axis requires at least 5 contiguous controlled rail hexes (§54.41 / E-033).'];
            }
            if (!in_array($fromHex, $axisRailHexes, true) || !in_array($toHex, $axisRailHexes, true)) {
                return ['ok' => false, 'events' => [], 'error' => "Axis rail endpoints ({$fromHex} -> {$toHex}) must both be within Axis-controlled rail hexes (§54.41)."];
            }
            $idxFrom = array_search($fromHex, $axisRailHexes, true);
            $idxTo = array_search($toHex, $axisRailHexes, true);
            if (is_int($idxFrom) && is_int($idxTo)) {
                $lo = min($idxFrom, $idxTo);
                $hi = max($idxFrom, $idxTo);
                for ($i = $lo; $i <= $hi; $i++) {
                    $hCheck = (string) $axisRailHexes[$i];
                    if (isset($damaged[$hCheck]) || isset($enemyHexes[$hCheck])) {
                        return ['ok' => false, 'events' => [], 'error' => "Axis rail line blocked by damaged or enemy-occupied hex {$hCheck} (§54.41)."];
                    }
                }
            }
            if ($lots <= 0) {
                return ['ok' => false, 'events' => [], 'error' => 'Axis has no activated rolling stock lots (250 stores + 100 fuel per 300t lot, §54.43).'];
            }
            $maxTons = $lots * 300.0;
        }

        $events = [];
        if ($supplyType !== null && $points > 0.0) {
            $weights = $this->supplyTonWeights($data);
            $tons = $points * ($weights[$supplyType] ?? 1.0);
            if ($tons > $maxTons + 1e-6) {
                return ['ok' => false, 'events' => [], 'error' => "Rail shipment {$tons}t exceeds capacity ({$maxTons}t)."];
            }
            if (!$this->isUnlimitedSupplyLocation($arr, $fromHex, $side)) {
                $avail = $this->hexDumpSupply($arr, $fromHex, $supplyType);
                if ($avail + 1e-6 < $points) {
                    return ['ok' => false, 'events' => [], 'error' => "Origin rail hex {$fromHex} lacks {$points} {$supplyType}."];
                }
                $this->deductFromHexDumps($arr, $fromHex, $supplyType, $points);
            }
            $toDumpId = 'rail:' . $side . ':' . $toHex;
            if (!isset($arr['logistics']['dumps'][$toDumpId])) {
                $caps = $this->dumpCapacityForHex($data, $map, $toHex, true);
                $arr['logistics']['dumps'][$toDumpId] = [
                    'id' => $toDumpId,
                    'side' => $side,
                    'hex' => $toHex,
                    'type' => 'real',
                    'constructed' => true,
                    'fuel' => 0.0,
                    'water' => 0.0,
                    'ammo' => 0.0,
                    'stores' => 0.0,
                    'max_capacity' => $caps['fuel'] + $caps['ammo'] + $caps['stores'] + $caps['water'],
                    'type_caps' => $caps,
                    'created_turn' => (int) ($arr['turn'] ?? 1),
                ];
            }
            $arr['logistics']['dumps'][$toDumpId][$supplyType] = (float) ($arr['logistics']['dumps'][$toDumpId][$supplyType] ?? 0.0) + $points;
            // §54.35: Unloaded rail supplies may not move again this OpStage
            $arr['logistics']['dumps'][$toDumpId]['unloaded_stage'] = ($arr['turn'] ?? 1) . ':' . ($arr['opstage'] ?? 1);
            $arr['logistics']['dumps'][$toDumpId]['unloaded_cp_used'] = 40.0;
            $arr['logistics']['dumps'][$toDumpId]['unloaded_origin_cpa'] = 40;

            $events[] = self::makeEvent(
                $arr,
                'logistics',
                $side,
                $side === 'axis' ? '54.4/E-033' : '54.31/R-071',
                strtoupper($side) . " rail transported {$points} {$supplyType} ({$tons}t) from {$fromHex} to {$toHex}.",
                'rail_supply_transport'
            );
        } elseif ($unitIds !== []) {
            $maxSp = ($side === 'cw') ? 5.0 : floor($maxTons / 900.0); // §54.43: 900 tons per SP for Axis
            $totalSp = 0.0;
            foreach ($unitIds as $uid) {
                if (!isset($arr['units'][$uid]) || ($arr['units'][$uid]['side'] ?? '') !== $side) {
                    return ['ok' => false, 'events' => [], 'error' => "Invalid unit for rail transport: {$uid}"];
                }
                $totalSp += 1.0; // R-070: unit's stacking points
            }
            if ($totalSp > $maxSp) {
                return ['ok' => false, 'events' => [], 'error' => "Rail unit load ({$totalSp} SP) exceeds capacity ({$maxSp} SP)."];
            }
            foreach ($unitIds as $uid) {
                $arr['units'][$uid]['hex'] = $toHex;
                $arr['units'][$uid]['moved_this_stage'] = true;
            }
            $events[] = self::makeEvent(
                $arr,
                'logistics',
                $side,
                $side === 'axis' ? '54.43/E-033' : '54.31',
                strtoupper($side) . ' rail transported units [' . implode(', ', $unitIds) . "] from {$fromHex} to {$toHex}.",
                'rail_unit_transport'
            );
        }

        $arr['logistics']['railroad']['trains_used'] = (int) ($arr['logistics']['railroad']['trains_used'] ?? 0) + 1;
        self::writeState($state, $arr);
        return ['ok' => true, 'events' => $events, 'error' => null];
    }

    /**
     * Strategic Production & Replacement Pool Planning (§20, `cw-production.json` + E-015, `axis-replacement-pool.json` + E-014).
     *
     * @param array<string, int> $orders Requested item => count
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function planStrategicProduction(GameState $state, DataLoader $data, string $side, array $orders = []): array
    {
        $arr = self::readState($state);
        $turn = (int) ($arr['turn'] ?? 1);
        $events = [];

        if (!isset($arr['logistics']['production'][$side])) {
            $arr['logistics']['production'][$side] = ['pools' => [], 'in_transit' => [], 'lifetime_used' => []];
        }

        // 1. Deliver any in-transit production arriving this turn
        $stillInTransit = [];
        foreach ($arr['logistics']['production'][$side]['in_transit'] ?? [] as $item) {
            if ((int) ($item['arrive_turn'] ?? 999) <= $turn) {
                $k = (string) ($item['item'] ?? 'infantry');
                $cnt = (int) ($item['count'] ?? 0);
                $arr['logistics']['production'][$side]['pools'][$k] = (int) ($arr['logistics']['production'][$side]['pools'][$k] ?? 0) + $cnt;
                $events[] = self::makeEvent(
                    $arr,
                    'logistics',
                    $side,
                    '20.6',
                    strtoupper($side) . " received {$cnt} {$k} replacement/production points from transit.",
                    'production_arrival',
                    null,
                    $item
                );
            } else {
                $stillInTransit[] = $item;
            }
        }
        $arr['logistics']['production'][$side]['in_transit'] = $stillInTransit;

        // 2. Process side-specific production tables
        if ($side === 'cw') {
            $cwTable = $data->table('cw-production', true);
            $cal = $this->calendarForTurn($turn, $data);

            // Automatic monthly CW truck & infantry rolls on Week 1 (§20.78)
            if ((int) ($cal['week'] ?? 1) === 1 && $orders === []) {
                $truckDie = self::rollD6($arr);
                $bandKey = ($turn <= 30) ? 'turns_1_30' : 'turns_31_107';
                foreach (($cwTable['trucks']['rows'] ?? []) as $row) {
                    if ((int) ($row['die'] ?? 0) === $truckDie) {
                        $tSet = $row[$bandKey] ?? ['light' => 0, 'medium' => 10, 'heavy' => 0];
                        $arriveTurn = $turn + (int) ($cwTable['trucks']['arrive_turns_later'] ?? 4);
                        foreach (['light', 'medium', 'heavy'] as $cls) {
                            $n = (int) ($tSet[$cls] ?? 0);
                            if ($n > 0) {
                                $arr['logistics']['production']['cw']['in_transit'][] = [
                                    'item' => "truck:{$cls}",
                                    'count' => $n,
                                    'arrive_turn' => $arriveTurn,
                                ];
                            }
                        }
                        $events[] = self::makeEvent($arr, 'logistics', 'cw', '20.78', "CW monthly truck production rolled {$truckDie}: L{$tSet['light']}/M{$tSet['medium']}/H{$tSet['heavy']} arriving GT {$arriveTurn}.", 'cw_truck_production');
                        break;
                    }
                }

                // Infantry production roll (2d6)
                $infRoll = self::roll2D6($arr);
                $bands = $cwTable['infantry']['bands'] ?? [[3, 30], [31, 46], [47, 102], [103, 107]];
                $bandIdx = null;
                foreach ($bands as $idx => $b) {
                    if ($turn >= (int) $b[0] && $turn <= (int) $b[1]) {
                        $bandIdx = $idx;
                        break;
                    }
                }
                if ($bandIdx !== null) {
                    foreach (($cwTable['infantry']['rows'] ?? []) as $row) {
                        if ((int) ($row['dice'] ?? 0) === $infRoll) {
                            $pts = (int) ($row['points'][$bandIdx] ?? 0);
                            if ($pts > 0) {
                                $arriveTurn = $turn + (int) ($cwTable['infantry']['arrive_turns_later'] ?? 4);
                                $arr['logistics']['production']['cw']['in_transit'][] = [
                                    'item' => 'infantry',
                                    'count' => $pts,
                                    'arrive_turn' => $arriveTurn,
                                ];
                                $events[] = self::makeEvent($arr, 'logistics', 'cw', '20.78', "CW infantry production rolled {$infRoll}: {$pts} pts arriving GT {$arriveTurn}.", 'cw_infantry_production');
                            }
                            break;
                        }
                    }
                }
            }

            // Explicit CW chart orders
            foreach ($orders as $itemKey => $reqCount) {
                $reqCount = (int) $reqCount;
                if ($reqCount <= 0) {
                    continue;
                }
                $chartRow = null;
                foreach (($cwTable['chart']['rows'] ?? []) as $r) {
                    if (($r['item'] ?? '') === $itemKey) {
                        $chartRow = $r;
                        break;
                    }
                }
                if ($chartRow === null) {
                    return ['ok' => false, 'events' => $events, 'error' => "Unknown CW production item: {$itemKey}"];
                }
                if ($turn < (int) ($chartRow['from_turn'] ?? 1)) {
                    return ['ok' => false, 'events' => $events, 'error' => "{$itemKey} not available until GT {$chartRow['from_turn']}."];
                }
                if (isset($chartRow['to_turn']) && $turn > (int) $chartRow['to_turn']) {
                    return ['ok' => false, 'events' => $events, 'error' => "{$itemKey} is no longer produced after GT {$chartRow['to_turn']}."];
                }
                $periodCapErr = $this->checkProductionPeriodCap($arr['logistics']['production']['cw'], $itemKey, $chartRow, $turn, $reqCount);
                if ($periodCapErr !== null) {
                    return ['ok' => false, 'events' => $events, 'error' => $periodCapErr];
                }
                $used = (int) ($arr['logistics']['production']['cw']['lifetime_used'][$itemKey] ?? 0);
                $total = (int) ($chartRow['total'] ?? 0);
                if ($used + $reqCount > $total) {
                    return ['ok' => false, 'events' => $events, 'error' => "Order exceeds CW lifetime total for {$itemKey} ({$used}+{$reqCount} > {$total})."];
                }
                $arr['logistics']['production']['cw']['lifetime_used'][$itemKey] = $used + $reqCount;
                $arr['logistics']['production']['cw']['turn_orders'][$turn][$itemKey] = (int) ($arr['logistics']['production']['cw']['turn_orders'][$turn][$itemKey] ?? 0) + $reqCount;
                $arr['logistics']['production']['cw']['in_transit'][] = [
                    'item' => $itemKey,
                    'count' => $reqCount,
                    'arrive_turn' => $turn + 4,
                ];
                $events[] = self::makeEvent($arr, 'logistics', 'cw', '20.78', "CW ordered {$reqCount} {$itemKey} (arrives GT " . ($turn + 4) . ').', 'cw_production_order');
            }
        } else {
            // Axis Replacement Pool (§20.66 + E-014: m-11-39 has no replacements!)
            $axisPool = $data->table('axis-replacement-pool', true);
            $forbidden = $axisPool['italian']['no_replacements_for'] ?? ['m-11-39'];

            foreach ($orders as $itemKey => $reqCount) {
                $reqCount = (int) $reqCount;
                if ($reqCount <= 0) {
                    continue;
                }
                if (in_array(strtolower($itemKey), $forbidden, true)) {
                    return ['ok' => false, 'events' => $events, 'error' => "No Axis replacements exist for {$itemKey} (E-014 / §20.66)."];
                }

                $found = null;
                $arriveDelay = 2;
                foreach (['trucks', 'german', 'italian'] as $group) {
                    foreach (($axisPool[$group]['rows'] ?? []) as $r) {
                        if (($r['item'] ?? '') === $itemKey) {
                            $found = $r;
                            $arriveDelay = (int) ($axisPool[$group]['arrive_turns_later'] ?? 2);
                            break 2;
                        }
                    }
                }
                if ($found === null) {
                    return ['ok' => false, 'events' => $events, 'error' => "Unknown Axis replacement item: {$itemKey}"];
                }
                $periodCapErr = $this->checkProductionPeriodCap($arr['logistics']['production']['axis'], $itemKey, $found, $turn, $reqCount);
                if ($periodCapErr !== null) {
                    return ['ok' => false, 'events' => $events, 'error' => $periodCapErr];
                }
                $used = (int) ($arr['logistics']['production']['axis']['lifetime_used'][$itemKey] ?? 0);
                $total = (int) ($found['total'] ?? 9999);
                if ($used + $reqCount > $total) {
                    return ['ok' => false, 'events' => $events, 'error' => "Order exceeds Axis pool total for {$itemKey}."];
                }

                $arr['logistics']['production']['axis']['lifetime_used'][$itemKey] = $used + $reqCount;
                $arr['logistics']['production']['axis']['turn_orders'][$turn][$itemKey] = (int) ($arr['logistics']['production']['axis']['turn_orders'][$turn][$itemKey] ?? 0) + $reqCount;
                $arr['logistics']['production']['axis']['in_transit'][] = [
                    'item' => $itemKey,
                    'count' => $reqCount,
                    'tonnage' => $reqCount * (int) ($found['tonnage'] ?? 30),
                    'arrive_turn' => $turn + $arriveDelay,
                ];
                $events[] = self::makeEvent($arr, 'logistics', 'axis', '20.66/E-014', "Axis ordered {$reqCount} {$itemKey} from pool (arrives GT " . ($turn + $arriveDelay) . ').', 'axis_production_order');
            }
        }

        self::writeState($state, $arr);
        return ['ok' => true, 'events' => $events, 'error' => null];
    }

    // =========================================================================
    // SUPPLY ROUTE TRACING (for Scenario Victory & §64.7 Campaign Checks)
    // =========================================================================

    /**
     * Traces a truck-convoy supply route from $hex to a friendly supply source within $maxMp truck MP.
     *
     * @param string[]|null $targetHexes Optional explicit target hex list (otherwise friendly dumps/bases)
     * @return array{path: string[], cost: float, target: string}|null
     */
    public function traceSupplyRoute(
        GameState $state,
        MapGraph $map,
        string $hex,
        string $side,
        int $maxMp = 90,
        ?array $targetHexes = null
    ): ?array {
        $arr = self::readState($state);
        if (!$map->hasHex($hex)) {
            return null;
        }

        // Collect enemy-occupied hexes & enemy ZOC hexes (blocked unless friendly combat unit occupies)
        $friendlyOccupied = [];
        $enemyOccupied = [];
        $enemyZoc = [];
        foreach ($arr['units'] ?? [] as $u) {
            $uHex = (string) ($u['hex'] ?? '');
            if ($uHex === '' || in_array((string) ($u['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
                continue;
            }
            if (($u['side'] ?? '') === $side) {
                $friendlyOccupied[$uHex] = true;
            } else {
                $enemyOccupied[$uHex] = true;
                if (empty($u['out_of_ammo']) && (int) ($u['strength_points'] ?? 0) > 0) {
                    foreach ($map->neighbors($uHex) as $nInfo) {
                        $enemyZoc[(string) ($nInfo['hex'] ?? '')] = true;
                    }
                }
            }
        }

        $targets = [];
        if ($targetHexes !== null) {
            foreach ($targetHexes as $th) {
                if ($map->hasHex($th)) {
                    $targets[$th] = true;
                }
            }
        } else {
            // Friendly real dumps with supplies + major ports / bases
            foreach ($arr['logistics']['dumps'] ?? [] as $d) {
                if (($d['side'] ?? '') === $side && ($d['type'] ?? 'real') !== 'dummy') {
                    $dh = (string) ($d['hex'] ?? '');
                    if ($dh !== '' && $map->hasHex($dh)) {
                        $targets[$dh] = true;
                    }
                }
            }
            foreach ($arr['logistics']['ports'] ?? [] as $p) {
                if (($p['side'] ?? '') === $side) {
                    $ph = (string) ($p['hex'] ?? '');
                    if ($ph !== '' && $map->hasHex($ph)) {
                        $targets[$ph] = true;
                    }
                }
            }
            // Standard map-edge supply bases: Nofilia (A0126/A0127) for Axis Tripoli line, Cairo/Alexandria for CW
            $basePlaces = ($side === 'axis') ? ['tobruk', 'benghazi', 'nofilia'] : ['cairo', 'alexandria-east', 'alexandria-west'];
            foreach ($basePlaces as $bp) {
                $place = $map->place($bp);
                if ($place !== null) {
                    foreach (($place['hexes'] ?? (isset($place['hex']) ? [$place['hex']] : [])) as $ph) {
                        if (!isset($enemyOccupied[$ph])) {
                            $targets[$ph] = true;
                        }
                    }
                }
            }
        }

        if ($targets === []) {
            return null;
        }
        if (isset($targets[$hex])) {
            return ['path' => [$hex], 'cost' => 0.0, 'target' => $hex];
        }

        $weather = $arr['weather'] ?? [];
        $stepCostFn = function (string $from, string $to, array $edge) use ($map, $weather, $enemyOccupied, $enemyZoc, $friendlyOccupied): float {
            if (isset($enemyOccupied[$to])) {
                return 9999.0;
            }
            if (isset($enemyZoc[$to]) && !isset($friendlyOccupied[$to])) {
                return 9999.0;
            }
            return $this->truckStepCpCost($map, $from, $to, $edge, $weather);
        };

        $best = null;
        // Sort targets by hex distance to check closest candidates first
        $targetList = array_keys($targets);
        usort($targetList, static fn (string $a, string $b): int => $map->distance($hex, $a) <=> $map->distance($hex, $b));
        $checked = 0;
        foreach ($targetList as $targetHex) {
            if ($map->distance($hex, $targetHex) > $maxMp * 2) {
                continue;
            }
            $res = $map->shortestPath($hex, $targetHex, $stepCostFn, $maxMp);
            if ($res !== null && (float) ($res['cost'] ?? 9999) <= $maxMp) {
                if ($best === null || (float) $res['cost'] < $best['cost']) {
                    $best = ['path' => $res['path'], 'cost' => (float) $res['cost'], 'target' => $targetHex];
                }
            }
            if (++$checked >= 8 && $best !== null) {
                break;
            }
        }

        return $best;
    }

    // =========================================================================
    // INTERNAL HELPERS
    // =========================================================================

    /**
     * @param array<string, mixed> $arr
     * @return array<int, array<string, mixed>>
     */
    private function feedPrisonersInternal(array &$arr, MapGraph $map): array
    {
        $events = [];
        foreach (['axis' => 'axis_held', 'cw' => 'cw_held'] as $side => $key) {
            $groups = $arr['markers']['prisoners'][$key] ?? [];
            if (!is_array($groups) || $groups === []) {
                continue;
            }
            // Prisoners in one hex eat together, so single captives do not each cost a full store.
            $byHex = [];
            foreach ($groups as $grp) {
                $hex = (string) ($grp['hex'] ?? '');
                $byHex[$hex] = ($byHex[$hex] ?? 0) + (int) ($grp['points'] ?? 0);
            }
            $fedPoints = 0;
            $drawn = [];
            foreach ($byHex as $hex => $pts) {
                if ($pts <= 0) {
                    continue;
                }
                $storesNeeded = (float) ceil($pts / 5.0); // R-053: 1 store per 5 prisoners rounded up
                if ($hex !== '' && $this->deductFromHexDumps($arr, $hex, 'stores', $storesNeeded) + 1e-6 >= $storesNeeded) {
                    continue;
                }
                // §51.12: Prisoners draw from nearest friendly dump anywhere on map
                $nearestDumpId = null;
                $bestDist = 999999;
                foreach ($arr['logistics']['dumps'] ?? [] as $did => $d) {
                    if (($d['side'] ?? '') !== $side || (float) ($d['stores'] ?? 0.0) < $storesNeeded) {
                        continue;
                    }
                    $dist = ($hex !== '' && $map->hasHex($hex) && $map->hasHex((string) ($d['hex'] ?? '')))
                        ? $map->distance($hex, (string) $d['hex'])
                        : 0;
                    if ($dist < $bestDist) {
                        $bestDist = $dist;
                        $nearestDumpId = $did;
                    }
                }
                if ($nearestDumpId !== null) {
                    $arr['logistics']['dumps'][$nearestDumpId]['stores'] -= $storesNeeded;
                    $fedPoints += $pts;
                    $drawn[$nearestDumpId] = ($drawn[$nearestDumpId] ?? 0.0) + $storesNeeded;
                }
            }
            if ($drawn !== []) {
                $events[] = self::makeEvent($arr, 'logistics', $side, '51.12/R-053',
                    "Fed {$fedPoints} prisoners (" . array_sum($drawn) . ' stores from ' . implode(', ', array_keys($drawn)) . ').', 'prisoner_stores');
            }
        }
        return $events;
    }

    /**
     * @param array<string, mixed> $unit
     * @return bool True if the unit was eliminated by this loss
     */
    private function applyInfantryLoss(array &$unit, int $loss): bool
    {
        if ($loss <= 0) {
            return false;
        }
        $uType = strtolower((string) ($unit['unit_type'] ?? ''));
        if ($uType === 'commander' || $uType === 'hq') {
            return false;
        }
        $prevSp = (int) ($unit['strength_points'] ?? 0);
        if ($prevSp <= 0) {
            return false;
        }
        $rem = $loss;
        if (isset($unit['toe']) && is_array($unit['toe'])) {
            foreach ($unit['toe'] as &$entry) {
                if ($rem <= 0) {
                    break;
                }
                $cur = (int) ($entry['current'] ?? 0);
                $take = min($cur, $rem);
                $entry['current'] = $cur - $take;
                $rem -= $take;
            }
            unset($entry);
        }
        $unit['strength_points'] = max(0, $prevSp - $loss);
        if ($unit['strength_points'] <= 0) {
            $unit['status'] = 'eliminated';
            $unit['hex'] = null;
            return true;
        }
        return false;
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function hexDumpSupply(array $arr, string $hex, string $supplyType): float
    {
        $total = 0.0;
        foreach ($arr['logistics']['dumps'] ?? [] as $d) {
            if (($d['hex'] ?? '') === $hex && ($d['type'] ?? 'real') !== 'dummy') {
                $total += (float) ($d[$supplyType] ?? 0.0);
            }
        }
        return $total;
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function deductFromHexDumps(array &$arr, string $hex, string $supplyType, float $amount): float
    {
        $drawn = 0.0;
        if (!isset($arr['logistics']['dumps']) || !is_array($arr['logistics']['dumps'])) {
            return 0.0;
        }
        foreach ($arr['logistics']['dumps'] as $id => &$d) {
            if ($drawn + 1e-6 >= $amount) {
                break;
            }
            if (($d['hex'] ?? '') !== $hex || ($d['type'] ?? 'real') === 'dummy') {
                continue;
            }
            $have = (float) ($d[$supplyType] ?? 0.0);
            $take = min($have, $amount - $drawn);
            if ($take > 0.0) {
                $d[$supplyType] = max(0.0, $have - $take);
                $drawn += $take;
            }
        }
        unset($d);
        return $drawn;
    }

    /**
     * @param array<string, mixed> $arr
     */
    private function isUnlimitedSupplyLocation(array $arr, string $hex, string $side): bool
    {
        $low = strtolower($hex);
        if (in_array($low, self::UNLIMITED_BOXES, true)) {
            return true;
        }
        // R-026: Cairo hexes (E1730, E1829, E1830, E1930, E1931) unlimited for CW; Alexandria in Italian campaign
        if ($side === 'cw') {
            if (in_array($hex, ['E1730', 'E1829', 'E1830', 'E1930', 'E1931'], true)) {
                return true;
            }
            if (($arr['scenario_id'] ?? '') === 'scenario:italian-campaign' && in_array($hex, ['E3613', 'E3714'], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string, float>
     */
    private function indexWeaponFuelRates(array $weaponsTable): array
    {
        $out = [];
        foreach (($weaponsTable['rows'] ?? []) as $row) {
            $rate = (float) ($row['fuel_rate'] ?? 0.0);
            if (isset($row['id'])) {
                $out[strtolower((string) $row['id'])] = $rate;
            }
            if (isset($row['weapon'])) {
                $out[strtolower((string) $row['weapon'])] = $rate;
            }
        }
        return $out;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function indexTruckSpecs(array $truckTable): array
    {
        $out = [];
        foreach (($truckTable['rows'] ?? []) as $row) {
            $out[strtolower((string) ($row['truck'] ?? ''))] = $row;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $convoy
     */
    private function convoyExtendedCpa(array $convoy, DataLoader $data): int
    {
        $trucks = $convoy['trucks'] ?? [];
        $hasMedOrHeavy = ((int) ($trucks['medium'] ?? 0) > 0) || ((int) ($trucks['heavy'] ?? 0) > 0);
        if ($hasMedOrHeavy) {
            return 30;
        }
        if ((int) ($trucks['light'] ?? 0) > 0) {
            return 40;
        }
        return max(30, (int) ($convoy['cpa_base'] ?? 30));
    }

    /**
     * Checks if convoy truck fleet can carry a mixed cargo load (§54.2 truck-characteristics.json).
     *
     * @param array<string, int> $trucks
     * @param array<string, float> $cargo
     */
    private function convoyCanCarry(array $trucks, array $cargo, DataLoader $data): bool
    {
        $specs = $this->indexTruckSpecs($data->table('truck-characteristics'));
        // Convert each supply type to equivalent heavy-truck units (or compute weighted sum of capacities)
        // Each truck class has exact lift per supply type; a valid allocation exists if sum(cargo[k] / totalCap[k]) <= 1.0
        $totalCap = ['ammo' => 0.0, 'fuel' => 0.0, 'stores' => 0.0, 'water' => 0.0];
        foreach (['light', 'medium', 'heavy'] as $cls) {
            $cnt = (int) ($trucks[$cls] ?? 0);
            if ($cnt <= 0) {
                continue;
            }
            $sp = $specs[$cls]['supply_points'] ?? match ($cls) {
                'light' => ['ammo' => 2, 'fuel' => 50, 'stores' => 6, 'water' => 40],
                'medium' => ['ammo' => 4, 'fuel' => 120, 'stores' => 15, 'water' => 100],
                default => ['ammo' => 8, 'fuel' => 250, 'stores' => 30, 'water' => 200],
            };
            foreach (['ammo', 'fuel', 'stores', 'water'] as $k) {
                $totalCap[$k] += $cnt * (float) ($sp[$k] ?? 0.0);
            }
        }

        $fractionUsed = 0.0;
        foreach (['ammo', 'fuel', 'stores', 'water'] as $k) {
            $amt = (float) ($cargo[$k] ?? 0.0);
            if ($amt <= 0.0) {
                continue;
            }
            if ($totalCap[$k] <= 0.0) {
                return false;
            }
            $fractionUsed += $amt / $totalCap[$k];
        }
        return $fractionUsed <= 1.0 + 1e-6;
    }

    /**
     * @return array{ammo: float, fuel: float, stores: float, water: float}
     */
    private function dumpCapacityForHex(DataLoader $data, MapGraph $map, string $hex, bool $constructed): array
    {
        $table = $data->table('supply-dump-capacity');
        $hexInfo = $map->hasHex($hex) ? $map->hex($hex) : null;
        $settlement = strtolower((string) ($hexInfo['settlement'] ?? ''));

        $locKey = 'other';
        if (in_array(strtolower($hex), self::UNLIMITED_BOXES, true)) {
            $locKey = 'tunis-tripoli-box';
        } elseif ($settlement === 'major-city') {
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

    private function lookupDumpDemolitionPercent(array $table, int $modifiedDie): int
    {
        if ($modifiedDie <= -1) {
            return 0;
        }
        if ($modifiedDie >= 6) {
            return 100;
        }
        foreach (($table['rows'] ?? []) as $row) {
            if ((int) ($row['die'] ?? -99) === $modifiedDie) {
                return (int) ($row['percent'] ?? 0);
            }
        }
        return match ($modifiedDie) {
            0 => 0,
            1 => 10,
            2 => 20,
            3 => 33,
            4 => 50,
            5 => 75,
            default => 100,
        };
    }

    /**
     * @param array<string, mixed> $edge
     * @param array<string, mixed> $weather
     */
    private function truckStepCpCost(MapGraph $map, string $from, string $to, array $edge, array $weather): float
    {
        $hexInfo = $map->hex($to);
        if ($hexInfo === null) {
            return 9999.0;
        }
        $terrain = strtolower((string) ($hexInfo['terrain'] ?? 'clear'));
        $features = $edge['features'] ?? [];
        $hasRoad = in_array('road', $features, true);
        $hasTrack = in_array('track', $features, true);
        $hasRail = in_array('railroad', $features, true);

        if (in_array($terrain, ['sea', 'impassable', 'deep-sand'], true) && !$hasRoad && !$hasTrack) {
            return 9999.0;
        }
        if (in_array('escarpment', $features, true) && !$hasRoad && !$hasTrack) {
            return 9999.0;
        }

        $base = match ($terrain) {
            'clear', 'gravel', 'oasis', 'desert' => 1.0,
            'broken', 'rough', 'scrub', 'delta' => 2.0,
            'rocky', 'mountain', 'swamp', 'salt-marsh' => 4.0,
            default => 1.0,
        };

        $condition = strtolower((string) ($weather['condition'] ?? 'normal'));
        $affected = $weather['affected_sheets'] ?? [];
        $sheet = (string) ($hexInfo['sheet'] ?? '');
        $inStorm = in_array($sheet, $affected, true);

        if ($hasRoad) {
            $cost = ($condition === 'rainstorm' && $inStorm) ? ($base * 0.5) : 0.5;
        } elseif ($hasTrack) {
            // E-031: track halves hex terrain cost
            $cost = $base * 0.5;
        } else {
            if ($terrain === 'delta' && $condition === 'rainstorm' && $inStorm && !$hasRail) {
                return 9999.0; // §29.57
            }
            $cost = $base;
        }

        if (in_array('wadi', $features, true) && !$hasRoad) {
            if ($condition === 'rainstorm' && $inStorm) {
                return 9999.0; // §29.54
            }
            $cost += 1.0;
        }
        if ($condition === 'sandstorm' && $inStorm && $terrain !== 'delta') {
            $cost *= 2.0; // §29.43
        }

        return $cost;
    }

    /**
     * @return array{ammo: float, fuel: float, stores: float, water: float}
     */
    private function supplyTonWeights(DataLoader $data): array
    {
        $table = $data->table('equivalent-weights');
        $raw = $table['supply_tons'] ?? [];
        $parse = static function (mixed $v, float $default): float {
            if (is_numeric($v)) {
                return (float) $v;
            }
            if (is_string($v) && str_contains($v, '/')) {
                [$n, $d] = explode('/', $v, 2);
                return ((float) $d > 0.0) ? ((float) $n / (float) $d) : $default;
            }
            return $default;
        };
        return [
            'ammo' => $parse($raw['ammo'] ?? null, 4.0),
            'fuel' => $parse($raw['fuel'] ?? null, 0.125),
            'stores' => $parse($raw['stores'] ?? null, 1.0),
            'water' => $parse($raw['water'] ?? null, 1.0 / 6.0),
        ];
    }

    /**
     * @return array{game_turn: int, year: int, month: int, week: int}
     */
    private function calendarForTurn(int $turn, DataLoader $data): array
    {
        $cal = $data->table('calendar');
        foreach (($cal['rows'] ?? []) as $row) {
            if ((int) ($row['game_turn'] ?? 0) === $turn) {
                return [
                    'game_turn' => $turn,
                    'year' => (int) ($row['year'] ?? 1940),
                    'month' => (int) ($row['month'] ?? 9),
                    'week' => (int) ($row['week'] ?? 3),
                ];
            }
        }
        return ['game_turn' => $turn, 'year' => 1940, 'month' => 9, 'week' => 3];
    }

    private function isCwLeakyContainerTurn(int $turn, DataLoader $data): bool
    {
        $cal = $this->calendarForTurn($turn, $data);
        $y = $cal['year'];
        $m = $cal['month'];
        // September 1940 through the last game-turn of August 1941 inclusive (§49.3 / R-042)
        return ($y === 1940 && $m >= 9) || ($y === 1941 && $m <= 8);
    }

    private function lookupConvoyReconThreshold(array $table, int $planes): int
    {
        $threshold = 12;
        foreach (($table['rows'] ?? []) as $row) {
            $from = (int) ($row['planes']['from'] ?? 0);
            $to = $row['planes']['to'] ?? null;
            if ($planes >= $from && ($to === null || $planes <= (int) $to)) {
                return (int) ($row['respond'] ?? 12);
            }
        }
        return $threshold;
    }

    private function lookupAirBombardmentResult(array $table, string $groupId, int $bombPoints, int $d66): int
    {
        $colIdx = 0;
        foreach (($table['columns'] ?? []) as $idx => $col) {
            $from = (int) ($col['bomb']['from'] ?? 0);
            $to = $col['bomb']['to'] ?? null;
            if ($bombPoints >= $from && ($to === null || $bombPoints <= (int) $to)) {
                $colIdx = $idx;
                break;
            }
        }
        foreach (($table['groups'] ?? []) as $grp) {
            if (($grp['id'] ?? '') !== $groupId) {
                continue;
            }
            foreach (($grp['rows'] ?? []) as $row) {
                $cell = $row['dice'][$colIdx] ?? null;
                if (is_array($cell) && $d66 >= (int) ($cell['from'] ?? 99) && $d66 <= (int) ($cell['to'] ?? 0)) {
                    return (int) ($row['result'] ?? 0);
                }
            }
        }
        return 0;
    }

    /**
     * BFS check that `$fromHex` and `$toHex` are connected along intact, non-enemy-occupied
     * railway edges (using map `railroad` edges + scenario `built_hexsides`).
     *
     * @param array<string, mixed> $arr
     * @param array<string, mixed> $damaged
     * @param array<string, bool> $enemyHexes
     */
    /**
     * Public check verifying whether an unbroken, undamaged, enemy-free railway route connects two hexes (§54.3).
     */
    public function isRailLineIntact(GameState $state, MapGraph $map, string $fromHex, string $toHex, string $side): bool
    {
        $arr = self::readState($state);
        if (!$this->isRailHex($map, $fromHex, $arr) || !$this->isRailHex($map, $toHex, $arr)) {
            return false;
        }
        $damaged = array_flip($arr['logistics']['railroad']['damaged_hexes'] ?? []);
        if (isset($damaged[$fromHex]) || isset($damaged[$toHex])) {
            return false;
        }
        $enemySide = GameState::enemySide($side);
        $enemyHexes = [];
        foreach ($arr['units'] ?? [] as $eu) {
            $eHex = (string) ($eu['hex'] ?? '');
            if ($eHex === '' || ($eu['side'] ?? '') !== $enemySide) {
                continue;
            }
            if (in_array((string) ($eu['status'] ?? ''), ['eliminated', 'withdrawn', 'reinforcement', 'surrendered'], true)) {
                continue;
            }
            if ((int) ($eu['strength_points'] ?? 0) > 0) {
                $enemyHexes[$eHex] = true;
            }
        }
        if (isset($enemyHexes[$fromHex]) || isset($enemyHexes[$toHex])) {
            return false;
        }
        if ($fromHex === $toHex) {
            return true;
        }
        return $this->hasIntactRailPath($map, $arr, $fromHex, $toHex, $damaged, $enemyHexes);
    }

    private function hasIntactRailPath(
        MapGraph $map,
        array $arr,
        string $fromHex,
        string $toHex,
        array $damaged,
        array $enemyHexes
    ): bool {
        $builtSet = array_flip($arr['logistics']['railroad']['built_hexsides'] ?? []);
        $cairoAlexHub = ['E1730', 'E1829', 'E1830', 'E1930', 'E1931', 'E3613', 'E3714'];
        $visited = [$fromHex => true];
        $queue = [$fromHex];
        // Egyptian Delta rail network links Cairo and Alexandria directly (§8.7, §54.3)
        if (in_array($fromHex, $cairoAlexHub, true)) {
            foreach ($cairoAlexHub as $hubHex) {
                if (!isset($visited[$hubHex]) && !isset($damaged[$hubHex]) && !isset($enemyHexes[$hubHex])) {
                    $visited[$hubHex] = true;
                    $queue[] = $hubHex;
                }
            }
        }
        $head = 0;

        while ($head < count($queue)) {
            $cur = $queue[$head++];
            if ($cur === $toHex) {
                return true;
            }
            foreach ($map->neighbors($cur) as $dir => $nb) {
                $nxt = (string) ($nb['hex'] ?? '');
                if ($nxt === '' || isset($visited[$nxt]) || isset($damaged[$nxt]) || isset($enemyHexes[$nxt])) {
                    continue;
                }
                $feats = $nb['features'] ?? [];
                $k1 = "{$cur}|{$nxt}";
                $k2 = "{$nxt}|{$cur}";
                $kDir = "{$cur}|{$dir}";
                $isBuilt = isset($builtSet[$k1]) || isset($builtSet[$k2]) || isset($builtSet[$kDir]);
                $isRail = in_array('railroad', $feats, true)
                    || (in_array('unfinished-railroad', $feats, true) && ($isBuilt || $builtSet === []))
                    || $isBuilt;
                if ($isRail) {
                    $visited[$nxt] = true;
                    $queue[] = $nxt;
                }
            }
        }

        return false;
    }

    /**
     * Checks whether a hex sits on the railway network (any adjacent railroad/extended-railroad
     * hexside, Cairo / Alexandria / Mersa Matruh terminals, or the scenario's active cw_railhead).
     *
     * @param array<string, mixed> $arr
     */
    private function isRailHex(MapGraph $map, string $hex, array $arr = []): bool
    {
        if (!$map->hasHex($hex)) {
            return false;
        }
        $cwRailhead = (string) ($arr['logistics']['railroad']['cw_railhead'] ?? '');
        if ($hex === $cwRailhead || in_array($hex, ['E1730', 'E1829', 'E1830', 'E1930', 'E1931', 'E3613', 'E3714', 'D3714'], true)) {
            return true;
        }
        foreach ($map->neighbors($hex) as $nb) {
            $feats = $nb['features'] ?? [];
            if (in_array('railroad', $feats, true) || in_array('unfinished-railroad', $feats, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Enforces per-turn / per-fortnight / per-month production period caps from
     * `cw-production.json` and `axis-replacement-pool.json` (§20.66, §20.78).
     *
     * @param array<string, mixed> $prodSide
     * @param array<string, mixed> $row
     */
    private function checkProductionPeriodCap(array $prodSide, string $itemKey, array $row, int $turn, int $reqCount): ?string
    {
        $periods = is_array($row['periods'] ?? null) ? $row['periods'] : null;
        if ($periods === null) {
            // Single-period row (e.g. cw-production.json chart rows)
            $max = isset($row['max']) ? (int) $row['max'] : null;
            $maxPer = (string) ($row['max_per'] ?? 'turn');
            if ($max === null || $max <= 0) {
                return null;
            }
            $windowTurns = match ($maxPer) {
                'month' => 4,
                'fortnight' => 2,
                default => 1,
            };
            $usedInWindow = $this->sumProductionOrders($prodSide, $itemKey, max(1, $turn - $windowTurns + 1), $turn);
            if ($usedInWindow + $reqCount > $max) {
                return "Order exceeds {$itemKey} cap of {$max} per {$maxPer} ({$usedInWindow}+{$reqCount} > {$max}, §20.78).";
            }
            return null;
        }

        // Multi-period Axis row: find matching active period
        $matched = null;
        foreach ($periods as $p) {
            $from = (int) ($p['from_turn'] ?? 1);
            $to = isset($p['to_turn']) ? (int) $p['to_turn'] : 999;
            if ($turn >= $from && $turn <= $to) {
                $matched = $p;
                break;
            }
        }
        if ($matched === null) {
            $firstFrom = (int) ($periods[0]['from_turn'] ?? 1);
            return "{$itemKey} is not available for production on GT {$turn} (first available GT {$firstFrom}, §20.66).";
        }
        $max = isset($matched['max']) ? (int) $matched['max'] : null;
        $maxPer = (string) ($matched['max_per'] ?? 'turn');
        if ($max !== null && $max > 0) {
            $windowTurns = match ($maxPer) {
                'month' => 4,
                'fortnight' => 2,
                default => 1,
            };
            $usedInWindow = $this->sumProductionOrders($prodSide, $itemKey, max(1, $turn - $windowTurns + 1), $turn);
            if ($usedInWindow + $reqCount > $max) {
                return "Order exceeds Axis {$itemKey} period cap of {$max} per {$maxPer} ({$usedInWindow}+{$reqCount} > {$max}, §20.66).";
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed> $prodSide
     */
    private function sumProductionOrders(array $prodSide, string $itemKey, int $fromTurn, int $toTurn): int
    {
        $turnOrders = is_array($prodSide['turn_orders'] ?? null) ? $prodSide['turn_orders'] : [];
        $sum = 0;
        for ($t = $fromTurn; $t <= $toTurn; $t++) {
            $sum += (int) ($turnOrders[$t][$itemKey] ?? 0);
        }
        return $sum;
    }
}
