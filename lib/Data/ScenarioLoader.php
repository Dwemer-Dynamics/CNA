<?php
declare(strict_types=1);

namespace CNA\Data;

use RuntimeException;

/**
 * Loads all 9 scenarios from data/scenarios/*.json, recursively resolves "extends",
 * and parses deployments, regions, places, supplies, ports, airfields, and reinforcements
 * into an initializable setup structure for the GameState/Engine.
 */
final class ScenarioLoader
{
    /** @var array<string, array<string, mixed>> Raw scenario files keyed by slug */
    private array $rawBySlug = [];

    /** @var array<string, array<string, mixed>> Resolved scenarios keyed by slug */
    private array $resolvedCache = [];

    public function __construct(private readonly DataLoader $loader)
    {
        $files = glob($this->loader->dataDir() . '/scenarios/*.json') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $slug = basename($file, '.json');
            $this->rawBySlug[$slug] = $this->loader->readJsonFile($file);
        }
    }

    /**
     * Returns metadata summaries for all 9 scenarios, sorted by group then start turn.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAll(): array
    {
        $list = [];
        foreach ($this->rawBySlug as $slug => $raw) {
            $list[] = [
                'id' => (string) ($raw['id'] ?? "scenario:{$slug}"),
                'slug' => $slug,
                'name' => (string) ($raw['name'] ?? $slug),
                'group' => (int) ($raw['group'] ?? 0),
                'extends' => $raw['extends'] ?? null,
                'start' => $raw['start'] ?? ['game_turn' => 1, 'opstage' => 1],
                'end' => $raw['end'] ?? ['game_turn' => 1, 'opstage' => 3],
                'victory_kind' => $raw['victory']['kind'] ?? null,
                'notes' => is_array($raw['notes'] ?? null) ? $raw['notes'] : [],
                'sources' => is_array($raw['sources'] ?? null) ? $raw['sources'] : [],
            ];
        }

        usort($list, static function (array $a, array $b): int {
            $c = $a['group'] <=> $b['group'];
            if ($c !== 0) {
                return $c;
            }
            $c = ($a['start']['game_turn'] ?? 0) <=> ($b['start']['game_turn'] ?? 0);
            if ($c !== 0) {
                return $c;
            }
            return strcmp((string) $a['slug'], (string) $b['slug']);
        });

        return $list;
    }

    /**
     * Loads a scenario by id ('scenario:campaign-game') or slug ('campaign-game'),
     * recursively inheriting parent blocks via 'extends' and resolving setup structures.
     *
     * @return array<string, mixed>
     */
    public function load(string $idOrSlug, bool $resolveSetup = true): array
    {
        $slug = self::toSlug($idOrSlug);
        if (!isset($this->rawBySlug[$slug])) {
            throw new RuntimeException("Unknown scenario: '{$idOrSlug}'.");
        }

        $cacheKey = $slug . ($resolveSetup ? ':full' : ':raw');
        if (isset($this->resolvedCache[$cacheKey])) {
            return $this->resolvedCache[$cacheKey];
        }

        $chain = [];
        $merged = $this->resolveInheritance($slug, [], $chain);
        $merged['slug'] = $slug;
        $merged['extends_chain'] = $chain;

        if ($resolveSetup) {
            $merged['setup'] = $this->buildInitializableSetup($merged);
        }

        $this->resolvedCache[$cacheKey] = $merged;
        return $merged;
    }

    /**
     * Resolves a scenario placement descriptor against MapGraph into candidate hexes and/or off-map box.
     *
     * @param array<string, mixed> $placement
     * @return array{box: ?string, candidate_hexes: string[], default_hex: ?string, air_facility: bool, stacked_with: ?string, apart: ?int, together: bool, not_within: ?array<string, mixed>, constraint: ?string}
     */
    public function resolvePlacement(array $placement): array
    {
        $map = $this->loader->mapGraph();
        $box = isset($placement['box']) && is_string($placement['box']) ? $placement['box'] : null;

        /** @var array<int, string[]> $sets */
        $sets = [];

        if (isset($placement['hexes']) && is_array($placement['hexes'])) {
            $valid = array_values(array_filter($placement['hexes'], static fn(string $h): bool => $map->hasHex($h)));
            $sets[] = $valid;
        }

        if (isset($placement['place'])) {
            $placeIds = is_array($placement['place']) ? $placement['place'] : [(string) $placement['place']];
            $hexes = [];
            foreach ($placeIds as $pid) {
                $p = $map->place((string) $pid);
                if ($p !== null) {
                    foreach ($p['hexes'] as $h) {
                        $hexes[$h] = true;
                    }
                }
            }
            $list = array_keys($hexes);
            sort($list, SORT_STRING);
            $sets[] = $list;
        }

        if (isset($placement['within']) && is_array($placement['within'])) {
            $center = (string) $placement['within']['of'];
            $radius = (int) $placement['within']['hexes'];
            $sets[] = $map->hexesWithin($center, $radius);
        }

        if (isset($placement['region']) && is_string($placement['region'])) {
            $sets[] = $map->hexesInRegion($placement['region']);
        }

        if (isset($placement['sheets']) && is_array($placement['sheets'])) {
            $sets[] = $map->hexesOnSheets($placement['sheets']);
        }

        if (isset($placement['west_of']) && is_string($placement['west_of'])) {
            $sets[] = $map->hexesWestOf($placement['west_of']);
        }

        $candidates = [];
        if ($sets !== []) {
            $candidates = $sets[0];
            for ($i = 1, $n = count($sets); $i < $n; $i++) {
                $candidates = array_values(array_intersect($candidates, $sets[$i]));
            }
            // Prefer land hexes (exclude sea hexes) for land placements
            $landOnly = array_values(array_filter(
                $candidates,
                static fn(string $h): bool => ($map->hex($h)['terrain'] ?? 'sea') !== 'sea'
            ));
            if ($landOnly !== []) {
                $candidates = $landOnly;
            }
            sort($candidates, SORT_STRING);
        }

        return [
            'box' => $box,
            'candidate_hexes' => $candidates,
            'default_hex' => $candidates[0] ?? null,
            'air_facility' => (bool) ($placement['air_facility'] ?? false),
            'stacked_with' => isset($placement['stacked_with']) ? (string) $placement['stacked_with'] : null,
            'apart' => isset($placement['apart']) ? (int) $placement['apart'] : null,
            'together' => (bool) ($placement['together'] ?? false),
            'not_within' => is_array($placement['not_within'] ?? null) ? $placement['not_within'] : null,
            'constraint' => isset($placement['constraint']) ? (string) $placement['constraint'] : null,
        ];
    }

    /**
     * @param array<string, bool> $visiting
     * @param string[] $chain
     * @return array<string, mixed>
     */
    private function resolveInheritance(string $slug, array $visiting, array &$chain): array
    {
        if (isset($visiting[$slug])) {
            throw new RuntimeException("Circular scenario extends detected at '{$slug}'.");
        }
        if (!isset($this->rawBySlug[$slug])) {
            throw new RuntimeException("Extended parent scenario not found: '{$slug}'.");
        }

        $visiting[$slug] = true;
        $child = $this->rawBySlug[$slug];

        if (!isset($child['extends']) || !is_string($child['extends']) || $child['extends'] === '') {
            $chain[] = (string) ($child['id'] ?? "scenario:{$slug}");
            return $child;
        }

        $parentSlug = self::toSlug($child['extends']);
        $base = $this->resolveInheritance($parentSlug, $visiting, $chain);
        $chain[] = (string) ($child['id'] ?? "scenario:{$slug}");

        $merged = $base;
        foreach ($child as $key => $val) {
            if ($key === 'sides' && is_array($val) && isset($base['sides']) && is_array($base['sides'])) {
                $mergedSides = $base['sides'];
                foreach (['axis', 'cw'] as $side) {
                    if (isset($val[$side]) && is_array($val[$side])) {
                        $baseSide = is_array($mergedSides[$side] ?? null) ? $mergedSides[$side] : [];
                        // Merge per side sub-block (deployments, trucks, supply, air, reinforcements, special, etc.)
                        $mergedSides[$side] = array_merge($baseSide, $val[$side]);
                    }
                }
                $merged['sides'] = $mergedSides;
            } else {
                $merged[$key] = $val;
            }
        }

        return $merged;
    }

    /**
     * Produces a concrete, initializable setup payload ready for GameState creation.
     *
     * @param array<string, mixed> $scenario
     * @return array<string, mixed>
     */
    private function buildInitializableSetup(array $scenario): array
    {
        $map = $this->loader->mapGraph();
        $oa = $this->loader->oa();
        $startTurn = (int) ($scenario['start']['game_turn'] ?? 1);
        $startOp = (int) ($scenario['start']['opstage'] ?? 1);
        $endTurn = (int) ($scenario['end']['game_turn'] ?? 111);
        $endOp = (int) ($scenario['end']['opstage'] ?? 3);

        $construction = $this->resolveConstruction(is_array($scenario['construction'] ?? null) ? $scenario['construction'] : [], $map);

        $sides = [];
        foreach (['axis', 'cw'] as $side) {
            $sideDef = is_array($scenario['sides'][$side] ?? null) ? $scenario['sides'][$side] : [];
            $sides[$side] = $this->resolveSideSetup($side, $sideDef, $oa, $startTurn, $startOp, $endTurn, $endOp);
        }

        return [
            'start' => ['game_turn' => $startTurn, 'opstage' => $startOp],
            'end' => ['game_turn' => $endTurn, 'opstage' => $endOp],
            'initiative' => $scenario['initiative'] ?? null,
            'construction' => $construction,
            'sides' => $sides,
            'victory' => $scenario['victory'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    private function resolveConstruction(array $raw, MapGraph $map): array
    {
        $portTable = $this->loader->table('port-capacity');
        $portDefaults = [];
        foreach (($portTable['rows'] ?? []) as $row) {
            $portDefaults[(string) $row['port']] = $row;
        }

        $overrides = [];
        foreach (($raw['ports'] ?? []) as $po) {
            $overrides[(string) $po['place']] = (int) $po['efficiency'];
        }

        $ports = [];
        foreach ($map->places() as $pid => $place) {
            if (!($place['port'] ?? false)) {
                continue;
            }
            $lookupKey = str_starts_with($pid, 'alexandria') ? 'alexandria' : $pid;
            $row = $portDefaults[$lookupKey] ?? ($portDefaults['all-others'] ?? ['efficiency_level' => 1, 'max_tons' => 100]);
            $maxLevel = (int) ($row['efficiency_level'] ?? 1);
            $eff = $overrides[$pid] ?? ($overrides[$lookupKey] ?? $maxLevel);

            $ports[$pid] = [
                'place_id' => $pid,
                'name' => $place['name'],
                'hex' => $place['hex'],
                'max_level' => $maxLevel,
                'efficiency' => $eff,
                'max_tons' => (int) ($row['max_tons'] ?? 100),
                'sp_in' => $row['sp_in'] ?? null,
                'sp_out' => $row['sp_out'] ?? null,
            ];
        }

        $fortifications = [];
        foreach (($raw['fortifications'] ?? []) as $f) {
            $resolved = $this->resolvePlacement(is_array($f['placement'] ?? null) ? $f['placement'] : []);
            $fortifications[] = [
                'level' => (int) ($f['level'] ?? 1),
                'count' => (int) ($f['count'] ?? 1),
                'side' => $f['side'] ?? null,
                'up_to' => (bool) ($f['up_to'] ?? false),
                'placement' => $resolved,
            ];
        }

        return [
            'railroad_ends' => $raw['railroad_ends'] ?? 'D3714',
            'ports' => $ports,
            'minefields' => $raw['minefields'] ?? [],
            'minefield_sets' => $raw['minefield_sets'] ?? [],
            'fortifications' => $fortifications,
            'road_hexsides_built' => $raw['road_hexsides_built'] ?? [],
            'railroad_hexsides_built' => $raw['railroad_hexsides_built'] ?? [],
            'railroad_destroyed' => $raw['railroad_destroyed'] ?? [],
            'pipeline_hexes_built' => $raw['pipeline_hexes_built'] ?? [],
            'railroad_pipeline_sources' => $raw['railroad_pipeline_sources'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $sideDef
     * @return array<string, mixed>
     */
    private function resolveSideSetup(
        string $side,
        array $sideDef,
        OARegistry $oa,
        int $startTurn,
        int $startOp,
        int $endTurn,
        int $endOp
    ): array {
        $units = [];
        $unitCount = 0;

        foreach (($sideDef['deployments'] ?? []) as $blockIdx => $block) {
            $placement = $this->resolvePlacement(is_array($block['placement'] ?? null) ? $block['placement'] : []);
            $blockTrucks = is_array($block['trucks'] ?? null) ? $block['trucks'] : [];
            $blockUnits = [];

            foreach (($block['units'] ?? []) as $entry) {
                $expanded = $this->expandUnitEntry($entry, $oa);
                foreach ($expanded as $uRec) {
                    $blockUnits[] = $uRec;
                }
            }

            $units[] = [
                'block_index' => $blockIdx,
                'placement' => $placement,
                'trucks' => [
                    'light' => (int) ($blockTrucks['light'] ?? 0),
                    'medium' => (int) ($blockTrucks['medium'] ?? 0),
                    'heavy' => (int) ($blockTrucks['heavy'] ?? 0),
                ],
                'units' => $blockUnits,
                'notes' => $block['notes'] ?? [],
            ];
            $unitCount += count($blockUnits);
        }

        // Second/third-line trucks
        $truckBlocks = [];
        foreach (($sideDef['trucks'] ?? []) as $tb) {
            $truckBlocks[] = [
                'placement' => $this->resolvePlacement(is_array($tb['placement'] ?? null) ? $tb['placement'] : []),
                'trucks' => [
                    'light' => (int) ($tb['trucks']['light'] ?? 0),
                    'medium' => (int) ($tb['trucks']['medium'] ?? 0),
                    'heavy' => (int) ($tb['trucks']['heavy'] ?? 0),
                ],
                'use' => (string) ($tb['use'] ?? 'any'),
                'notes' => $tb['notes'] ?? [],
            ];
        }

        // Supply dumps & pools
        $supplyBlocks = [];
        foreach (($sideDef['supply'] ?? []) as $sb) {
            $supplyBlocks[] = [
                'placement' => $this->resolvePlacement(is_array($sb['placement'] ?? null) ? $sb['placement'] : []),
                'kind' => (string) ($sb['kind'] ?? 'dump'),
                'count' => (int) ($sb['count'] ?? 1),
                'pooled' => (bool) ($sb['pooled'] ?? false),
                'ammo' => (int) ($sb['ammo'] ?? 0),
                'fuel' => (int) ($sb['fuel'] ?? 0),
                'stores' => (int) ($sb['stores'] ?? 0),
                'water' => (int) ($sb['water'] ?? 0),
                'notes' => $sb['notes'] ?? [],
            ];
        }

        // Repair facilities
        $repairFacilities = [];
        foreach (($sideDef['repair'] ?? []) as $rep) {
            $repairFacilities[] = [
                'kind' => (string) ($rep['kind'] ?? 'temporary'),
                'placement' => $this->resolvePlacement(is_array($rep['placement'] ?? null) ? $rep['placement'] : []),
            ];
        }

        // Air setup (facilities + planes + pilots + sgsus + malta)
        $air = $this->resolveAirSetup($side, is_array($sideDef['air'] ?? null) ? $sideDef['air'] : [], $oa);

        // Reinforcements: combine custom scenario arrivals with errata-patched reinforcement-schedule.json
        $reinforcements = $this->resolveReinforcements(
            $side,
            is_array($sideDef['arrivals'] ?? null) ? $sideDef['arrivals'] : [],
            $oa,
            $startTurn,
            $startOp,
            $endTurn,
            $endOp
        );

        return [
            'deployments' => $units,
            'deployed_unit_count' => $unitCount,
            'trucks' => $truckBlocks,
            'supply' => $supplyBlocks,
            'repair' => $repairFacilities,
            'air' => $air,
            'fleet' => $sideDef['fleet'] ?? [],
            'reinforcements' => $reinforcements,
            'reinforcement_notes' => $sideDef['reinforcements'] ?? [],
            'broken_down' => $sideDef['broken_down'] ?? [],
            'release' => $sideDef['release'] ?? null,
            'special' => $sideDef['special'] ?? [],
        ];
    }

    /**
     * Expands a single scenario deployment unitEntry (handling unit/formation, alone,
     * consists_of, less, detached, assigned, attached, under, status, toe).
     *
     * @param array<string, mixed> $entry
     * @return array<int, array<string, mixed>>
     */
    private function expandUnitEntry(array $entry, OARegistry $oa): array
    {
        $selected = [];

        if (isset($entry['formation']) && is_string($entry['formation'])) {
            [$nation, $fid] = explode(':', $entry['formation'], 2);
            $form = $oa->formation($nation, $fid);
            if ($form !== null) {
                foreach ($form['unit_ids'] as $uid) {
                    $selected[$uid] = ['unit_id' => $uid, 'parent_override' => null];
                }
            }
        } elseif (isset($entry['unit']) && is_string($entry['unit'])) {
            $headId = $entry['unit'];
            $headUnder = isset($entry['under']) && is_string($entry['under']) ? $entry['under'] : null;

            if (!empty($entry['alone'])) {
                if ($oa->unit($headId) !== null) {
                    $selected[$headId] = ['unit_id' => $headId, 'parent_override' => $headUnder];
                }
            } elseif (isset($entry['consists_of']) && is_array($entry['consists_of'])) {
                if ($oa->unit($headId) !== null) {
                    $selected[$headId] = ['unit_id' => $headId, 'parent_override' => $headUnder];
                }
                foreach ($entry['consists_of'] as $subId) {
                    foreach ($oa->subtreeUnits((string) $subId) as $uid) {
                        $selected[$uid] = ['unit_id' => $uid, 'parent_override' => $uid === $subId ? $headId : null];
                    }
                }
            } else {
                foreach ($oa->subtreeUnits($headId) as $uid) {
                    $selected[$uid] = [
                        'unit_id' => $uid,
                        'parent_override' => $uid === $headId ? $headUnder : null,
                    ];
                }
            }
        }

        // Exclude 'less' and 'detached' subtrees
        foreach (['less', 'detached'] as $exclKey) {
            if (isset($entry[$exclKey]) && is_array($entry[$exclKey])) {
                foreach ($entry[$exclKey] as $exId) {
                    foreach ($oa->subtreeUnits((string) $exId) as $uid) {
                        unset($selected[$uid]);
                    }
                }
            }
        }

        // Add 'assigned' and 'attached' subtrees
        $headId = isset($entry['unit']) && is_string($entry['unit']) ? $entry['unit'] : null;
        foreach (['assigned', 'attached'] as $addKey) {
            if (isset($entry[$addKey]) && is_array($entry[$addKey])) {
                foreach ($entry[$addKey] as $addId) {
                    foreach ($oa->subtreeUnits((string) $addId) as $uid) {
                        $selected[$uid] = [
                            'unit_id' => $uid,
                            'parent_override' => ($uid === $addId && $headId !== null) ? $headId : null,
                        ];
                    }
                }
            }
        }

        $out = [];
        foreach ($selected as $uid => $meta) {
            $isHead = ($headId !== null && $uid === $headId);
            $out[] = [
                'unit_id' => $uid,
                'parent_override' => $meta['parent_override'],
                'status_override' => $entry['status'] ?? null,
                'toe_override' => $isHead && isset($entry['toe']) ? $entry['toe'] : null,
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $airDef
     * @return array<string, mixed>
     */
    private function resolveAirSetup(string $side, array $airDef, OARegistry $oa): array
    {
        $fixedTable = $this->loader->table('fixed-air-facilities');
        $fixedById = [];
        foreach (($fixedTable['rows'] ?? []) as $row) {
            $fixedById[(string) $row['id']] = $row;
        }

        $offMapTable = $this->loader->table('air-off-map-distances');
        $cwOffMapById = [];
        foreach (($offMapTable['commonwealth_bases'] ?? []) as $row) {
            $cwOffMapById[(string) $row['id']] = $row;
        }

        $facilities = [];
        foreach (($airDef['facilities'] ?? []) as $idx => $fac) {
            if (isset($fac['fixed'])) {
                $fid = (string) $fac['fixed'];
                if (isset($fixedById[$fid])) {
                    $f = $fixedById[$fid];
                    $facilities[] = [
                        'id' => $fid,
                        'name' => (string) $f['name'],
                        'side' => $side,
                        'kind' => (string) $f['kind'],
                        'area' => (string) $f['area'],
                        'hex' => $f['hex'] ?? null,
                        'box' => $f['box'] ?? null,
                        'max_capacity' => $fac['capacity'] ?? ($f['max_capacity'] ?? null),
                        'fixed' => true,
                    ];
                } elseif (isset($cwOffMapById[$fid])) {
                    $b = $cwOffMapById[$fid];
                    $facilities[] = [
                        'id' => $fid,
                        'name' => (string) $b['name'],
                        'side' => $side,
                        'kind' => !empty($b['flying_boat_basin']) ? 'flying-boat-basin' : 'airfield',
                        'area' => 'off-map',
                        'hex' => null,
                        'entry_hex' => $b['entry_hex'] ?? null,
                        'distance_hexes' => (int) ($b['hexes'] ?? 0),
                        'max_capacity' => $fac['capacity'] ?? ($b['max_squadrons'] ?? null),
                        'fixed' => true,
                    ];
                }
            } elseif (isset($fac['hex'])) {
                $kind = (string) $fac['kind'];
                $defaultCap = match ($kind) {
                    'airfield' => 6,
                    'flying-boat-basin' => 3,
                    default => 1,
                };
                $facilities[] = [
                    'id' => $side . '_af_' . $fac['hex'] . '_' . $idx,
                    'name' => (string) ($fac['name'] ?? $fac['hex']),
                    'side' => $side,
                    'kind' => $kind,
                    'area' => 'on_map',
                    'hex' => (string) $fac['hex'],
                    'box' => null,
                    'max_capacity' => isset($fac['capacity']) ? (int) $fac['capacity'] : $defaultCap,
                    'fixed' => false,
                ];
            } elseif (isset($fac['count'], $fac['placement'])) {
                $kind = (string) $fac['kind'];
                $defaultCap = match ($kind) {
                    'airfield' => 6,
                    'flying-boat-basin' => 3,
                    default => 1,
                };
                $facilities[] = [
                    'id' => $side . '_af_place_' . $idx,
                    'name' => (string) ($fac['name'] ?? ucfirst($kind)),
                    'side' => $side,
                    'kind' => $kind,
                    'area' => 'on_map',
                    'count' => (int) $fac['count'],
                    'placement' => $this->resolvePlacement($fac['placement']),
                    'max_capacity' => isset($fac['capacity']) ? (int) $fac['capacity'] : $defaultCap,
                    'fixed' => false,
                ];
            }
        }

        $planes = [];
        foreach (($airDef['planes'] ?? []) as $p) {
            $aid = isset($p['aircraft_id']) ? (string) $p['aircraft_id'] : null;
            $stats = $aid !== null ? $oa->aircraft($aid) : (isset($p['type']) ? $oa->aircraft((string) $p['type']) : null);
            $planes[] = $p + ['aircraft_stats' => $stats];
        }

        return [
            'facilities' => $facilities,
            'planes' => $planes,
            'pilots' => $airDef['pilots'] ?? [],
            'sgsu' => $airDef['sgsu'] ?? 0,
            'malta' => $airDef['malta'] ?? null,
            'refit_from' => $airDef['refit_from'] ?? null,
            'raw' => $airDef,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $customArrivals
     * @return array<int, array<string, mixed>>
     */
    private function resolveReinforcements(
        string $side,
        array $customArrivals,
        OARegistry $oa,
        int $startTurn,
        int $startOp,
        int $endTurn,
        int $endOp
    ): array {
        $overriddenUnits = [];
        $events = [];

        foreach ($customArrivals as $arr) {
            $t = (int) ($arr['at']['game_turn'] ?? 0);
            $op = (int) ($arr['at']['opstage'] ?? 1);
            $expandedIds = [];
            foreach (($arr['units'] ?? []) as $uid) {
                $overriddenUnits[(string) $uid] = true;
                foreach ($oa->subtreeUnits((string) $uid) as $sub) {
                    $expandedIds[] = $sub;
                    $overriddenUnits[$sub] = true;
                }
            }
            $events[] = [
                'source' => 'scenario_arrival',
                'side' => $side,
                'game_turn' => $t,
                'opstage' => $op,
                'kind' => 'arrives',
                'units' => array_values(array_unique($expandedIds)),
                'placement' => $this->resolvePlacement(is_array($arr['placement'] ?? null) ? $arr['placement'] : []),
                'trucks' => $arr['trucks'] ?? null,
                'notes' => $arr['notes'] ?? [],
            ];
        }

        $schedule = $this->loader->table('reinforcement-schedule', true);
        foreach (($schedule['rows'] ?? []) as $row) {
            if (($row['side'] ?? '') !== $side) {
                continue;
            }
            $t = (int) ($row['game_turn'] ?? 0);
            $op = (int) ($row['opstage'] ?? 1);
            if (!self::timeInRange($t, $op, $startTurn, $startOp, $endTurn, $endOp)) {
                continue;
            }
            $rowUnits = is_array($row['units'] ?? null) ? $row['units'] : [];
            if (($row['kind'] ?? '') === 'arrives' && $rowUnits !== []) {
                $filtered = array_values(array_filter(
                    $rowUnits,
                    static fn(string $uid): bool => !isset($overriddenUnits[$uid])
                ));
                if ($filtered === []) {
                    continue;
                }
                $rowUnits = $filtered;
            }

            $events[] = [
                'source' => 'schedule',
                'side' => $side,
                'game_turn' => $t,
                'opstage' => $op,
                'kind' => (string) ($row['kind'] ?? 'arrives'),
                'units' => $rowUnits,
                'trucks' => $row['trucks'] ?? null,
                'transport' => $row['transport'] ?? null,
                'notes' => $row['notes'] ?? [],
            ];
        }

        usort($events, static function (array $a, array $b): int {
            $c = $a['game_turn'] <=> $b['game_turn'];
            return $c !== 0 ? $c : ($a['opstage'] <=> $b['opstage']);
        });

        return $events;
    }

    private static function timeInRange(int $t, int $op, int $startT, int $startOp, int $endT, int $endOp): bool
    {
        $v = $t * 10 + $op;
        return $v >= ($startT * 10 + $startOp) && $v <= ($endT * 10 + $endOp);
    }

    private static function toSlug(string $idOrSlug): string
    {
        return str_starts_with($idOrSlug, 'scenario:') ? substr($idOrSlug, 9) : $idOrSlug;
    }
}
