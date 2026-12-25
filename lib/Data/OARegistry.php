<?php
declare(strict_types=1);

namespace CNA\Data;

use RuntimeException;

/**
 * Organization at Arrival (OA) & Equipment Registry.
 * Loads data/oa/{cw,de,it}.json (88 formations, 1,024 units) and merges stats from
 * weapon-systems.json, unit-characteristics.json, truck-characteristics.json,
 * and aircraft-characteristics.json.
 */
final class OARegistry
{
    public const NATIONS = ['cw', 'de', 'it'];

    /** @var array<string, array<string, array<string, mixed>>> [nation][formation_id] */
    private array $formations = ['cw' => [], 'de' => [], 'it' => []];

    /** @var array<string, array<string, mixed>> [unit_id] */
    private array $units = [];

    /** @var array<string, array<string, array<string, mixed>>> [nation][unit_id] */
    private array $unitsByNation = ['cw' => [], 'de' => [], 'it' => []];

    /** @var array<string, string[]> [parent_unit_id => child_unit_ids[]] */
    private array $childrenByParent = [];

    /** @var array<string, array<string, array<string, mixed>>> [nation][id_code] */
    private array $unitChars = ['cw' => [], 'de' => [], 'it' => []];

    /** @var array<string, array<string, mixed>> [weapon_id] */
    private array $weaponsById = [];

    /** @var array<string, array<string, string>> [nation][oa_name => weapon_id] */
    private array $weaponOaNames = ['cw' => [], 'de' => [], 'it' => []];

    /** @var array<string, string> [normalized_name => weapon_id] */
    private array $weaponByNormalizedName = [];

    /** @var array<string, array<string, mixed>> [light|medium|heavy] */
    private array $trucks = [];

    /** @var array<string, array<string, mixed>> [aircraft_id] */
    private array $aircraftById = [];

    /** @var array<string, string> [normalized_name => aircraft_id] */
    private array $aircraftByNormalizedName = [];

    public function __construct(DataLoader $loader)
    {
        $this->loadUnitCharacteristics($loader->table('unit-characteristics'));
        $this->loadWeaponSystems($loader->table('weapon-systems'));
        $this->loadTruckCharacteristics($loader->table('truck-characteristics'));
        $this->loadAircraftCharacteristics($loader->table('aircraft-characteristics'));

        $oaDir = $loader->dataDir() . '/oa';
        foreach (self::NATIONS as $nation) {
            $doc = $loader->readJsonFile($oaDir . '/' . $nation . '.json');
            $this->loadNationOA($nation, $doc);
        }

        // Wire children lists onto each unit
        foreach ($this->units as $uid => &$unit) {
            $unit['children'] = $this->childrenByParent[$uid] ?? [];
        }
        unset($unit);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function formation(string $nation, string $formationId): ?array
    {
        return $this->formations[$nation][$formationId] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    public function formations(?string $nation = null): array
    {
        if ($nation !== null) {
            return $this->formations[$nation] ?? [];
        }
        $all = [];
        foreach (self::NATIONS as $n) {
            foreach ($this->formations[$n] as $fid => $f) {
                $all["{$n}:{$fid}"] = $f;
            }
        }
        return $all;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function unit(string $unitId): ?array
    {
        return $this->units[$unitId] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function unitsByNation(string $nation): array
    {
        return $this->unitsByNation[$nation] ?? [];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function allUnits(): array
    {
        return $this->units;
    }

    /**
     * Returns $unitId plus all units recursively assigned under it via OA 'parent'.
     *
     * @return string[]
     */
    public function subtreeUnits(string $unitId): array
    {
        if (!isset($this->units[$unitId])) {
            return [];
        }
        $result = [];
        $visited = [];
        $queue = [$unitId];
        $head = 0;

        while ($head < count($queue)) {
            $cur = $queue[$head++];
            if (isset($visited[$cur])) {
                continue;
            }
            $visited[$cur] = true;
            $result[] = $cur;
            foreach ($this->childrenByParent[$cur] ?? [] as $childId) {
                if (!isset($visited[$childId])) {
                    $queue[] = $childId;
                }
            }
        }
        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function unitCharacteristics(string $nation, string $idCode): ?array
    {
        return $this->unitChars[$nation][$idCode] ?? null;
    }

    /**
     * Resolves a weapon system by id ('weapon:cw:grant-m3'), OA name ('Grant', 'PzIIIH'),
     * or chart weapon name ('Grant (M3)').
     *
     * @return array<string, mixed>|null
     */
    public function weapon(string $nameOrId, ?string $nation = null): ?array
    {
        if (isset($this->weaponsById[$nameOrId])) {
            return $this->weaponsById[$nameOrId];
        }
        if ($nation !== null && isset($this->weaponOaNames[$nation][$nameOrId])) {
            $wid = $this->weaponOaNames[$nation][$nameOrId];
            return $this->weaponsById[$wid] ?? null;
        }
        foreach (self::NATIONS as $n) {
            if (isset($this->weaponOaNames[$n][$nameOrId])) {
                $wid = $this->weaponOaNames[$n][$nameOrId];
                return $this->weaponsById[$wid] ?? null;
            }
        }
        $norm = self::normalizeKey($nameOrId);
        if ($nation !== null && isset($this->weaponByNormalizedName[$nation . ':' . $norm])) {
            return $this->weaponsById[$this->weaponByNormalizedName[$nation . ':' . $norm]] ?? null;
        }
        if (isset($this->weaponByNormalizedName[$norm])) {
            return $this->weaponsById[$this->weaponByNormalizedName[$norm]] ?? null;
        }
        return null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function weapons(): array
    {
        return $this->weaponsById;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function truck(string $class): ?array
    {
        return $this->trucks[$class] ?? null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function trucks(): array
    {
        return $this->trucks;
    }

    /**
     * Resolves an aircraft by id ('aircraft:cw:hurricane-mk-i') or name ('Hurricane Mk. I').
     *
     * @return array<string, mixed>|null
     */
    public function aircraft(string $idOrName): ?array
    {
        if (isset($this->aircraftById[$idOrName])) {
            return $this->aircraftById[$idOrName];
        }
        $norm = self::normalizeKey($idOrName);
        if (isset($this->aircraftByNormalizedName[$norm])) {
            return $this->aircraftById[$this->aircraftByNormalizedName[$norm]] ?? null;
        }
        return null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function allAircraft(): array
    {
        return $this->aircraftById;
    }

    /**
     * @return array<string, mixed>
     */
    public function counts(): array
    {
        $byNation = [];
        $totalFormations = 0;
        foreach (self::NATIONS as $n) {
            $fCount = count($this->formations[$n]);
            $uCount = count($this->unitsByNation[$n]);
            $totalFormations += $fCount;
            $byNation[$n] = ['formations' => $fCount, 'units' => $uCount];
        }
        return [
            'formations' => $totalFormations,
            'units' => count($this->units),
            'weapons' => count($this->weaponsById),
            'aircraft' => count($this->aircraftById),
            'trucks' => count($this->trucks),
            'by_nation' => $byNation,
        ];
    }

    /**
     * @param array<mixed> $table
     */
    private function loadUnitCharacteristics(array $table): void
    {
        foreach (($table['rows'] ?? []) as $row) {
            $nation = (string) ($row['nation'] ?? '');
            $code = (string) ($row['id_code'] ?? '');
            if ($nation !== '' && $code !== '') {
                $this->unitChars[$nation][$code] = $row;
            }
        }
    }

    /**
     * @param array<mixed> $table
     */
    private function loadWeaponSystems(array $table): void
    {
        foreach (($table['rows'] ?? []) as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $this->weaponsById[$id] = $row;
            $nation = (string) ($row['nation'] ?? '');
            $norm = self::normalizeKey((string) ($row['weapon'] ?? ''));
            if ($norm !== '') {
                $this->weaponByNormalizedName[$nation . ':' . $norm] = $id;
                if (!isset($this->weaponByNormalizedName[$norm])) {
                    $this->weaponByNormalizedName[$norm] = $id;
                }
            }
        }
        foreach (($table['oa_names'] ?? []) as $nation => $map) {
            if (!is_array($map)) {
                continue;
            }
            foreach ($map as $oaName => $weaponId) {
                $this->weaponOaNames[(string) $nation][(string) $oaName] = (string) $weaponId;
                $norm = self::normalizeKey((string) $oaName);
                if ($norm !== '') {
                    $this->weaponByNormalizedName[$nation . ':' . $norm] = (string) $weaponId;
                    if (!isset($this->weaponByNormalizedName[$norm])) {
                        $this->weaponByNormalizedName[$norm] = (string) $weaponId;
                    }
                }
            }
        }
    }

    /**
     * @param array<mixed> $table
     */
    private function loadTruckCharacteristics(array $table): void
    {
        foreach (($table['rows'] ?? []) as $row) {
            $cls = (string) ($row['truck'] ?? '');
            if ($cls !== '') {
                $this->trucks[$cls] = $row;
            }
        }
    }

    /**
     * @param array<mixed> $table
     */
    private function loadAircraftCharacteristics(array $table): void
    {
        foreach (($table['rows'] ?? []) as $row) {
            $id = (string) ($row['id'] ?? '');
            if ($id === '') {
                continue;
            }
            $this->aircraftById[$id] = $row;
            $norm = self::normalizeKey((string) ($row['aircraft'] ?? ''));
            if ($norm !== '' && !isset($this->aircraftByNormalizedName[$norm])) {
                $this->aircraftByNormalizedName[$norm] = $id;
            }
        }
    }

    /**
     * @param array<mixed> $doc
     */
    private function loadNationOA(string $nation, array $doc): void
    {
        $side = $nation === 'cw' ? 'cw' : 'axis';
        foreach (($doc['formations'] ?? []) as $formation) {
            $fid = (string) $formation['id'];
            $unitIds = [];

            foreach (($formation['units'] ?? []) as $rawUnit) {
                $uid = (string) $rawUnit['id'];
                if (isset($this->units[$uid])) {
                    throw new RuntimeException("Duplicate OA unit ID detected: {$uid}");
                }

                $idCode = isset($rawUnit['id_code']) && is_string($rawUnit['id_code']) ? $rawUnit['id_code'] : null;
                $chars = $idCode !== null ? ($this->unitChars[$nation][$idCode] ?? null) : null;

                $resolvedToe = [];
                $totalPoints = 0;
                foreach (($rawUnit['toe'] ?? []) as $toeItem) {
                    $wName = (string) ($toeItem['weapon'] ?? '');
                    $pts = (int) ($toeItem['points'] ?? 0);
                    $wStats = $wName !== '' ? $this->weapon($wName, $nation) : null;
                    $resolvedToe[] = [
                        'weapon' => $wName,
                        'points' => $pts,
                        'weapon_id' => $wStats['id'] ?? null,
                        'stats' => $wStats,
                    ];
                    $totalPoints += $pts;
                }

                // Derive base strength from toe_mark when toe array is empty
                $toeMark = isset($rawUnit['toe_mark']) && is_string($rawUnit['toe_mark']) ? $rawUnit['toe_mark'] : null;
                if ($totalPoints === 0 && $toeMark !== null) {
                    $totalPoints = self::resolveToeMarkPoints($toeMark, $chars);
                }

                $unitType = self::deriveUnitType($rawUnit, $chars);
                $unitClass = self::deriveUnitClass($unitType, $resolvedToe);
                $cpaInfo = self::deriveCpa($rawUnit, $chars, $resolvedToe);
                $basicMorale = isset($rawUnit['morale'])
                    ? (int) $rawUnit['morale']
                    : (isset($formation['basic_morale']) ? (int) $formation['basic_morale'] : 0);

                $equivalent = $rawUnit['equivalent'] ?? ($chars['equivalent'] ?? null);
                $bar = self::deriveBar($rawUnit, $chars, $resolvedToe);

                $enriched = $rawUnit + [
                    'nation' => $nation,
                    'side' => $side,
                    'formation_id' => $fid,
                    'formation_name' => (string) $formation['name'],
                    'basic_morale' => $basicMorale,
                    'basic_morale_alt' => $formation['basic_morale_alt'] ?? null,
                    'characteristics' => $chars,
                    'unit_type' => $unitType,
                    'unit_class' => $unitClass,
                    'equivalent_resolved' => $equivalent,
                    'cpa_base' => $cpaInfo['cpa'],
                    'motorized_intrinsic' => $cpaInfo['motorized'],
                    'bar' => $bar,
                    'resolved_toe' => $resolvedToe,
                    'strength_points_default' => $totalPoints,
                    'children' => [],
                ];

                $this->units[$uid] = $enriched;
                $this->unitsByNation[$nation][$uid] = $enriched;
                $unitIds[] = $uid;

                $parentId = $rawUnit['parent'] ?? null;
                if (is_string($parentId) && $parentId !== '') {
                    $this->childrenByParent[$parentId][] = $uid;
                }
            }

            $this->formations[$nation][$fid] = [
                'id' => $fid,
                'nation' => $nation,
                'side' => $side,
                'name' => (string) $formation['name'],
                'basic_morale' => $formation['basic_morale'] ?? null,
                'basic_morale_alt' => $formation['basic_morale_alt'] ?? null,
                'sources' => $formation['sources'] ?? [],
                'notes' => $formation['notes'] ?? [],
                'attached' => $formation['attached'] ?? [],
                'unit_ids' => $unitIds,
                'unit_count' => count($unitIds),
            ];
        }
    }

    /**
     * @param array<string, mixed>|null $chars
     */
    private static function resolveToeMarkPoints(string $toeMark, ?array $chars): int
    {
        if (preg_match('/^[UO]@(\d+)$/', $toeMark, $m) === 1) {
            return (int) $m[1];
        }
        if ($toeMark === 'N' && $chars !== null) {
            $max = $chars['max_toe'] ?? null;
            if (is_int($max)) {
                return $max;
            }
            if (is_string($max)) {
                if (preg_match('/^(\d+)\+(\d+)$/', $max, $m) === 1) {
                    return (int) $m[1] + (int) $m[2];
                }
                if (preg_match('/(\d+)/', $max, $m) === 1) {
                    return (int) $m[1];
                }
            }
        }
        return 0;
    }

    /**
     * @param array<string, mixed> $rawUnit
     * @param array<string, mixed>|null $chars
     */
    private static function deriveUnitType(array $rawUnit, ?array $chars): string
    {
        if (isset($rawUnit['commander'])) {
            return 'hq';
        }
        if (isset($rawUnit['raider'])) {
            return 'recce';
        }
        if (isset($rawUnit['blockship'])) {
            return 'artillery';
        }
        $label = strtolower((string) ($chars['unit_type'] ?? ''));
        if (str_contains($label, 'headquarters') || isset($rawUnit['echelon'])) {
            return 'hq';
        }
        if (str_contains($label, 'tank') || str_contains($label, 'armour') || str_contains($label, 'armor')) {
            return 'tank';
        }
        if (str_contains($label, 'recce') || str_contains($label, 'recon')) {
            return 'recce';
        }
        if (str_contains($label, 'anti-tank') || str_contains($label, 'antitank') || str_contains($label, 'tank destroyer')) {
            return 'anti-tank';
        }
        if (str_contains($label, 'anti-air') || str_contains($label, 'antiair') || str_contains($label, 'flak')) {
            return 'anti-aircraft';
        }
        if (str_contains($label, 'artillery') || str_contains($label, 'mortar')) {
            return 'artillery';
        }
        if (str_contains($label, 'engineer') || str_contains($label, 'construction')) {
            return 'engineer';
        }
        if (str_contains($label, 'recovery')) {
            return 'recovery';
        }
        if (str_contains($label, 'truck') || str_contains($label, 'transport')) {
            return 'truck';
        }
        return 'infantry';
    }

    /**
     * @param array<int, array<string, mixed>> $resolvedToe
     */
    private static function deriveUnitClass(string $unitType, array $resolvedToe): string
    {
        return match ($unitType) {
            'tank', 'recce' => 'armor',
            'artillery', 'anti-tank', 'anti-aircraft' => 'gun',
            'truck' => 'truck',
            'hq' => ($resolvedToe !== [] && (($resolvedToe[0]['stats']['class'] ?? '') === 'tank')) ? 'armor' : 'infantry',
            default => 'infantry',
        };
    }

    /**
     * @param array<string, mixed> $rawUnit
     * @param array<string, mixed>|null $chars
     * @param array<int, array<string, mixed>> $resolvedToe
     * @return array{cpa: int, motorized: bool}
     */
    private static function deriveCpa(array $rawUnit, ?array $chars, array $resolvedToe): array
    {
        if (isset($rawUnit['commander']['cpa'])) {
            return ['cpa' => (int) $rawUnit['commander']['cpa'], 'motorized' => true];
        }
        if (isset($rawUnit['raider']['cpa'])) {
            return ['cpa' => (int) $rawUnit['raider']['cpa'], 'motorized' => true];
        }
        if (isset($rawUnit['blockship'])) {
            return ['cpa' => 0, 'motorized' => false];
        }

        $charCpaRaw = $chars['cpa'] ?? null;
        $charCpa = null;
        $hasPlus = false;
        if (is_int($charCpaRaw)) {
            $charCpa = $charCpaRaw;
        } elseif (is_string($charCpaRaw)) {
            $hasPlus = str_contains($charCpaRaw, '+');
            if (preg_match('/(\d+)/', $charCpaRaw, $m) === 1) {
                $charCpa = (int) $m[1];
            }
        }

        // If weapon TOE carries CPA (tanks/guns) and chart CPA isn't fixed with '*'/'**'/'†', prefer min weapon CPA
        $keepsChartCpa = is_string($charCpaRaw) && (str_contains($charCpaRaw, '*') || str_contains($charCpaRaw, '†'));
        $weaponCpas = [];
        foreach ($resolvedToe as $item) {
            $wc = $item['stats']['cpa'] ?? null;
            if (is_int($wc)) {
                $weaponCpas[] = $wc;
            } elseif (is_string($wc) && preg_match('/(\d+)/', $wc, $m) === 1) {
                $weaponCpas[] = (int) $m[1];
            }
        }

        if ($keepsChartCpa && $charCpa !== null) {
            $cpa = $charCpa;
        } elseif ($weaponCpas !== []) {
            $cpa = min($weaponCpas);
        } elseif ($charCpa !== null) {
            $cpa = $charCpa;
        } else {
            $cpa = 8;
        }

        $motorized = $cpa >= 15 || $hasPlus || ($weaponCpas !== [] && $cpa > 0);
        return ['cpa' => $cpa, 'motorized' => $motorized];
    }

    /**
     * @param array<string, mixed> $rawUnit
     * @param array<string, mixed>|null $chars
     * @param array<int, array<string, mixed>> $resolvedToe
     */
    private static function deriveBar(array $rawUnit, ?array $chars, array $resolvedToe): string
    {
        if (isset($rawUnit['commander'])) {
            return '2L';
        }
        if (isset($rawUnit['raider']) || isset($rawUnit['blockship'])) {
            return '0';
        }
        foreach ($resolvedToe as $item) {
            $b = $item['stats']['bar'] ?? null;
            if ($b !== null && $b !== '') {
                return (string) $b;
            }
        }
        if (isset($rawUnit['vehicle'])) {
            return match ($rawUnit['vehicle']) {
                'armoured-car', 'armoured-recce' => '1L',
                'truck' => '2L',
                default => '0',
            };
        }
        return '0';
    }

    private static function normalizeKey(string $s): string
    {
        $clean = strtolower(trim($s));
        return (string) preg_replace('/[^a-z0-9]+/', '', $clean);
    }
}
