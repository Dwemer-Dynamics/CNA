<?php

declare(strict_types=1);

namespace CNA\Engine;

use CNA\Data\DataLoader;
use CNA\Data\MapGraph;
use CNA\Data\OARegistry;
use InvalidArgumentException;

/**
 * Authoritative CNA GameState value object implementing docs/ARCHITECTURE.md §4.
 *
 * Pure JSON-serializable state container with scenario hydration, deep snapshot
 * cloning, causal event recording, and spatial/rules query helpers.
 */
final class GameState
{
    public const int SCHEMA_VERSION = 1;

    /** @var array<string, mixed> */
    private array $data;

    /** @var list<array<string, mixed>> */
    private array $pendingEvents = [];

    /** @var array<string, array<string, true>>|null Lazy hex => [unitId => true] index */
    private ?array $hexIndex = null;

    /** @var array<string, array<string, true>>|null Lazy parentId => [unitId => true] index */
    private ?array $parentIndex = null;

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(array $data)
    {
        $this->data = self::normalizeSchema($data);
    }

    private function invalidateUnitIndexes(): void
    {
        $this->hexIndex = null;
        $this->parentIndex = null;
    }

    private function ensureUnitIndexes(): void
    {
        if ($this->hexIndex !== null && $this->parentIndex !== null) {
            return;
        }
        $hexIdx = [];
        $parentIdx = [];
        foreach ($this->data['units'] as $id => $u) {
            $h = $u['hex'] ?? null;
            if (is_string($h) && $h !== '') {
                $hexIdx[$h][$id] = true;
            }
            $p = $u['parent_id'] ?? null;
            if (is_string($p) && $p !== '') {
                $parentIdx[$p][$id] = true;
            }
        }
        $this->hexIndex = $hexIdx;
        $this->parentIndex = $parentIdx;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    /**
     * Creates a blank default state (useful for unit tests and scenario hydration).
     *
     * @param array<string, mixed> $overrides
     */
    public static function empty(array $overrides = []): self
    {
        $seed = isset($overrides['seed']) ? (int) $overrides['seed'] : 19400913;
        $rng = Rng::fromSeed($seed);

        $base = [
            'schema_version' => self::SCHEMA_VERSION,
            'campaign_id' => (string) ($overrides['campaign_id'] ?? 'campaign-' . bin2hex(random_bytes(4))),
            'scenario_id' => (string) ($overrides['scenario_id'] ?? 'scenario:grazianis-offensive'),
            'mode' => (string) ($overrides['mode'] ?? 'spectator'),
            'human_side' => $overrides['human_side'] ?? null,
            'human_roles' => $overrides['human_roles'] ?? [],
            'fow_tainted' => (bool) ($overrides['fow_tainted'] ?? false),
            'turn' => (int) ($overrides['turn'] ?? 1),
            'opstage' => (int) ($overrides['opstage'] ?? 1),
            'phase' => (string) ($overrides['phase'] ?? SequenceOfPlay::GT_STORES_AND_PRODUCTION),
            'active_side' => $overrides['active_side'] ?? null,
            'initiative' => [
                'axis_rating' => 1,
                'cw_rating' => 3,
                'winner' => null,
                'first_side' => null,
                'second_side' => null,
                'declared' => ['axis' => null, 'cw' => null],
                'fixed_side' => null,
                'fixed_through' => null,
                'rommel_in_germany' => false,
                'rommel_raid_penalty_turns' => 0,
            ],
            'weather' => [
                'season' => 'autumn',
                'condition' => 'normal',
                'affected_sheets' => [],
                'delta_sandstorm_is_normal' => false,
                'water_mult' => 1,
            ],
            'rng' => $rng->toArray(),
            'rules_options' => [
                'full_logistics' => (bool) ($overrides['rules_options']['full_logistics'] ?? true),
                'full_air' => (bool) ($overrides['rules_options']['full_air'] ?? true),
                'pasta_rule' => (bool) ($overrides['rules_options']['pasta_rule'] ?? true),
            ],
            'units' => [],
            'logistics' => [
                'dumps' => [],
                'convoys' => [],
                'ports' => [],
                'railroad' => [
                    'cw_railhead' => 'D3714',
                    'axis_railhead' => null,
                    'damaged_hexes' => [],
                    'trains_used' => 0,
                ],
                'pipeline' => [
                    'end_hex' => 'D3714',
                    'damaged_hexes' => [],
                ],
                'wells' => [],
                'shipping' => [
                    'axis_convoy_level' => 1,
                    'axis_planned_tons' => 0.0,
                    'axis_arrived_tons' => 0.0,
                    'axis_sunk_tons' => 0.0,
                    'coastal_ships' => [],
                    'cw_fleet_status' => [],
                ],
                'production' => [
                    'axis' => ['pools' => [], 'in_transit' => [], 'lifetime_used' => []],
                    'cw' => ['pools' => [], 'in_transit' => [], 'lifetime_used' => []],
                ],
                'evaporation_log' => [],
            ],
            'air' => [
                'facilities' => [],
                'squadrons' => [],
                'malta' => [
                    'status' => 'active',
                    'axis_commitment_level' => 0,
                    'cw_availability' => 0,
                    'airfield_damage' => 0,
                    'raids_this_turn' => 0,
                ],
                'active_missions' => [],
            ],
            'markers' => [
                'minefields' => [],
                'fortifications' => [],
                'broken_vehicles' => [],
                'prisoners' => ['axis_held' => [], 'cw_held' => []],
                'raiders' => [],
                'construction' => [],
                'road_hexsides_built' => [],
                'damaged_roads' => [],
                'repair_facilities' => [
                    'major' => ['E3613', 'E3714', 'E1730', 'E1829', 'E1830', 'E1930', 'E1931', 'C4807'],
                    'temporary' => [],
                ],
            ],
            'pending_combats' => [],
            'hex_control' => [],
            'victory' => [
                'status' => 'ongoing',
                'level' => null,
                'axis_vp' => 0.0,
                'cw_vp' => 0.0,
                'details' => [],
            ],
            'stats' => [
                'events_total' => 0,
                'combats_total' => 0,
                'dice_rolled' => 0,
                'llm_calls' => 0,
            ],
        ];

        $merged = array_replace_recursive($base, $overrides);
        return new self($merged);
    }

    /**
     * Hydrates a full campaign GameState from a canonical scenario JSON + OA + Map data.
     *
     * @param array<string, mixed> $options
     */
    public static function fromScenario(DataLoader $data, string $scenarioId, array $options = []): self
    {
        $scenario = $data->scenario($scenarioId, true);
        $setup = is_array($scenario['setup'] ?? null) ? $scenario['setup'] : [];
        $map = $data->mapGraph();
        $oa = $data->oa();

        $startTurn = (int) ($scenario['start']['game_turn'] ?? 1);
        $startOpStage = (int) ($scenario['start']['opstage'] ?? 1);

        $calendar = $data->table('calendar');
        $seasons = $data->table('seasons');
        $season = SequenceOfPlay::seasonForTurn($calendar, $seasons, $startTurn);

        // Mid-turn scenario starts (opstage > 1, e.g. GT 26.3 / 57.3) begin at OP_INITIATIVE
        // so GT-start phases (and illegal GT 26 Axis naval convoy §61.44) do not fire mid-turn.
        $defaultPhase = $startOpStage > 1
            ? SequenceOfPlay::OP_INITIATIVE
            : SequenceOfPlay::GT_STORES_AND_PRODUCTION;

        $state = self::empty([
            'campaign_id' => (string) ($options['campaign_id'] ?? ('cna-' . bin2hex(random_bytes(4)))),
            'scenario_id' => (string) ($scenario['id'] ?? $scenarioId),
            'mode' => (string) ($options['mode'] ?? 'spectator'),
            'human_side' => $options['human_side'] ?? null,
            'human_roles' => $options['human_roles'] ?? [],
            'seed' => isset($options['seed']) ? (int) $options['seed'] : 19400913,
            'turn' => $startTurn,
            'opstage' => $startOpStage,
            'phase' => (string) ($options['phase'] ?? $defaultPhase),
            'rules_options' => $options['rules_options'] ?? [],
        ]);

        $state->data['weather']['season'] = $season;
        $state->data['weather']['condition'] = 'normal';
        $state->data['weather']['water_mult'] = 1;

        // Scenario fixed initiative
        if (isset($scenario['initiative']['side'])) {
            $initSide = (string) $scenario['initiative']['side'];
            $state->data['initiative']['winner'] = $initSide;
            $state->data['initiative']['first_side'] = $initSide;
            $state->data['initiative']['second_side'] = $initSide === 'axis' ? 'cw' : 'axis';
            $state->data['initiative']['fixed_side'] = $initSide;
            $state->data['initiative']['fixed_through'] = $scenario['initiative']['through'] ?? null;
            if ($startOpStage > 1) {
                $state->data['active_side'] = $initSide;
            }
        }

        // Construction baseline: roads, rail, pipeline
        $construction = is_array($scenario['construction'] ?? null) ? $scenario['construction'] : [];
        if (!empty($construction['road_hexsides_built']) && is_array($construction['road_hexsides_built'])) {
            $state->data['markers']['road_hexsides_built'] = array_values($construction['road_hexsides_built']);
        }
        if (!empty($construction['railroad_hexsides_built']) && is_array($construction['railroad_hexsides_built'])) {
            $state->data['logistics']['railroad']['built_hexsides'] = array_values($construction['railroad_hexsides_built']);
        }
        if (!empty($construction['railroad_destroyed']) && is_array($construction['railroad_destroyed'])) {
            $state->data['logistics']['railroad']['damaged_hexes'] = array_values(array_map('strval', $construction['railroad_destroyed']));
        }
        if (!empty($construction['pipeline_hexes_built']) && is_array($construction['pipeline_hexes_built'])) {
            $state->data['logistics']['pipeline']['hexes'] = array_values(array_map('strval', $construction['pipeline_hexes_built']));
        }

        // 1. Hydrate side deployments using ScenarioLoader's fully resolved setup
        $unitCharRows = self::indexUnitCharacteristics($data->table('unit-characteristics'));
        $weaponRows = self::indexWeaponSystems($data->table('weapon-systems'));
        $tecTable = $data->table('terrain-effects', true);
        $stackCeilings = [];
        foreach (($tecTable['rows'] ?? []) as $tRow) {
            if (($tRow['kind'] ?? '') === 'hex' && isset($tRow['terrain'])) {
                $stackCeilings[(string) $tRow['terrain']] = (float) ($tRow['stacking'] ?? 6.0);
            }
        }

        $deferredBlocks = [];

        foreach (['axis', 'cw'] as $side) {
            $setupDeployments = $setup['sides'][$side]['deployments'] ?? null;
            if (!is_array($setupDeployments)) {
                continue;
            }

            foreach ($setupDeployments as $depIdx => $dep) {
                $placement = is_array($dep['placement'] ?? null) ? $dep['placement'] : [];
                if (!empty($placement['stacked_with'])) {
                    $deferredBlocks[] = ['side' => $side, 'depIdx' => $depIdx, 'dep' => $dep];
                    continue;
                }
                self::hydrateDeploymentBlock($state, $oa, $map, $side, $depIdx, $dep, $unitCharRows, $weaponRows, $stackCeilings, $startTurn);
            }
        }

        // Resolve deferred stacked_with blocks (e.g. Rommel stacked_with: "german-unit")
        foreach ($deferredBlocks as $item) {
            $side = (string) $item['side'];
            $depIdx = (int) $item['depIdx'];
            $dep = $item['dep'];
            $stackedWith = strtolower((string) ($dep['placement']['stacked_with'] ?? ''));
            $anchorHex = self::findStackedWithHex($state, $side, $stackedWith);
            if ($anchorHex !== null) {
                $dep['placement']['candidate_hexes'] = [$anchorHex];
                $dep['placement']['default_hex'] = $anchorHex;
            }
            self::hydrateDeploymentBlock($state, $oa, $map, $side, $depIdx, $dep, $unitCharRows, $weaponRows, $stackCeilings, $startTurn);
        }

        // 2. Initialize ports from port-capacity.json + scenario overrides + Tobruk San Giorgio (R-027)
        //    Derive port side from deployed unit occupation / proximity!
        self::hydratePorts($state, $data, $map, $scenario, $setup, $construction);

        // 3. Hydrate railroad connectivity & cw_railhead east of destroyed / Axis-held rail hexes
        self::hydrateRailroadAndPipeline($state, $map, $construction);

        // 4. Hydrate starting fortifications (filter sea, exclude perimeter center, infer side from units)
        self::hydrateFortifications($state, $map, $setup, $construction);

        // 5. Hydrate starting minefields (both minefield_sets and flat string / structured minefields)
        self::hydrateMinefields($state, $data, $map, $construction);

        // 6. Hydrate fixed & scenario air facilities, Malta status, and starting squadrons (§§34–44)
        self::hydrateAirSetup($state, $data, $map, $scenario);

        // 7. Hydrate starting supply dumps (after units & airfields so placements avoid enemy hexes!)
        self::hydrateSupplyDumps($state, $data, $map, $scenario, $setup, $startTurn);

        // 8. Hydrate scenario truck pools (sides.*.trucks) into 3–4 regional supply convoys per side
        self::hydrateRegionalConvoys($state, $map, $setup);

        // 9. Initialize persistent hex_control from ports and deployed active combat units
        foreach ($state->data['logistics']['ports'] as $port) {
            $pHex = (string) ($port['hex'] ?? '');
            $pSide = (string) ($port['side'] ?? '');
            if ($pHex !== '' && $map->hasHex($pHex) && in_array($pSide, ['axis', 'cw'], true)) {
                $state->data['hex_control'][$pHex] = $pSide;
            }
        }
        foreach ($state->data['units'] as $u) {
            $uHex = (string) ($u['hex'] ?? '');
            if ($uHex === '' || !$map->hasHex($uHex)) {
                continue;
            }
            if ($state->isCombatUnit($u)) {
                $state->data['hex_control'][$uHex] = (string) $u['side'];
            }
        }

        // Initial spotting refresh
        FogOfWar::refreshSpotting($state, $map);

        $state->recordEvent(
            'system',
            'engine',
            "Initialized scenario {$state->data['scenario_id']} at GT {$startTurn} OpStage {$startOpStage} ({$season}).",
            'SPI 59.0',
            null,
            ['turn' => $startTurn, 'opstage' => $startOpStage, 'units' => count($state->data['units'])]
        );

        return $state;
    }

    /**
     * Deep snapshot clone of the entire GameState.
     * PHP arrays of scalars/arrays are copy-on-write value types.
     */
    public function cloneState(): self
    {
        return new self($this->data);
    }

    /**
     * Replaces the underlying state array in place and invalidates spatial caches.
     *
     * @param array<string, mixed> $data
     */
    public function replaceFromArray(array $data): void
    {
        $this->data = $data;
        $this->invalidateUnitIndexes();
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->data;
    }

    // -------------------------------------------------------------------------
    // Core accessors & mutators
    // -------------------------------------------------------------------------

    public function campaignId(): string { return (string) $this->data['campaign_id']; }
    public function scenarioId(): string { return (string) $this->data['scenario_id']; }
    public function mode(): string { return (string) $this->data['mode']; }
    public function humanSide(): ?string { return $this->data['human_side']; }
    public function turn(): int { return (int) $this->data['turn']; }
    public function opstage(): int { return (int) $this->data['opstage']; }
    public function phase(): string { return (string) $this->data['phase']; }
    public function activeSide(): ?string { return $this->data['active_side']; }

    public function setTurn(int $turn): void { $this->data['turn'] = $turn; }
    public function setOpstage(int $opstage): void { $this->data['opstage'] = $opstage; }
    public function setPhase(string $phase): void { $this->data['phase'] = $phase; }
    public function setActiveSide(?string $side): void { $this->data['active_side'] = $side; }

    /** @return array<string, mixed> */
    public function initiative(): array { return $this->data['initiative']; }
    /** @param array<string, mixed> $init */
    public function setInitiative(array $init): void { $this->data['initiative'] = $init; }

    /** @return array<string, mixed> */
    public function weather(): array { return $this->data['weather']; }
    /** @param array<string, mixed> $weather */
    public function setWeather(array $weather): void { $this->data['weather'] = $weather; }

    /** @return array<string, bool> */
    public function rulesOptions(): array { return $this->data['rules_options']; }

    /** @return array<string, array<string, mixed>> */
    public function units(): array { return $this->data['units']; }

    /** @return ?array<string, mixed> */
    public function unit(string $unitId): ?array { return $this->data['units'][$unitId] ?? null; }

    /** @param array<string, mixed> $unit */
    public function setUnit(string $unitId, array $unit): void
    {
        if ($this->hexIndex !== null || $this->parentIndex !== null) {
            $old = $this->data['units'][$unitId] ?? null;
            if ($this->hexIndex !== null) {
                $oldHex = $old['hex'] ?? null;
                $newHex = $unit['hex'] ?? null;
                if ($oldHex !== $newHex) {
                    if (is_string($oldHex) && $oldHex !== '') {
                        unset($this->hexIndex[$oldHex][$unitId]);
                        if (empty($this->hexIndex[$oldHex])) {
                            unset($this->hexIndex[$oldHex]);
                        }
                    }
                    if (is_string($newHex) && $newHex !== '') {
                        $this->hexIndex[$newHex][$unitId] = true;
                    }
                } elseif (is_string($newHex) && $newHex !== '' && !isset($this->hexIndex[$newHex][$unitId])) {
                    $this->hexIndex[$newHex][$unitId] = true;
                }
            }
            if ($this->parentIndex !== null) {
                $oldParent = $old['parent_id'] ?? null;
                $newParent = $unit['parent_id'] ?? null;
                if ($oldParent !== $newParent) {
                    if (is_string($oldParent) && $oldParent !== '') {
                        unset($this->parentIndex[$oldParent][$unitId]);
                        if (empty($this->parentIndex[$oldParent])) {
                            unset($this->parentIndex[$oldParent]);
                        }
                    }
                    if (is_string($newParent) && $newParent !== '') {
                        $this->parentIndex[$newParent][$unitId] = true;
                    }
                } elseif (is_string($newParent) && $newParent !== '' && !isset($this->parentIndex[$newParent][$unitId])) {
                    $this->parentIndex[$newParent][$unitId] = true;
                }
            }
        }
        $this->data['units'][$unitId] = $unit;
    }

    public function removeUnit(string $unitId): void
    {
        if (isset($this->data['units'][$unitId])) {
            $old = $this->data['units'][$unitId];
            if ($this->hexIndex !== null) {
                $oldHex = $old['hex'] ?? null;
                if (is_string($oldHex) && $oldHex !== '') {
                    unset($this->hexIndex[$oldHex][$unitId]);
                    if (empty($this->hexIndex[$oldHex])) {
                        unset($this->hexIndex[$oldHex]);
                    }
                }
            }
            if ($this->parentIndex !== null) {
                $oldParent = $old['parent_id'] ?? null;
                if (is_string($oldParent) && $oldParent !== '') {
                    unset($this->parentIndex[$oldParent][$unitId]);
                    if (empty($this->parentIndex[$oldParent])) {
                        unset($this->parentIndex[$oldParent]);
                    }
                }
            }
            unset($this->data['units'][$unitId]);
        }
    }

    /** @return array<string, mixed> */
    public function logistics(): array { return $this->data['logistics']; }
    /** @param array<string, mixed> $logistics */
    public function setLogistics(array $logistics): void { $this->data['logistics'] = $logistics; }

    /** @return array<string, mixed> */
    public function air(): array { return $this->data['air']; }
    /** @param array<string, mixed> $air */
    public function setAir(array $air): void { $this->data['air'] = $air; }

    /** @return array<string, mixed> */
    public function markers(): array { return $this->data['markers']; }
    /** @param array<string, mixed> $markers */
    public function setMarkers(array $markers): void { $this->data['markers'] = $markers; }

    /** @return array<string, string> */
    public function hexControl(): array { return is_array($this->data['hex_control'] ?? null) ? $this->data['hex_control'] : []; }

    public function hexOwner(string $hexId): ?string
    {
        $owner = $this->data['hex_control'][$hexId] ?? null;
        return is_string($owner) && $owner !== '' ? $owner : null;
    }

    /**
     * Records persistent hex ownership and dynamically flips any port located in `$hexId`.
     *
     * @return list<array<string, mixed>>
     */
    public function updateHexControl(string $hexId, string $side, bool $emitPortEvent = true): array
    {
        if ($hexId === '' || !in_array($side, ['axis', 'cw'], true)) {
            return [];
        }
        $this->data['hex_control'][$hexId] = $side;
        $events = [];

        if (isset($this->data['logistics']['ports']) && is_array($this->data['logistics']['ports'])) {
            foreach ($this->data['logistics']['ports'] as $pid => &$port) {
                if (($port['hex'] ?? '') === $hexId && ($port['side'] ?? '') !== $side) {
                    $prevSide = (string) ($port['side'] ?? 'unknown');
                    $port['side'] = $side;
                    if ($emitPortEvent) {
                        $events[] = $this->recordEvent(
                            'logistics',
                            $side,
                            "Port {$pid} ({$hexId}) captured by " . strtoupper($side) . " (previously " . strtoupper($prevSide) . ').',
                            'SPI 55.1',
                            ['port' => $pid, 'side' => $prevSide],
                            ['port' => $pid, 'side' => $side],
                            'port_captured',
                            ['port_id' => $pid, 'hex' => $hexId, 'side' => $side]
                        );
                    }
                }
            }
            unset($port);
        }

        return $events;
    }

    /** @return array<string, mixed> */
    public function victory(): array { return $this->data['victory']; }
    /** @param array<string, mixed> $victory */
    public function setVictory(array $victory): void { $this->data['victory'] = $victory; }

    /** @return array<string, mixed> */
    public function stats(): array { return $this->data['stats']; }

    public function incrementCombats(): void
    {
        $this->data['stats']['combats_total'] = (int) ($this->data['stats']['combats_total'] ?? 0) + 1;
    }

    public function getRng(): Rng
    {
        return Rng::fromArray($this->data['rng']);
    }

    public function syncRng(Rng $rng): void
    {
        $arr = $rng->toArray();
        $this->data['rng'] = $arr;
        $this->data['stats']['dice_rolled'] = $arr['calls'];
    }

    // -------------------------------------------------------------------------
    // Causal Event Recording
    // -------------------------------------------------------------------------

    /**
     * Records a structured causal event into the state's pending event buffer.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function recordEvent(
        string $category,
        string $actor,
        string $summary,
        ?string $ruleRef = null,
        mixed $prev = null,
        mixed $next = null,
        ?string $cause = null,
        array $payload = []
    ): array {
        $this->data['stats']['events_total'] = (int) ($this->data['stats']['events_total'] ?? 0) + 1;
        $event = [
            'seq' => $this->data['stats']['events_total'],
            'turn' => $this->turn(),
            'opstage' => $this->opstage(),
            'phase' => $this->phase(),
            'category' => $category,
            'actor' => $actor,
            'rule_ref' => $ruleRef,
            'summary' => $summary,
            'cause' => $cause ?? $summary,
            'prev' => $prev,
            'next' => $next,
            'payload' => $payload,
        ];
        $this->pendingEvents[] = $event;
        return $event;
    }

    /**
     * Returns and clears events recorded since the last drain.
     *
     * @return list<array<string, mixed>>
     */
    public function drainEvents(): array
    {
        $events = $this->pendingEvents;
        $this->pendingEvents = [];
        return $events;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function peekEvents(): array
    {
        return $this->pendingEvents;
    }

    // -------------------------------------------------------------------------
    // Spatial & Rules Query Helpers
    // -------------------------------------------------------------------------

    /**
     * Returns all on-map units in a hex (optionally filtered by side and active status).
     *
     * @return array<string, array<string, mixed>>
     */
    public function unitsInHex(string $hexId, ?string $side = null, bool $activeOnly = true): array
    {
        $this->ensureUnitIndexes();
        $ids = $this->hexIndex[$hexId] ?? null;
        if ($ids === null) {
            return [];
        }
        $result = [];
        foreach ($ids as $id => $_) {
            $u = $this->data['units'][$id] ?? null;
            if ($u === null) {
                continue;
            }
            if ($side !== null && ($u['side'] ?? null) !== $side) {
                continue;
            }
            if ($activeOnly && in_array($u['status'] ?? 'active', ['eliminated', 'surrendered', 'withdrawn', 'reinforcement', 'broken_down'], true)) {
                continue;
            }
            $result[$id] = $u;
        }
        return $result;
    }

    /**
     * Returns all active enemy units in a hex.
     *
     * @return array<string, array<string, mixed>>
     */
    public function enemyUnitsInHex(string $hexId, string $side): array
    {
        $enemy = self::enemySide($side);
        return $this->unitsInHex($hexId, $enemy, true);
    }

    /**
     * Returns all active enemy units in adjacent hexes.
     *
     * @return array<string, array<string, mixed>>
     */
    public function adjacentEnemyUnits(MapGraph $map, string $hexId, string $side): array
    {
        $enemy = self::enemySide($side);
        $found = [];
        foreach ($map->neighbors($hexId) as $neighbor) {
            $nHex = (string) ($neighbor['hex'] ?? '');
            if ($nHex === '') {
                continue;
            }
            foreach ($this->unitsInHex($nHex, $enemy, true) as $uid => $u) {
                $found[$uid] = $u;
            }
        }
        return $found;
    }

    /**
     * Returns total current TOE strength points of a unit.
     */
    public function unitStrength(string $unitId): int
    {
        $u = $this->data['units'][$unitId] ?? null;
        if ($u === null) {
            return 0;
        }
        if (!empty($u['toe']) && is_array($u['toe'])) {
            $sum = 0;
            foreach ($u['toe'] as $row) {
                $sum += max(0, (int) ($row['current'] ?? 0));
            }
            return $sum;
        }
        return max(0, (int) ($u['strength_points'] ?? 0));
    }

    /**
     * Recomputes and stores `strength_points` from a unit's `toe` array.
     *
     * @param array<string, mixed> $unit
     * @return array<string, mixed>
     */
    public static function syncUnitStrength(array $unit): array
    {
        if (!empty($unit['toe']) && is_array($unit['toe'])) {
            $sum = 0;
            foreach ($unit['toe'] as $row) {
                $sum += max(0, (int) ($row['current'] ?? 0));
            }
            $unit['strength_points'] = $sum;
        }
        return $unit;
    }

    /**
     * Determines if a unit currently counts as a combat unit (SPI 3.21, 3.31, R-164).
     *
     * @param array<string, mixed> $unit
     */
    public function isCombatUnit(array $unit): bool
    {
        if (in_array($unit['status'] ?? 'active', ['eliminated', 'surrendered', 'withdrawn', 'reinforcement', 'broken_down'], true)) {
            return false;
        }

        $type = (string) ($unit['unit_type'] ?? '');
        $combatTypes = ['infantry', 'tank', 'recce', 'anti-tank', 'anti-aircraft', 'artillery'];

        if (in_array($type, $combatTypes, true)) {
            // Ruling R-164: combat unit with 0 TOE points is non-combat until rebuilt
            return $this->unitStrength((string) $unit['id']) > 0;
        }

        if ($type === 'hq') {
            // HQ with own guns/tanks or attached combat units is a combat unit (SPI 3.31, 3.34)
            if ($this->unitStrength((string) $unit['id']) > 0) {
                return true;
            }
            $this->ensureUnitIndexes();
            $childIds = $this->parentIndex[(string) ($unit['id'] ?? '')] ?? null;
            if ($childIds !== null) {
                foreach ($childIds as $cid => $_) {
                    $other = $this->data['units'][$cid] ?? null;
                    if ($other !== null && $this->isCombatUnit($other)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Computes stacking point value for a unit (SPI 9.1-9.4, stacking-point-values.json).
     *
     * @param array<string, mixed> $unit
     */
    public function unitStackingPoints(array $unit, ?string $hexId = null, ?MapGraph $map = null): float
    {
        // Attached units stack inside their parent's counter (SPI 4.25, 9.13)
        if (!empty($unit['parent_id']) && isset($this->data['units'][$unit['parent_id']])) {
            $parent = $this->data['units'][$unit['parent_id']];
            if (($parent['hex'] ?? null) === ($unit['hex'] ?? null)) {
                return 0.0;
            }
        }

        // Garrison in own city = 0 SP (SPI 9.16)
        if (!empty($unit['garrison_hex']) && $hexId !== null && $unit['garrison_hex'] === $hexId) {
            return 0.0;
        }

        // Pure AA in major city = 0 SP (SPI 9.16)
        if (($unit['unit_type'] ?? '') === 'anti-aircraft' && $hexId !== null && $map !== null) {
            $hex = $map->hex($hexId);
            if (($hex['terrain'] ?? '') === 'major-city' || ($hex['settlement'] ?? '') === 'major-city') {
                return 0.0;
            }
        }

        $echelon = (string) ($unit['echelon'] ?? 'battalion');
        $type = (string) ($unit['unit_type'] ?? 'infantry');

        if ($type === 'raider' || $type === 'commander' || $type === 'recovery' || $type === 'sgsu') {
            return 0.0;
        }

        if ($type === 'truck') {
            $totalTrucks = (int) (($unit['trucks_assigned']['light'] ?? 0)
                + ($unit['trucks_assigned']['medium'] ?? 0)
                + ($unit['trucks_assigned']['heavy'] ?? 0));
            return 0.5 * ceil($totalTrucks / 5);
        }

        if ($type === 'hq') {
            $attached = $this->attachedUnits((string) $unit['id']);
            if ($attached === [] && $this->unitStrength((string) $unit['id']) === 0) {
                return 0.0;
            }
            $baseSp = match ($echelon) {
                'division' => 5.0,
                'super-brigade' => 3.0,
                'brigade', 'regiment' => 2.0,
                'battalion' => 1.0,
                default => 0.0,
            };
            // Shell check (SPI 9.26-9.28)
            if ($this->isFormationShell($unit, $attached)) {
                return match ($echelon) {
                    'division' => 3.0,
                    'super-brigade', 'brigade', 'regiment' => 1.0,
                    default => 0.0,
                };
            }
            return $baseSp;
        }

        $maxToe = 0;
        foreach (($unit['toe'] ?? []) as $row) {
            $maxToe += (int) ($row['max'] ?? 0);
        }
        $curToe = $this->unitStrength((string) $unit['id']);

        $sp = match ($echelon) {
            'division' => 5.0,
            'super-brigade' => 3.0,
            'brigade', 'regiment' => 2.0,
            'battalion' => 1.0,
            default => 0.0,
        };

        // Battalion shell (<50% TOE, artillery <25% TOE) drops to 0 SP (company) for differentiation
        if ($echelon === 'battalion' && $maxToe > 0) {
            $threshold = ($type === 'artillery') ? 0.25 : 0.50;
            if (($curToe / $maxToe) < $threshold) {
                return 0.5; // Still occupies minor battalion footprint unless empty, or 0 for size shift
            }
        }

        return $sp;
    }

    /**
     * Computes total stacking points in a hex (SPI 9.1-9.3).
     */
    public function stackingPointsInHex(string $hexId, ?string $side = null, bool $roadOnly = false, ?MapGraph $map = null): float
    {
        $total = 0.0;
        foreach ($this->unitsInHex($hexId, $side, true) as $unit) {
            if ($roadOnly && empty($unit['on_road'])) {
                continue;
            }
            if (($unit['unit_type'] ?? '') === 'truck' && !$roadOnly) {
                // Unattached trucks count toward road space only (SPI 9.29)
                continue;
            }
            $total += $this->unitStackingPoints($unit, $hexId, $map);
        }

        if ($roadOnly) {
            foreach (($this->data['logistics']['convoys'] ?? []) as $convoy) {
                if (($convoy['hex'] ?? null) !== $hexId) {
                    continue;
                }
                if ($side !== null && ($convoy['side'] ?? null) !== $side) {
                    continue;
                }
                $t = (int) (($convoy['trucks']['light'] ?? 0)
                    + ($convoy['trucks']['medium'] ?? 0)
                    + ($convoy['trucks']['heavy'] ?? 0));
                $total += 0.5 * ceil($t / 5);
            }
        }

        return $total;
    }

    /**
     * Returns all units currently attached to a parent HQ/formation.
     *
     * @return array<string, array<string, mixed>>
     */
    public function attachedUnits(string $parentId): array
    {
        $this->ensureUnitIndexes();
        $ids = $this->parentIndex[$parentId] ?? null;
        if ($ids === null) {
            return [];
        }
        $res = [];
        foreach ($ids as $id => $_) {
            $u = $this->data['units'][$id] ?? null;
            if ($u !== null && !in_array($u['status'] ?? 'active', ['eliminated', 'surrendered', 'withdrawn'], true)) {
                $res[$id] = $u;
            }
        }
        return $res;
    }

    /**
     * Effective CPA of a unit (SPI 6.13, 6.15, 6.17, R-137).
     *
     * @param array<string, mixed> $unit
     */
    public function unitEffectiveCpa(array $unit, bool $forMovement = true): int
    {
        $base = (int) ($unit['cpa_base'] ?? 10);
        if ($base === 0 && !$forMovement) {
            // CPA 0 treated as 10 for combat/org purposes (SPI 6.13)
            $base = 10;
        }

        // Motorization via attached trucks lifts foot CPA to truck CPA (SPI 6.17)
        if ($base > 0 && $base <= 10 && !empty($unit['motorized'])) {
            $trucks = $unit['trucks_assigned'] ?? [];
            $totalTrucks = (int) (($trucks['light'] ?? 0) + ($trucks['medium'] ?? 0) + ($trucks['heavy'] ?? 0));
            $toe = $this->unitStrength((string) ($unit['id'] ?? ''));
            if ($totalTrucks > 0 && ($toe === 0 || $totalTrucks >= $toe)) {
                $base = ($trucks['heavy'] ?? 0) > 0 ? 20 : 25;
            } elseif (($unit['cpa_base'] ?? 10) >= 15) {
                $base = (int) $unit['cpa_base'];
            }
        }

        // Formation moves at slowest attached unit's CPA (SPI 6.15)
        if (($unit['unit_type'] ?? '') === 'hq') {
            $attached = $this->attachedUnits((string) $unit['id']);
            if ($attached !== []) {
                $minCpa = $base > 0 ? $base : 999;
                foreach ($attached as $sub) {
                    $subCpa = $this->unitEffectiveCpa($sub, $forMovement);
                    if ($subCpa < $minCpa) {
                        $minCpa = $subCpa;
                    }
                }
                $base = $minCpa === 999 ? $base : $minCpa;
            }
        }

        // Rommel +5 CPA bonus if Rommel started the stage in this unit's hex (SPI 31.0, R-137)
        if (!empty($unit['rommel_cpa_bonus'])) {
            $base += 5;
        }

        return $base;
    }

    /**
     * Checks whether a given hex exerts a Zone of Control for `$side` (SPI 10.1-10.2).
     *
     * Rules:
     * - Must hold > 1 SP of active combat units (cohesion > -26)
     * - Must total >= 10 raw defensive close assault points
     * - If `$targetHex` is given, does not project across major-river, escarpment, or into impassable terrain
     */
    public function hexExertsZoc(MapGraph $map, string $hexId, string $side, ?string $targetHex = null): bool
    {
        $units = $this->unitsInHex($hexId, $side, true);
        if ($units === []) {
            return false;
        }

        $combatSp = 0.0;
        $rawDef = 0;
        $combatUnits = [];

        foreach ($units as $u) {
            if (!$this->isCombatUnit($u)) {
                continue;
            }
            if ((int) ($u['cohesion'] ?? 0) <= -26) {
                continue;
            }
            $combatUnits[] = $u;
            $combatSp += max(0.0, $this->unitStackingPoints($u, $hexId, $map));
            // Also count attached combat battalions if HQ SP was 0
            $defRating = (int) ($u['ratings']['close_assault_defence'] ?? $this->inferUnitDefenceRating($u));
            $rawDef += $defRating * $this->unitStrength((string) $u['id']);
        }

        if ($combatSp <= 1.0 || $rawDef < 10) {
            return false;
        }

        if ($targetHex !== null) {
            $edge = $map->hexsideFeatures($hexId, $targetHex);
            $features = $edge['features'] ?? [];
            $hasRoad = in_array('road', $features, true);
            $hasTrack = in_array('track', $features, true);

            // ZOC does not project across major-river or escarpment (SPI 10.21)
            if (in_array('major-river', $features, true) || in_array('escarpment', $features, true)) {
                return false;
            }

            $targetInfo = $map->hex($targetHex);
            if ($targetInfo === null) {
                return false;
            }
            $terrain = (string) ($targetInfo['terrain'] ?? 'clear');
            if ($terrain === 'sea' || $terrain === 'all-sea' || $terrain === 'lake') {
                return false;
            }
            if ($terrain === 'swamp' && !$hasRoad && !in_array('railroad', $features, true)) {
                return false;
            }
            // If all combat units in hex are tanks/vehicles, cannot project ZOC into salt-marsh without track/road
            if ($terrain === 'salt-marsh' && !$hasRoad && !$hasTrack) {
                $hasFoot = false;
                foreach ($combatUnits as $cu) {
                    if (empty($cu['motorized']) && ($cu['unit_class'] ?? '') === 'infantry') {
                        $hasFoot = true;
                        break;
                    }
                }
                if (!$hasFoot) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Returns true if `$hexId` is in an enemy ZOC for `$side`.
     * By default (SPI 10.26), a friendly combat unit in `$hexId` cancels enemy ZOC for movement.
     */
    public function isInEnemyZoc(MapGraph $map, string $hexId, string $side, bool $ignoreFriendlyCancel = false): bool
    {
        if (!$ignoreFriendlyCancel) {
            foreach ($this->unitsInHex($hexId, $side, true) as $friendly) {
                if ($this->isCombatUnit($friendly)) {
                    return false;
                }
            }
        }

        $enemy = self::enemySide($side);
        foreach ($map->neighbors($hexId) as $neighbor) {
            $nHex = (string) ($neighbor['hex'] ?? '');
            if ($nHex !== '' && $this->hexExertsZoc($map, $nHex, $enemy, $hexId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Checks if an engineer battalion or E-HQ of `$side` is present in `$hexId`.
     */
    public function hasEngineerInHex(string $hexId, string $side, bool $battalionOrEhQOnly = false): bool
    {
        foreach ($this->unitsInHex($hexId, $side, true) as $u) {
            $type = (string) ($u['unit_type'] ?? '');
            $isEhQ = $type === 'hq' && (str_contains((string) ($u['name'] ?? ''), '^E') || !empty($u['engineer_capable']));
            if ($isEhQ) {
                return true;
            }
            if ($type === 'engineer') {
                if (!$battalionOrEhQOnly || ($u['echelon'] ?? 'battalion') === 'battalion') {
                    return true;
                }
            }
            // Scorpion flail tanks with >= 6 points count as engineers for minefields (SPI 23.15)
            if ($type === 'tank' && !empty($u['scorpion_capable']) && $this->unitStrength((string) $u['id']) >= 6) {
                return true;
            }
        }
        return false;
    }

    /**
     * Returns the enemy side string ('axis' <-> 'cw').
     */
    public static function enemySide(string $side): string
    {
        return $side === 'axis' ? 'cw' : 'axis';
    }

    /**
     * Finds Rommel's unit record if present in state.
     *
     * @return ?array<string, mixed>
     */
    public function findRommel(): ?array
    {
        if (isset($this->data['units']['unit:de:rommel'])) {
            return $this->data['units']['unit:de:rommel'];
        }
        foreach ($this->data['units'] as $u) {
            if (($u['unit_type'] ?? '') === 'commander' || str_contains(strtolower((string) ($u['id'] ?? '')), 'rommel')) {
                return $u;
            }
        }
        return null;
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $unit
     * @param array<string, array<string, mixed>> $attached
     */
    private function isFormationShell(array $unit, array $attached): bool
    {
        $echelon = (string) ($unit['echelon'] ?? 'battalion');
        if ($echelon === 'division') {
            $brigades = 0;
            foreach ($attached as $sub) {
                if (in_array($sub['echelon'] ?? '', ['brigade', 'regiment', 'super-brigade'], true)) {
                    $brigades++;
                }
            }
            // Division with 1 or fewer brigade-equivalents is a shell (<=50% of 2-3 brigades)
            return $brigades <= 1;
        }
        if (in_array($echelon, ['brigade', 'regiment'], true)) {
            $bns = 0;
            foreach ($attached as $sub) {
                if (($sub['echelon'] ?? '') === 'battalion' && $this->unitStrength((string) $sub['id']) > 0) {
                    $bns++;
                }
            }
            return $bns < 2;
        }
        return false;
    }

    /**
     * @param array<string, mixed> $unit
     */
    private function inferUnitDefenceRating(array $unit): int
    {
        return match ($unit['unit_type'] ?? 'infantry') {
            'tank' => 3,
            'infantry' => 2,
            'recce', 'anti-tank', 'artillery' => 1,
            default => 0,
        };
    }

    /**
     * @param array<string, mixed> $placement
     * @return string[]
     */
    private static function resolvePlacementHexes(array $placement, MapGraph $map): array
    {
        if (!empty($placement['hexes']) && is_array($placement['hexes'])) {
            return array_values(array_filter(array_map('strval', $placement['hexes']), static fn (string $h): bool => $map->hasHex($h)));
        }
        if (!empty($placement['place'])) {
            $placeIds = is_array($placement['place']) ? $placement['place'] : [$placement['place']];
            $collected = [];
            foreach ($placeIds as $pid) {
                $place = $map->place((string) $pid);
                if ($place !== null) {
                    if (!empty($place['hexes']) && is_array($place['hexes'])) {
                        foreach ($place['hexes'] as $ph) {
                            $collected[] = (string) $ph;
                        }
                    } elseif (!empty($place['hex'])) {
                        $collected[] = (string) $place['hex'];
                    }
                }
            }
            if ($collected !== []) {
                return array_values(array_unique($collected));
            }
        }
        if (!empty($placement['within']['of'])) {
            $ofRaw = $placement['within']['of'];
            $center = is_array($ofRaw) ? (string) ($ofRaw[0] ?? '') : (string) $ofRaw;
            if (!$map->hasHex($center)) {
                $place = $map->place($center);
                if ($place !== null && !empty($place['hex'])) {
                    $center = (string) $place['hex'];
                }
            }
            $radius = (int) ($placement['within']['hexes'] ?? 1);
            $result = [];
            if ($map->hasHex($center)) {
                $result[] = $center;
                foreach ($map->neighbors($center) as $nb) {
                    $h = (string) ($nb['hex'] ?? '');
                    if ($h !== '' && $map->distance($center, $h) <= $radius) {
                        $result[] = $h;
                    }
                }
            }
            return $result;
        }
        return [];
    }

    /**
     * @param array<string, mixed> $ucTable
     * @return array<string, array<string, mixed>>
     */
    private static function indexUnitCharacteristics(array $ucTable): array
    {
        $idx = [];
        foreach (($ucTable['rows'] ?? []) as $row) {
            $key = ($row['nation'] ?? '') . ':' . ($row['id_code'] ?? '');
            $idx[$key] = $row;
        }
        return $idx;
    }

    /**
     * @param array<string, mixed> $wsTable
     * @return array<string, array<string, mixed>>
     */
    private static function indexWeaponSystems(array $wsTable): array
    {
        $idx = [];
        foreach (($wsTable['rows'] ?? []) as $row) {
            if (!empty($row['id'])) {
                $idx[(string) $row['id']] = $row;
            }
            if (!empty($row['weapon'])) {
                $idx[strtolower((string) $row['weapon'])] = $row;
            }
        }
        foreach (($wsTable['oa_names'] ?? []) as $oaName => $rowId) {
            if (is_string($rowId) && isset($idx[$rowId])) {
                $idx[strtolower((string) $oaName)] = $idx[$rowId];
            }
        }
        return $idx;
    }

    /**
     * Builds a canonical unit array from OARegistry + characteristics tables.
     *
     * @param array<string, array<string, mixed>> $ucIndex
     * @param array<string, array<string, mixed>> $wsIndex
     * @return ?array<string, mixed>
     */
    public static function buildUnitFromOa(
        OARegistry $oa,
        string $unitId,
        string $side,
        ?string $hex,
        ?string $offMapBox,
        array $ucIndex,
        array $wsIndex,
        int $currentTurn = 1
    ): ?array {
        $oaUnit = $oa->unit($unitId);
        if ($oaUnit === null) {
            return null;
        }

        $nation = (string) ($oaUnit['nation'] ?? ($side === 'cw' ? 'cw' : 'it'));
        $idCode = (string) ($oaUnit['id_code'] ?? '');
        $uc = $ucIndex["{$nation}:{$idCode}"] ?? [];

        $rawUnitType = strtolower((string) ($uc['unit_type'] ?? ($oaUnit['unit_type'] ?? 'infantry')));
        $unitType = self::normalizeUnitType($rawUnitType, (string) ($oaUnit['name'] ?? ''), $unitId);

        // If OA explicitly indicates tank battalion via fills or resolved_toe weapon class, enforce 'tank'
        if ($unitType === 'infantry') {
            $fills = is_array($oaUnit['fills'] ?? null) ? $oaUnit['fills'] : [];
            if (in_array('tank-battalion', $fills, true)) {
                $unitType = 'tank';
            } elseif (!empty($oaUnit['resolved_toe']) && is_array($oaUnit['resolved_toe'])) {
                foreach ($oaUnit['resolved_toe'] as $rt) {
                    if (($rt['stats']['class'] ?? '') === 'tank') {
                        $unitType = 'tank';
                        break;
                    }
                }
            }
        }

        $rawCpa = $uc['cpa'] ?? ($oaUnit['cpa_base'] ?? ($oaUnit['cpa'] ?? 10));
        $cpaStr = (string) $rawCpa;
        $cpaBase = (int) preg_replace('/[^0-9]/', '', $cpaStr);
        $histMotorized = str_contains($cpaStr, '+') || !empty($oaUnit['motorized_intrinsic']) || $cpaBase >= 15 || in_array($unitType, ['tank', 'recce', 'truck'], true);

        $toe = [];
        $totalSp = 0;
        $bar = (string) ($oaUnit['bar'] ?? '0');
        if ($bar === '') {
            $bar = '0';
        }
        $maxApr = 0;
        $maxBarrage = self::parseRating($uc['barrage'] ?? null);
        $maxAntiArmour = self::parseRating($uc['anti_armour'] ?? null);
        $maxOff = self::parseRating($uc['close_assault_offence'] ?? null);
        $maxDef = self::parseRating($uc['close_assault_defence'] ?? null);
        $maxVuln = self::parseRating($uc['vulnerability'] ?? null);
        $maxFuelRate = 1;

        // Index OA resolved_toe stats by weapon name as a secondary lookup when id_code is null
        $resolvedStatsByWeapon = [];
        if (!empty($oaUnit['resolved_toe']) && is_array($oaUnit['resolved_toe'])) {
            foreach ($oaUnit['resolved_toe'] as $rt) {
                $rw = strtolower((string) ($rt['weapon'] ?? ''));
                if ($rw !== '' && is_array($rt['stats'] ?? null)) {
                    $resolvedStatsByWeapon[$rw] = $rt['stats'];
                }
            }
        }

        if (!empty($oaUnit['toe']) && is_array($oaUnit['toe'])) {
            foreach ($oaUnit['toe'] as $tRow) {
                $wName = (string) ($tRow['weapon'] ?? 'infantry');
                $pts = (int) ($tRow['points'] ?? ($tRow['max'] ?? 0));
                $toe[] = [
                    'weapon' => $wName,
                    'max' => $pts,
                    'current' => $pts,
                ];
                $totalSp += $pts;

                $ws = $wsIndex[strtolower($wName)] ?? ($resolvedStatsByWeapon[strtolower($wName)] ?? null);
                if ($ws !== null) {
                    $wApr = self::parseRating($ws['armour_protection'] ?? null);
                    if ($wApr > $maxApr) {
                        $maxApr = $wApr;
                    }
                    $wBar = (string) ($ws['bar'] ?? '0');
                    // German tanks have BAR 1R before GT 31 (weapon-systems.json note)
                    if ($nation === 'de' && ($ws['class'] ?? '') === 'tank' && $currentTurn < 31) {
                        $wBar = '1R';
                    }
                    if ($wBar !== '0' && $wBar !== '') {
                        $bar = $wBar;
                    }
                    $maxBarrage = max($maxBarrage, self::parseRating($ws['barrage'] ?? null));
                    $maxAntiArmour = max($maxAntiArmour, self::parseRating($ws['anti_armour'] ?? null));
                    $maxOff = max($maxOff, self::parseRating($ws['close_assault_offence'] ?? null));
                    $maxDef = max($maxDef, self::parseRating($ws['close_assault_defence'] ?? null));
                    $maxVuln = max($maxVuln, self::parseRating($ws['vulnerability'] ?? null));
                    $maxFuelRate = max($maxFuelRate, (int) ($ws['fuel_rate'] ?? 1));
                    if (isset($ws['cpa']) && is_numeric($ws['cpa']) && !str_contains($cpaStr, '*')) {
                        $cpaBase = (int) $ws['cpa'];
                    }
                }
            }
        } else {
            $maxToe = self::parseRating($uc['max_toe'] ?? null);
            if ($maxToe > 0) {
                $toe[] = ['weapon' => $unitType, 'max' => $maxToe, 'current' => $maxToe];
                $totalSp = $maxToe;
            }
        }

        $unitClass = self::deriveTargetClass($unitType, $maxApr, $maxBarrage);
        $echelon = (string) ($oaUnit['echelon'] ?? ($oaUnit['equivalent_resolved'] ?? ($uc['equivalent'] ?? 'battalion')));
        if ($echelon === 'by-unit' || $echelon === 'hq' || $echelon === '') {
            $echelon = (string) ($oaUnit['echelon'] ?? 'battalion');
        }

        $basicMorale = (int) ($oaUnit['basic_morale'] ?? ($oaUnit['formation_basic_morale'] ?? 0));
        $isHalftrack = !empty($uc['halftrack']);
        if ($isHalftrack && $maxApr === 0) {
            $maxApr = self::parseRating($uc['armour_protection'] ?? null);
        }

        // Scaled starting organic supplies so deployed units do not starve on Phase 1 before convoys move
        $initStores = max(24.0, (float) ($totalSp * 6));
        $initWater = max(16.0, (float) ($totalSp * 4));
        $initFuel = $histMotorized ? max(24.0, (float) ($totalSp * 4)) : 0.0;
        $initAmmo = max(20.0, (float) ($totalSp * 4));

        return [
            'id' => $unitId,
            'name' => (string) ($oaUnit['name'] ?? $unitId),
            'abbreviation' => (string) ($oaUnit['abbreviation'] ?? substr((string) ($oaUnit['name'] ?? $unitId), 0, 10)),
            'side' => $side,
            'nation' => $nation,
            'formation_id' => $oaUnit['formation_id'] ?? null,
            'parent_id' => $oaUnit['parent'] ?? null,
            'echelon' => $echelon,
            'unit_type' => $unitType,
            'unit_class' => $unitClass,
            'motorized' => $histMotorized,
            'hex' => $hex,
            'off_map_box' => $offMapBox,
            'status' => 'active',
            'arrives' => $oaUnit['arrives'] ?? null,
            'toe' => $toe,
            'strength_points' => $totalSp,
            'cpa_base' => $cpaBase,
            'cpa_used' => 0.0,
            'cpa_excess' => 0,
            'cohesion' => 0,
            'basic_morale' => $basicMorale,
            'bar' => $bar,
            'supplies' => [
                'fuel' => $initFuel,
                'water' => $initWater,
                'ammo' => $initAmmo,
                'stores' => $initStores,
            ],
            'supply_caps' => [
                'fuel' => $histMotorized ? max(40.0, $initFuel) : 0.0,
                'water' => max(30.0, $initWater),
                'ammo' => max(40.0, $initAmmo),
                'stores' => max(36.0, $initStores),
            ],
            'trucks_assigned' => ['light' => 0, 'medium' => 0, 'heavy' => 0],
            'water_shortage_stages' => 0,
            'pasta_fed' => true,
            'entrenchment' => 0,
            'moved_this_stage' => false,
            'fought_this_stage' => false,
            'spotted_by' => [
                'axis' => $side === 'axis',
                'cw' => $side === 'cw',
            ],
            'ratings' => [
                'barrage' => $maxBarrage,
                'anti_armour' => $maxAntiArmour,
                'armour_protection' => $maxApr,
                'vulnerability' => $maxVuln,
                'close_assault_offence' => $maxOff,
                'close_assault_defence' => $maxDef,
                'fuel_rate' => $maxFuelRate,
                'halftrack' => $isHalftrack,
            ],
            'breakdown_points' => 0.0,
            'breakdown_last_col' => -1,
            'contact' => false,
            'engaged' => false,
            'reserve_level' => 0,
            'gun_position' => 'back',
        ];
    }

    /**
     * Public table-index helpers so TurnDriver / OrganizationEngine can build reinforcements via buildUnitFromOa().
     *
     * @return array{uc: array<string, array<string, mixed>>, ws: array<string, array<string, mixed>>}
     */
    public static function loadBuildIndexes(DataLoader $data): array
    {
        return [
            'uc' => self::indexUnitCharacteristics($data->table('unit-characteristics')),
            'ws' => self::indexWeaponSystems($data->table('weapon-systems')),
        ];
    }

    private static function normalizeUnitType(string $rawType, string $name, string $id): string
    {
        $lowId = strtolower($id);
        $lowName = strtolower($name);
        $lowRaw = strtolower($rawType);
        $combined = $lowRaw . ' ' . $lowName . ' ' . $lowId;

        if (str_contains($lowId, 'rommel')) {
            return 'commander';
        }
        if (str_contains($lowId, 'lrdg') || str_contains($lowId, ':dsa')) {
            return 'raider';
        }
        if (str_contains($lowRaw, 'headquarter') || str_contains($lowName, ' hq') || str_ends_with($lowId, '-hq')) {
            return 'hq';
        }
        if (str_contains($lowRaw, 'anti-tank') || str_contains($lowRaw, 'anti tank') || str_contains($lowRaw, 'tank destroyer')
            || str_contains($lowName, 'anti-tank') || str_contains($lowName, 'pzjg') || str_contains($lowId, 'anti-tank') || str_contains($lowId, 'pzjg')) {
            return 'anti-tank';
        }
        if (str_contains($lowRaw, 'anti-air') || str_contains($lowRaw, 'flak') || str_contains($lowId, '-laa') || str_contains($lowId, '-haa') || str_contains($lowId, 'flak')) {
            return 'anti-aircraft';
        }
        if (str_contains($lowRaw, 'recce') || str_contains($lowRaw, 'recon')
            || str_contains($lowRaw, 'armoured car') || str_contains($lowRaw, 'armored car')
            || str_contains($lowName, 'armoured car') || str_contains($lowName, 'armored car')) {
            return 'recce';
        }
        if (str_contains($lowRaw, 'recovery') || str_contains($lowRaw, 'delivery')) {
            return 'recovery';
        }
        if (str_contains($lowRaw, 'truck')) {
            return 'truck';
        }
        if (str_contains($lowRaw, 'engineer') || str_contains($lowRaw, 'construction') || str_contains($lowRaw, 'pioneer')) {
            return 'engineer';
        }
        if (str_contains($lowRaw, 'artillery') || str_contains($lowRaw, 'coastal')) {
            return 'artillery';
        }
        // Tank classification (covers Italian iiim-tank-bn, liim-tank-bn, il-tank-bn, iil-tank-bn, Panzer, RTR, etc.)
        if ((str_contains($combined, 'tank') || str_contains($combined, 'panzer') || str_contains($combined, 'armored') || str_contains($combined, 'armoured'))
            && !str_contains($combined, 'anti-tank')
            && !str_contains($combined, 'anti tank')
            && !str_contains($combined, 'tank destroyer')) {
            return 'tank';
        }
        return 'infantry';
    }

    private static function deriveTargetClass(string $unitType, int $apr, int $barrage): string
    {
        if ($unitType === 'truck') {
            return 'truck';
        }
        if ($unitType === 'tank' || $unitType === 'recovery' || ($apr > 0 && $unitType !== 'infantry')) {
            return 'armor';
        }
        if (in_array($unitType, ['artillery', 'anti-tank', 'anti-aircraft'], true) || ($barrage > 0 && $unitType === 'hq')) {
            return 'gun';
        }
        return 'infantry';
    }

    private static function parseRating(mixed $val): int
    {
        if ($val === null || $val === '-' || $val === '') {
            return 0;
        }
        if (is_int($val) || is_float($val)) {
            return (int) $val;
        }
        if (preg_match('/(-?\d+)/', (string) $val, $m) === 1) {
            return (int) $m[1];
        }
        return 0;
    }

    /**
     * Ensures required top-level schema keys exist with sane defaults.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private static function normalizeSchema(array $data): array
    {
        $data['schema_version'] = (int) ($data['schema_version'] ?? self::SCHEMA_VERSION);
        $data['turn'] = (int) ($data['turn'] ?? 1);
        $data['opstage'] = (int) ($data['opstage'] ?? 1);
        $data['phase'] = (string) ($data['phase'] ?? SequenceOfPlay::GT_STORES_AND_PRODUCTION);
        $data['units'] = is_array($data['units'] ?? null) ? $data['units'] : [];
        $data['pending_combats'] = is_array($data['pending_combats'] ?? null) ? $data['pending_combats'] : [];
        $data['hex_control'] = is_array($data['hex_control'] ?? null) ? $data['hex_control'] : [];

        if (!isset($data['rng']) || !is_array($data['rng'])) {
            $data['rng'] = Rng::fromSeed(19400913)->toArray();
        }
        if (!isset($data['markers']) || !is_array($data['markers'])) {
            $data['markers'] = [
                'minefields' => [],
                'fortifications' => [],
                'broken_vehicles' => [],
                'prisoners' => ['axis_held' => [], 'cw_held' => []],
                'raiders' => [],
            ];
        }
        if (!isset($data['markers']['prisoners'])) {
            $data['markers']['prisoners'] = ['axis_held' => [], 'cw_held' => []];
        }

        return $data;
    }

    // -------------------------------------------------------------------------
    // Scenario Hydration Helpers
    // -------------------------------------------------------------------------

    /**
     * Hydrates a single ScenarioLoader deployment block, keeping formation trees together,
     * honoring `apart` / `not_within` / stacking ceilings, and avoiding sea/impassable hexes.
     *
     * @param array<string, mixed> $dep
     * @param array<string, array<string, mixed>> $ucIndex
     * @param array<string, array<string, mixed>> $wsIndex
     * @param array<string, float> $stackCeilings
     */
    private static function hydrateDeploymentBlock(
        self $state,
        OARegistry $oa,
        MapGraph $map,
        string $side,
        int $depIdx,
        array $dep,
        array $ucIndex,
        array $wsIndex,
        array $stackCeilings,
        int $startTurn
    ): void {
        $placement = is_array($dep['placement'] ?? null) ? $dep['placement'] : [];
        $box = isset($placement['box']) && is_string($placement['box']) ? $placement['box'] : null;
        $rawCandidates = is_array($placement['candidate_hexes'] ?? null) ? $placement['candidate_hexes'] : [];
        $apart = isset($placement['apart']) && is_int($placement['apart']) ? $placement['apart'] : null;
        $notWithin = is_array($placement['not_within'] ?? null) ? $placement['not_within'] : null;

        // Filter candidates to passable land hexes (when not off-map box)
        $candidates = self::rankPassableCandidates($state, $map, $rawCandidates, $side, $notWithin, false);
        if ($candidates === [] && $rawCandidates !== []) {
            $candidates = array_values(array_filter($rawCandidates, static fn (string $h): bool => $map->hasHex($h) && ($map->hex($h)['terrain'] ?? 'sea') !== 'sea'));
        }

        $unitRecs = is_array($dep['units'] ?? null) ? $dep['units'] : [];
        $trucks = [
            'light' => (int) ($dep['trucks']['light'] ?? 0),
            'medium' => (int) ($dep['trucks']['medium'] ?? 0),
            'heavy' => (int) ($dep['trucks']['heavy'] ?? 0),
        ];

        // Index unit IDs present in this block so children stack with their parent HQ
        $inBlock = [];
        $parentInBlock = [];
        foreach ($unitRecs as $rec) {
            $uid = (string) ($rec['unit_id'] ?? '');
            if ($uid === '') {
                continue;
            }
            $inBlock[$uid] = $rec;
        }
        foreach ($inBlock as $uid => $rec) {
            $oaU = $oa->unit($uid);
            $p = $rec['parent_override'] ?? ($oaU['parent'] ?? null);
            if (is_string($p) && isset($inBlock[$p]) && $p !== $uid) {
                $parentInBlock[$uid] = $p;
            }
        }

        // Resolve top-level root inside this block for each unit
        $rootOf = static function (string $uid) use ($parentInBlock): string {
            $cur = $uid;
            $seen = [$cur => true];
            while (isset($parentInBlock[$cur])) {
                $nxt = $parentInBlock[$cur];
                if (isset($seen[$nxt])) {
                    break;
                }
                $seen[$nxt] = true;
                $cur = $nxt;
            }
            return $cur;
        };

        $groups = [];
        foreach ($unitRecs as $rec) {
            $uid = (string) ($rec['unit_id'] ?? '');
            if ($uid === '') {
                continue;
            }
            $root = $rootOf($uid);
            $groups[$root][] = $rec;
        }

        $chosenRootHexes = [];
        $firstUnitId = null;

        foreach ($groups as $rootId => $groupRecs) {
            $targetHex = null;
            if ($box === null) {
                // Check if root's parent_override is already placed on the map (e.g., `under: unit:cw:1-armd-div-hq`)
                $rootRec = $inBlock[$rootId] ?? null;
                $extParent = is_array($rootRec) ? ($rootRec['parent_override'] ?? null) : null;
                if (is_string($extParent) && isset($state->data['units'][$extParent]) && !empty($state->data['units'][$extParent]['hex'])) {
                    $targetHex = (string) $state->data['units'][$extParent]['hex'];
                } elseif ($candidates !== []) {
                    // Build root temporarily to estimate SP for stacking check
                    $probeRoot = self::buildUnitFromOa($oa, $rootId, $side, null, null, $ucIndex, $wsIndex, $startTurn);
                    $estSp = $probeRoot !== null ? self::estimateFormationSp($probeRoot, count($groupRecs) > 1) : 1.0;

                    $targetHex = self::selectHexForUnitGroup(
                        $state,
                        $map,
                        $candidates,
                        $side,
                        $estSp,
                        $stackCeilings,
                        $chosenRootHexes,
                        $apart
                    );
                }
                if ($targetHex === null) {
                    $targetHex = $candidates[0] ?? ($side === 'cw' ? 'E3613' : 'A1816');
                }
                $chosenRootHexes[] = $targetHex;
            }

            foreach ($groupRecs as $rec) {
                $uid = (string) ($rec['unit_id'] ?? '');
                if ($uid === '') {
                    continue;
                }

                // If already placed in an earlier block, only update parent if explicitly overridden
                if (isset($state->data['units'][$uid])) {
                    if (is_string($rec['parent_override'] ?? null)) {
                        $existing = $state->data['units'][$uid];
                        $existing['parent_id'] = $rec['parent_override'];
                        $state->setUnit($uid, $existing);
                    }
                    if ($firstUnitId === null) {
                        $firstUnitId = $uid;
                    }
                    continue;
                }

                $built = self::buildUnitFromOa($oa, $uid, $side, $targetHex, $box, $ucIndex, $wsIndex, $startTurn);
                if ($built === null) {
                    continue;
                }

                // Apply ScenarioLoader parent_override or clear parent_id if parent is not in state/block
                if (is_string($rec['parent_override'] ?? null)) {
                    $built['parent_id'] = $rec['parent_override'];
                } elseif ($built['parent_id'] !== null && !isset($inBlock[$built['parent_id']]) && !isset($state->data['units'][$built['parent_id']])) {
                    $built['parent_id'] = null;
                }

                // Apply status_override (e.g. 'in-training')
                if (($rec['status_override'] ?? null) === 'in-training') {
                    $built['training_active'] = true;
                }

                // Apply toe_override if present
                if (is_array($rec['toe_override'] ?? null) && $rec['toe_override'] !== []) {
                    $newToe = [];
                    foreach ($rec['toe_override'] as $tRow) {
                        $pts = (int) ($tRow['points'] ?? ($tRow['max'] ?? 0));
                        $newToe[] = [
                            'weapon' => (string) ($tRow['weapon'] ?? 'infantry'),
                            'max' => $pts,
                            'current' => $pts,
                        ];
                    }
                    $built['toe'] = $newToe;
                    $built = self::syncUnitStrength($built);
                }

                $state->setUnit($uid, $built);
                if ($firstUnitId === null) {
                    $firstUnitId = $uid;
                }
            }
        }

        // Assign deployment trucks to the primary unit or create a convoy if no units
        if (($trucks['light'] + $trucks['medium'] + $trucks['heavy']) > 0) {
            if ($firstUnitId !== null && isset($state->data['units'][$firstUnitId])) {
                $state->data['units'][$firstUnitId]['trucks_assigned'] = $trucks;
                if (($state->data['units'][$firstUnitId]['cpa_base'] ?? 10) <= 10) {
                    $state->data['units'][$firstUnitId]['motorized'] = true;
                }
            } elseif (($chosenRootHexes[0] ?? ($candidates[0] ?? null)) !== null) {
                $cHex = $chosenRootHexes[0] ?? $candidates[0];
                $convoyId = "convoy:{$side}:init-{$depIdx}";
                $state->data['logistics']['convoys'][$convoyId] = [
                    'id' => $convoyId,
                    'side' => $side,
                    'nation' => $side === 'cw' ? 'cw' : 'it',
                    'hex' => $cHex,
                    'trucks' => $trucks,
                    'cpa_base' => 30,
                    'cpa_used' => 0.0,
                    'cargo' => ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0],
                    'leapfrog_locked' => false,
                    'route' => [],
                ];
            }
        }
    }

    /**
     * @param array<string, mixed> $unit
     */
    private static function estimateFormationSp(array $unit, bool $hasSubordinates): float
    {
        $type = (string) ($unit['unit_type'] ?? 'infantry');
        if (in_array($type, ['commander', 'raider', 'recovery', 'sgsu'], true)) {
            return 0.0;
        }
        $echelon = (string) ($unit['echelon'] ?? 'battalion');
        if ($type === 'hq' && !$hasSubordinates && (int) ($unit['strength_points'] ?? 0) === 0) {
            return 0.0;
        }
        return match ($echelon) {
            'division' => 5.0,
            'super-brigade' => 3.0,
            'brigade', 'regiment' => 2.0,
            'battalion' => 1.0,
            default => 0.5,
        };
    }

    /**
     * Ranks candidate hexes to prefer passable non-enemy-occupied terrain (roads/settlements/clear)
     * over impassable/salt-marsh/deep-desert edge hexes.
     *
     * @param string[] $candidates
     * @param array<string, mixed>|null $notWithin
     * @return string[]
     */
    private static function rankPassableCandidates(
        self $state,
        MapGraph $map,
        array $candidates,
        string $side,
        ?array $notWithin = null,
        bool $preferCoastal = false
    ): array {
        if ($candidates === []) {
            return [];
        }
        // Small explicit hex sets (<= 15 hexes): preserve scenario order, just drop sea/impassable/enemy
        $isSmall = count($candidates) <= 15;
        $enemySide = self::enemySide($side);
        $enemyHexes = [];
        $friendlyHexes = [];
        foreach ($state->data['units'] as $u) {
            $uh = (string) ($u['hex'] ?? '');
            if ($uh === '' || !$map->hasHex($uh)) {
                continue;
            }
            if (($u['side'] ?? '') === $enemySide) {
                $enemyHexes[$uh] = true;
            } elseif (($u['side'] ?? '') === $side) {
                $friendlyHexes[$uh] = true;
            }
        }
        $enemyHexList = array_keys($enemyHexes);
        $friendlyHexList = array_keys($friendlyHexes);

        $notWithinRadius = 0;
        if (is_array($notWithin) && ($notWithin['of'] ?? '') === 'enemy-unit') {
            $notWithinRadius = (int) ($notWithin['hexes'] ?? 0);
        }

        if ($isSmall) {
            $out = [];
            foreach ($candidates as $h) {
                $info = $map->hex($h);
                if ($info === null) {
                    continue;
                }
                $terr = (string) ($info['terrain'] ?? 'sea');
                if (in_array($terr, ['sea', 'all-sea', 'lake', 'impassable'], true)) {
                    continue;
                }
                if (isset($enemyHexes[$h])) {
                    continue;
                }
                $out[] = $h;
            }
            return $out;
        }

        // Large region/sheet pools: score candidates to pick realistic road/coastal/friendly-area land hexes
        $scored = [];
        foreach ($candidates as $h) {
            $info = $map->hex($h);
            if ($info === null) {
                continue;
            }
            $terr = (string) ($info['terrain'] ?? 'sea');
            if (in_array($terr, ['sea', 'all-sea', 'lake', 'impassable', 'salt-marsh', 'swamp'], true)) {
                continue;
            }
            if (isset($enemyHexes[$h])) {
                continue;
            }
            if ($notWithinRadius > 0) {
                $tooClose = false;
                foreach ($enemyHexList as $eh) {
                    if ($map->distance($h, $eh) <= $notWithinRadius) {
                        $tooClose = true;
                        break;
                    }
                }
                if ($tooClose) {
                    continue;
                }
            }

            $score = 0;
            if ($preferCoastal && !empty($info['coastal'])) {
                $score += 60;
            }
            if (!empty($info['settlement'])) {
                $score += 35;
            } elseif ($terr === 'clear' || $terr === 'gravel') {
                $score += 20;
            } elseif ($terr === 'desert') {
                $score -= 15;
            }

            // Road or track access
            foreach ($map->neighbors($h) as $nb) {
                $feats = $nb['features'] ?? [];
                if (in_array('road', $feats, true)) {
                    $score += 25;
                    break;
                }
                if (in_array('track', $feats, true)) {
                    $score += 10;
                    break;
                }
            }

            // Prefer hexes with or near friendly units (sample up to 15 friendly hexes for speed)
            if (isset($friendlyHexes[$h])) {
                $score += 15;
            } elseif ($friendlyHexList !== []) {
                $minDist = 999;
                $sampleStep = max(1, (int) floor(count($friendlyHexList) / 15));
                for ($i = 0, $n = count($friendlyHexList); $i < $n; $i += $sampleStep) {
                    $d = $map->distance($h, $friendlyHexList[$i]);
                    if ($d < $minDist) {
                        $minDist = $d;
                    }
                }
                if ($minDist <= 8) {
                    $score += 20 - $minDist;
                }
            }

            $scored[] = ['hex' => $h, 'score' => $score];
        }

        usort($scored, static function (array $a, array $b): int {
            $c = $b['score'] <=> $a['score'];
            return $c !== 0 ? $c : strcmp($a['hex'], $b['hex']);
        });

        // Return top 200 ranked candidates (plenty for spreading units/dumps/airfields)
        return array_map(static fn (array $row): string => $row['hex'], array_slice($scored, 0, 200));
    }

    /**
     * Picks the best hex from `$candidates` respecting `apart` spacing and hex stacking ceilings.
     *
     * @param string[] $candidates
     * @param array<string, float> $stackCeilings
     * @param string[] $alreadyChosen
     */
    private static function selectHexForUnitGroup(
        self $state,
        MapGraph $map,
        array $candidates,
        string $side,
        float $groupSp,
        array $stackCeilings,
        array $alreadyChosen,
        ?int $apart
    ): ?string {
        $fallback = null;
        foreach ($candidates as $h) {
            if ($apart !== null && $apart > 0) {
                $tooClose = false;
                foreach ($alreadyChosen as $prevH) {
                    if ($map->distance($h, $prevH) < $apart) {
                        $tooClose = true;
                        break;
                    }
                }
                if ($tooClose) {
                    continue;
                }
            }

            if ($fallback === null) {
                $fallback = $h;
            }

            $info = $map->hex($h);
            $terr = ($info['settlement'] ?? null) === 'major-city'
                ? 'major-city'
                : (string) ($info['terrain'] ?? 'clear');
            $ceiling = $stackCeilings[$terr] ?? 6.0;
            $curSp = $state->stackingPointsInHex($h, $side, false, $map);
            if ($curSp + $groupSp <= $ceiling + 1e-6) {
                return $h;
            }
        }
        return $fallback ?? ($candidates[0] ?? null);
    }

    private static function findStackedWithHex(self $state, string $side, string $stackedWith): ?string
    {
        $wantGerman = str_contains($stackedWith, 'german');
        $fallbackHex = null;
        foreach ($state->data['units'] as $u) {
            if (($u['side'] ?? '') !== $side || empty($u['hex'])) {
                continue;
            }
            if ($wantGerman && ($u['nation'] ?? '') !== 'de') {
                continue;
            }
            if (($u['unit_type'] ?? '') === 'commander') {
                continue;
            }
            if (($u['unit_type'] ?? '') === 'hq') {
                return (string) $u['hex'];
            }
            if ($fallbackHex === null && $state->isCombatUnit($u)) {
                $fallbackHex = (string) $u['hex'];
            }
        }
        return $fallbackHex;
    }

    /**
     * Hydrates ports from `port-capacity.json`, sets Tobruk San Giorgio `blockship_penalty = 3` (R-027),
     * and derives initial port `side` from deployed occupying / nearest units.
     *
     * @param array<string, mixed> $scenario
     * @param array<string, mixed> $setup
     * @param array<string, mixed> $construction
     */
    private static function hydratePorts(
        self $state,
        DataLoader $data,
        MapGraph $map,
        array $scenario,
        array $setup,
        array $construction
    ): void {
        $portTable = $data->table('port-capacity');
        $portSpecs = [];
        foreach (($portTable['rows'] ?? []) as $row) {
            $portSpecs[strtolower((string) ($row['port'] ?? ''))] = $row;
        }

        $rawPortOverrides = [];
        foreach (($construction['ports'] ?? []) as $po) {
            if (isset($po['place'])) {
                $rawPortOverrides[strtolower((string) $po['place'])] = $po;
            }
        }

        $setupPorts = is_array($setup['construction']['ports'] ?? null) ? $setup['construction']['ports'] : [];

        // Collect deployed active units for ownership derivation
        $deployedUnits = [];
        foreach ($state->data['units'] as $u) {
            $uHex = (string) ($u['hex'] ?? '');
            if ($uHex === '' || !$map->hasHex($uHex)) {
                continue;
            }
            $deployedUnits[] = [
                'hex' => $uHex,
                'side' => (string) $u['side'],
                'combat' => $state->isCombatUnit($u),
            ];
        }

        $derivePortSide = static function (string $placeId, string $hex) use ($map, $deployedUnits): string {
            if (in_array($placeId, ['tripoli', 'bizerta'], true)) {
                return 'axis';
            }
            // Malta ports (Valletta / Kalafrana / Sheet M) are always Commonwealth-controlled
            if (in_array($placeId, ['valletta', 'kalafrana'], true) || str_starts_with($hex, 'M')) {
                return 'cw';
            }
            // 1. Direct occupation of port hex (prefer combat units)
            foreach ($deployedUnits as $du) {
                if ($du['hex'] === $hex && $du['combat']) {
                    return $du['side'];
                }
            }
            foreach ($deployedUnits as $du) {
                if ($du['hex'] === $hex) {
                    return $du['side'];
                }
            }
            // 2. Nearest deployed combat unit on map
            $bestSide = null;
            $bestDist = 999999;
            foreach ($deployedUnits as $du) {
                if (!$du['combat']) {
                    continue;
                }
                $d = $map->distance($hex, $du['hex']);
                if ($d < $bestDist) {
                    $bestDist = $d;
                    $bestSide = $du['side'];
                }
            }
            if ($bestSide !== null) {
                return $bestSide;
            }
            $hInfo = $map->hex($hex);
            return strtolower((string) ($hInfo['country'] ?? '')) === 'egypt' ? 'cw' : 'axis';
        };

        foreach ($map->places() as $placeId => $place) {
            if (empty($place['port'])) {
                continue;
            }
            $hex = (string) ($place['hex'] ?? ($place['hexes'][0] ?? ''));
            if ($hex === '') {
                continue;
            }
            $lowPid = strtolower($placeId);
            $specKey = str_starts_with($lowPid, 'alexandria') ? 'alexandria' : $lowPid;
            $spec = $portSpecs[$specKey] ?? ($portSpecs['all-others'] ?? ['efficiency_level' => 1, 'max_tons' => 100, 'sp_in' => 0, 'sp_out' => 0]);
            $sPort = $setupPorts[$placeId] ?? [];

            $maxLevel = (int) ($sPort['max_level'] ?? ($spec['efficiency_level'] ?? 1));
            $maxTons = (float) ($sPort['max_tons'] ?? ($spec['max_tons'] ?? 100));
            $override = $rawPortOverrides[$lowPid] ?? ($rawPortOverrides[$specKey] ?? null);
            $eff = isset($override['efficiency']) ? (int) $override['efficiency'] : (int) ($sPort['efficiency'] ?? $maxLevel);

            // R-027 / §55.25 Tobruk San Giorgio blockship penalty
            $blockPenalty = 0;
            if ($lowPid === 'tobruk' && $override !== null) {
                $notesBlob = strtolower(implode(' ', is_array($override['notes'] ?? null) ? $override['notes'] : []));
                if (str_contains($notesBlob, 'san giorgio') || $eff <= 2) {
                    $blockPenalty = 3;
                    $eff = min($eff, max(0, $maxLevel - $blockPenalty));
                }
            }

            $ceiling = max(0, $maxLevel - $blockPenalty);
            $damage = max(0, $ceiling - $eff);
            $side = $derivePortSide($lowPid, $hex);

            $state->data['logistics']['ports'][$placeId] = [
                'place_id' => $placeId,
                'hex' => $hex,
                'side' => $side,
                'max_level' => $maxLevel,
                'efficiency' => $eff,
                'damage' => $damage,
                'mined' => false,
                'mines' => 0,
                'max_tons' => $maxTons,
                'sp_in' => (int) ($sPort['sp_in'] ?? ($spec['sp_in'] ?? 0)),
                'sp_out' => (int) ($sPort['sp_out'] ?? ($spec['sp_out'] ?? 0)),
                'tonnage_used_this_turn' => 0.0,
                'blockship_penalty' => $blockPenalty,
            ];
        }

        // Ensure off-map Axis ports (Tripoli & Bizerta) exist
        foreach (['tripoli' => 'tripoli', 'bizerta' => 'tunisia'] as $pid => $boxHex) {
            if (!isset($state->data['logistics']['ports'][$pid])) {
                $spec = $portSpecs[$pid] ?? ['efficiency_level' => 10, 'max_tons' => 15000, 'sp_in' => 10, 'sp_out' => 15];
                $state->data['logistics']['ports'][$pid] = [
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
    }

    /**
     * Computes unbroken CW railway hexes from Alexandria east of any destroyed or Axis-held hex,
     * setting `cw_railhead` accurately (e.g. E3002 in El Alamein, C3430 in Crusader, D3714 in 1940-41).
     *
     * @param array<string, mixed> $construction
     */
    private static function hydrateRailroadAndPipeline(self $state, MapGraph $map, array $construction): void
    {
        $damaged = array_flip($state->data['logistics']['railroad']['damaged_hexes'] ?? []);
        $builtSet = array_flip($state->data['logistics']['railroad']['built_hexsides'] ?? []);

        $axisOccupied = [];
        foreach ($state->data['units'] as $u) {
            if (($u['side'] ?? '') === 'axis' && !empty($u['hex']) && $state->isCombatUnit($u)) {
                $axisOccupied[(string) $u['hex']] = true;
            }
        }

        // BFS from Alexandria along intact, non-Axis-held railroad edges
        $visited = [];
        $queue = [];
        foreach (['E3613', 'E3714'] as $startHex) {
            if ($map->hasHex($startHex) && !isset($damaged[$startHex]) && !isset($axisOccupied[$startHex])) {
                $visited[$startHex] = true;
                $queue[] = $startHex;
            }
        }

        $head = 0;
        while ($head < count($queue)) {
            $cur = $queue[$head++];
            foreach ($map->neighbors($cur) as $dir => $nb) {
                $nxt = (string) ($nb['hex'] ?? '');
                if ($nxt === '' || isset($visited[$nxt]) || isset($damaged[$nxt]) || isset($axisOccupied[$nxt])) {
                    continue;
                }
                $feats = $nb['features'] ?? [];
                $k1 = "{$cur}|{$nxt}";
                $k2 = "{$nxt}|{$cur}";
                $kDir = "{$cur}|{$dir}";
                $isBuiltEdge = isset($builtSet[$k1]) || isset($builtSet[$k2]) || isset($builtSet[$kDir]);
                $isRail = in_array('railroad', $feats, true)
                    || (in_array('unfinished-railroad', $feats, true) && $isBuiltEdge)
                    || $isBuiltEdge;
                if ($isRail) {
                    $visited[$nxt] = true;
                    $queue[] = $nxt;
                }
            }
        }

        $cwRailHexes = array_keys($visited);
        $state->data['logistics']['railroad']['cw_hexes'] = $cwRailHexes;

        // Compute westernmost intact CW rail hex
        $westernmost = null;
        $minCol = PHP_INT_MAX;
        foreach ($cwRailHexes as $h) {
            $info = $map->hex($h);
            $gCol = (int) ($info['global_col'] ?? PHP_INT_MAX);
            if ($gCol < $minCol) {
                $minCol = $gCol;
                $westernmost = $h;
            }
        }

        $declaredEnd = isset($construction['railroad_ends']) ? (string) $construction['railroad_ends'] : null;
        if ($declaredEnd !== null && isset($visited[$declaredEnd])) {
            $railhead = $declaredEnd;
        } else {
            $railhead = $westernmost ?? ($declaredEnd ?? 'D3714');
        }

        $state->data['logistics']['railroad']['cw_railhead'] = $railhead;
        $pipelineHexes = $state->data['logistics']['pipeline']['hexes'] ?? [];
        $state->data['logistics']['pipeline']['end_hex'] = $pipelineHexes !== []
            ? (string) $pipelineHexes[count($pipelineHexes) - 1]
            : $railhead;
    }

    /**
     * Hydrates starting fortifications, excluding sea hexes and perimeter centers,
     * and inferring side from occupying/nearest deployed units when unspecified.
     *
     * @param array<string, mixed> $setup
     * @param array<string, mixed> $construction
     */
    private static function hydrateFortifications(self $state, MapGraph $map, array $setup, array $construction): void
    {
        $rawForts = is_array($construction['fortifications'] ?? null) ? $construction['fortifications'] : [];
        $setupForts = is_array($setup['construction']['fortifications'] ?? null) ? $setup['construction']['fortifications'] : [];

        foreach ($rawForts as $idx => $rawFort) {
            $sFort = $setupForts[$idx] ?? [];
            $placement = is_array($rawFort['placement'] ?? null) ? $rawFort['placement'] : [];
            $candHexes = is_array($sFort['placement']['candidate_hexes'] ?? null)
                ? $sFort['placement']['candidate_hexes']
                : self::resolvePlacementHexes($placement, $map);

            // Filter strictly to non-sea / non-lake land hexes
            $landHexes = array_values(array_filter($candHexes, static function (string $h) use ($map): bool {
                $info = $map->hex($h);
                if ($info === null) {
                    return false;
                }
                return !in_array((string) ($info['terrain'] ?? 'sea'), ['sea', 'all-sea', 'lake'], true);
            }));

            // Exclude center hex when perimeter-only (e.g. fortifications around Bardia / Tobruk)
            $center = null;
            if (isset($placement['within']['of'])) {
                $center = (string) $placement['within']['of'];
                $constraint = strtolower((string) ($placement['constraint'] ?? ''));
                $radius = (int) ($placement['within']['hexes'] ?? 1);
                $withoutCenter = array_values(array_filter($landHexes, static fn (string $h): bool => $h !== $center));
                $countReq = (int) ($rawFort['count'] ?? count($withoutCenter));
                if ($withoutCenter !== [] && ($radius === 1 || str_contains($constraint, 'next to') || str_contains($constraint, 'around') || count($withoutCenter) >= $countReq)) {
                    $landHexes = $withoutCenter;
                }
            }

            $count = (int) ($rawFort['count'] ?? count($landHexes));
            $level = (int) ($rawFort['level'] ?? 1);
            $explicitSide = isset($rawFort['side']) && is_string($rawFort['side']) ? $rawFort['side'] : null;

            foreach (array_slice($landHexes, 0, max(1, $count)) as $fh) {
                $side = $explicitSide ?? self::inferHexSideFromUnits($state, $map, $fh, $center);
                $state->data['markers']['fortifications'][$fh] = [
                    'side' => $side,
                    'level' => $level,
                ];
            }
        }
    }

    private static function inferHexSideFromUnits(self $state, MapGraph $map, string $hex, ?string $centerHex = null): string
    {
        foreach ([$hex, $centerHex] as $checkHex) {
            if ($checkHex === null || $checkHex === '') {
                continue;
            }
            foreach ($state->data['units'] as $u) {
                if (($u['hex'] ?? '') === $checkHex && $state->isCombatUnit($u)) {
                    return (string) $u['side'];
                }
            }
        }
        $bestSide = 'cw';
        $bestDist = 999999;
        foreach ($state->data['units'] as $u) {
            $uh = (string) ($u['hex'] ?? '');
            if ($uh === '' || !$map->hasHex($uh) || !$state->isCombatUnit($u)) {
                continue;
            }
            $d = $map->distance($hex, $uh);
            if ($d < $bestDist) {
                $bestDist = $d;
                $bestSide = (string) $u['side'];
            }
        }
        return $bestSide;
    }

    /**
     * Hydrates starting minefields from both `construction.minefield_sets` (El Alamein)
     * and `construction.minefields` (flat string arrays or structured objects).
     *
     * @param array<string, mixed> $construction
     */
    private static function hydrateMinefields(self $state, DataLoader $data, MapGraph $map, array $construction): void
    {
        $scenarioLoader = $data->scenarioLoader();
        $minefields =& $state->data['markers']['minefields'];

        // 1. Structured minefield_sets (e.g. El Alamein CW 10+5 & Axis 14 + Tobruk/Libya sets)
        foreach (($construction['minefield_sets'] ?? []) as $mfSet) {
            if (!is_array($mfSet)) {
                continue;
            }
            $side = (string) ($mfSet['side'] ?? 'axis');
            $realTarget = (int) ($mfSet['real'] ?? 0);
            $dummyTarget = (int) ($mfSet['dummy'] ?? 0);
            $totalTarget = $realTarget + $dummyTarget;

            $chosen = [];
            // Explicit hex list
            if (!empty($mfSet['hexes']) && is_array($mfSet['hexes'])) {
                foreach ($mfSet['hexes'] as $h) {
                    $hs = (string) $h;
                    if ($map->hasHex($hs) && ($map->hex($hs)['terrain'] ?? 'sea') !== 'sea') {
                        $chosen[] = $hs;
                    }
                }
            }

            // Optional "more" additional hexes (e.g. CW +5 on sheet E)
            if (!empty($mfSet['more']) && is_array($mfSet['more'])) {
                $moreCount = (int) ($mfSet['more']['count'] ?? 0);
                $morePlacement = is_array($mfSet['more']['placement'] ?? null) ? $mfSet['more']['placement'] : [];
                $resolved = $scenarioLoader->resolvePlacement($morePlacement);
                $ranked = self::rankPassableCandidates($state, $map, $resolved['candidate_hexes'] ?? [], $side);
                foreach ($ranked as $cand) {
                    if ($moreCount <= 0) {
                        break;
                    }
                    if (!isset($minefields[$cand]) && !in_array($cand, $chosen, true)) {
                        $chosen[] = $cand;
                        $moreCount--;
                    }
                }
            }

            // Placement-based sets (e.g. within 3 of Tobruk, or sheets A-C beyond 5 of Tobruk)
            if ($chosen === [] && !empty($mfSet['placement']) && is_array($mfSet['placement'])) {
                $resolved = $scenarioLoader->resolvePlacement($mfSet['placement']);
                $beyond = is_array($mfSet['beyond'] ?? null) ? $mfSet['beyond'] : null;
                $candList = $resolved['candidate_hexes'] ?? [];
                if ($beyond !== null && !empty($beyond['of'])) {
                    $bOf = (string) $beyond['of'];
                    $bDist = (int) ($beyond['hexes'] ?? 0);
                    $candList = array_values(array_filter(
                        $candList,
                        static fn (string $h): bool => $map->distance($h, $bOf) > $bDist
                    ));
                }
                $ranked = self::rankPassableCandidates($state, $map, $candList, $side);
                $need = $totalTarget > 0 ? $totalTarget : count($ranked);
                foreach ($ranked as $cand) {
                    if (count($chosen) >= $need) {
                        break;
                    }
                    if (!isset($minefields[$cand])) {
                        $chosen[] = $cand;
                    }
                }
            }

            // Assign real first, then dummy
            $realPlaced = 0;
            foreach ($chosen as $mh) {
                $isDummy = ($totalTarget > 0) ? ($realPlaced >= $realTarget) : false;
                if (!$isDummy) {
                    $realPlaced++;
                }
                $minefields[$mh] = [
                    'side' => $side,
                    'points' => 1,
                    'dummy' => $isDummy,
                    'revealed' => false,
                ];
            }
        }

        // 2. Flat string arrays OR structured objects in construction.minefields
        foreach (($construction['minefields'] ?? []) as $mf) {
            if (is_string($mf)) {
                if ($map->hasHex($mf) && !isset($minefields[$mf]) && ($map->hex($mf)['terrain'] ?? 'sea') !== 'sea') {
                    $side = str_starts_with($mf, 'E') ? 'cw' : 'axis';
                    $minefields[$mf] = [
                        'side' => $side,
                        'points' => 1,
                        'dummy' => false,
                        'revealed' => false,
                    ];
                }
                continue;
            }
            if (!is_array($mf)) {
                continue;
            }
            $mfHexes = self::resolvePlacementHexes($mf['placement'] ?? [], $map);
            $side = (string) ($mf['side'] ?? 'axis');
            $dummy = (bool) ($mf['dummy'] ?? false);
            foreach ($mfHexes as $mh) {
                if (!isset($minefields[$mh]) && ($map->hex($mh)['terrain'] ?? 'sea') !== 'sea') {
                    $minefields[$mh] = [
                        'side' => $side,
                        'points' => (int) ($mf['points'] ?? 1),
                        'dummy' => $dummy,
                        'revealed' => false,
                    ];
                }
            }
        }
    }

    /**
     * Hydrates fixed Mediterranean/Malta/off-map facilities, scenario on-map airfields (including
     * `count`+`placement`), Malta status (`"standard"` -> 18, `all_refitted: true`), and all
     * starting air squadrons (`planes`, `german_planes`, `german`, `crete`, `squadrons`, `north_africa`).
     *
     * @param array<string, mixed> $scenario
     */
    private static function hydrateAirSetup(self $state, DataLoader $data, MapGraph $map, array $scenario): void
    {
        $facilities =& $state->data['air']['facilities'];
        $squadrons =& $state->data['air']['squadrons'];
        $scenarioLoader = $data->scenarioLoader();
        $startTurn = (int) ($scenario['start']['game_turn'] ?? 1);

        // 1. Fixed air facilities (Malta inset + Axis/CW off-map boxes)
        try {
            $fixed = $data->table('fixed-air-facilities');
            foreach (($fixed['rows'] ?? []) as $row) {
                $id = (string) ($row['id'] ?? '');
                if ($id === '' || isset($facilities[$id])) {
                    continue;
                }
                $area = (string) ($row['area'] ?? 'off_map');
                if ($area === 'off-map' || $area === 'mediterranean') {
                    $area = 'off_map';
                }
                $facilities[$id] = [
                    'id' => $id,
                    'name' => (string) ($row['name'] ?? $id),
                    'side' => (string) ($row['side'] ?? 'cw'),
                    'hex' => isset($row['hex']) ? (string) $row['hex'] : null,
                    'box' => $row['box'] ?? null,
                    'area' => $area,
                    'kind' => str_replace('-', '_', (string) ($row['kind'] ?? 'airfield')),
                    'max_capacity' => isset($row['max_capacity']) ? (int) $row['max_capacity'] : null,
                    'damage' => 0,
                    'sgsus' => 0,
                ];
            }
        } catch (\Throwable) {
            // Optional table guard
        }

        // 1b. Commonwealth off-map bases (Port Said, Abu Seier, Ismailia, Fayid, Deversoir, Kabrit, Ethiopia)
        try {
            $offMap = $data->table('air-off-map-distances');
            foreach (($offMap['commonwealth_bases'] ?? []) as $base) {
                $id = (string) ($base['id'] ?? '');
                if ($id === '' || isset($facilities[$id])) {
                    continue;
                }
                $facilities[$id] = [
                    'id' => $id,
                    'name' => (string) ($base['name'] ?? $id),
                    'side' => 'cw',
                    'hex' => (string) ($base['entry_hex'] ?? 'E4033'),
                    'entry_distance' => (int) ($base['hexes'] ?? 0),
                    'area' => 'off_map',
                    'kind' => !empty($base['flying_boat_basin']) ? 'flying_boat_basin' : 'airfield',
                    'max_capacity' => isset($base['max_squadrons']) ? (int) $base['max_squadrons'] : null,
                    'damage' => 0,
                    'sgsus' => 0,
                ];
            }
        } catch (\Throwable) {
            // Optional table guard
        }

        // 2. Scenario side air facilities & starting aircraft pools -> squadrons
        foreach (['axis', 'cw'] as $side) {
            $airCfg = $scenario['sides'][$side]['air'] ?? null;
            if (!is_array($airCfg)) {
                continue;
            }

            $sideFacilityIds = [];
            $usedAirHexes = [];
            $facByHex = [];
            $facByName = [];

            foreach (($airCfg['facilities'] ?? []) as $fIdx => $fEntry) {
                if (!is_array($fEntry)) {
                    continue;
                }
                if (!empty($fEntry['fixed'])) {
                    $fixedId = (string) $fEntry['fixed'];
                    if (!isset($facilities[$fixedId])) {
                        $facilities[$fixedId] = [
                            'id' => $fixedId,
                            'name' => ucwords(str_replace('-', ' ', $fixedId)),
                            'side' => $side,
                            'hex' => null,
                            'area' => 'off_map',
                            'kind' => 'airfield',
                            'max_capacity' => isset($fEntry['capacity']) ? (int) $fEntry['capacity'] : null,
                            'damage' => 0,
                            'sgsus' => 0,
                        ];
                    } elseif (isset($fEntry['capacity'])) {
                        $facilities[$fixedId]['max_capacity'] = (int) $fEntry['capacity'];
                    }
                    $sideFacilityIds[] = $fixedId;
                    $facByName[strtolower((string) $facilities[$fixedId]['name'])][] = $fixedId;
                    $facByName[strtolower($fixedId)][] = $fixedId;
                    continue;
                }

                $kind = str_replace('-', '_', (string) ($fEntry['kind'] ?? 'airfield'));
                $defaultCap = match ($kind) {
                    'airfield' => 6,
                    'flying_boat_basin' => 3,
                    default => 1,
                };
                $cap = isset($fEntry['capacity']) ? (int) $fEntry['capacity'] : $defaultCap;

                if (isset($fEntry['count'], $fEntry['placement']) && is_array($fEntry['placement'])) {
                    $cnt = max(1, (int) $fEntry['count']);
                    $resolved = $scenarioLoader->resolvePlacement($fEntry['placement']);
                    $preferCoastal = str_contains($kind, 'flying_boat');
                    $notWithin = is_array($fEntry['placement']['not_within'] ?? null) ? $fEntry['placement']['not_within'] : null;
                    $ranked = self::rankPassableCandidates($state, $map, $resolved['candidate_hexes'] ?? [], $side, $notWithin, $preferCoastal);
                    $baseName = (string) ($fEntry['name'] ?? ucwords(str_replace('_', ' ', $kind)));

                    $placed = 0;
                    foreach ($ranked as $candHex) {
                        if ($placed >= $cnt) {
                            break;
                        }
                        if (isset($usedAirHexes[$candHex])) {
                            continue;
                        }
                        $placed++;
                        $usedAirHexes[$candHex] = true;
                        $label = $cnt > 1 ? "{$baseName} #{$placed}" : $baseName;
                        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $baseName), '-'));
                        $facId = "fac:{$side}:{$slug}-" . strtolower($candHex);
                        $facilities[$facId] = [
                            'id' => $facId,
                            'name' => $label,
                            'side' => $side,
                            'hex' => $candHex,
                            'area' => 'on_map',
                            'kind' => $kind,
                            'max_capacity' => $cap,
                            'damage' => 0,
                            'sgsus' => 0,
                        ];
                        array_unshift($sideFacilityIds, $facId);
                        $facByHex[$candHex] = $facId;
                        $facByName[strtolower($baseName)][] = $facId;
                    }
                    continue;
                }

                $hex = isset($fEntry['hex']) ? (string) $fEntry['hex'] : null;
                $name = (string) ($fEntry['name'] ?? ($hex ?? "Airfield {$fIdx}"));
                $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $name), '-'));
                $facId = "fac:{$side}:{$slug}" . ($hex !== null ? '-' . strtolower($hex) : "-{$fIdx}");
                $facilities[$facId] = [
                    'id' => $facId,
                    'name' => $name,
                    'side' => $side,
                    'hex' => $hex,
                    'area' => $hex !== null ? 'on_map' : 'off_map',
                    'kind' => $kind,
                    'max_capacity' => $cap,
                    'damage' => 0,
                    'sgsus' => 0,
                ];
                if ($hex !== null) {
                    $usedAirHexes[$hex] = true;
                    $facByHex[$hex] = $facId;
                    array_unshift($sideFacilityIds, $facId);
                } else {
                    $sideFacilityIds[] = $facId;
                }
                $facByName[strtolower($name)][] = $facId;
            }

            // Distribute SGSUs (Italian/CW `sgsu`, German `german_sgsu`, `north_africa.sgsu`) across on-map facilities
            $parseSgsu = static function (mixed $v): int {
                if (is_int($v) || is_float($v)) {
                    return (int) $v;
                }
                if (is_string($v) && trim($v) !== '') {
                    return 20; // e.g. "as the Air Game rules allow"
                }
                return 0;
            };
            $totalSgsus = $parseSgsu($airCfg['sgsu'] ?? null)
                + $parseSgsu($airCfg['german_sgsu'] ?? null)
                + $parseSgsu($airCfg['north_africa']['sgsu'] ?? null);

            if ($totalSgsus > 0 && $sideFacilityIds !== []) {
                $onMapFacs = array_values(array_filter($sideFacilityIds, static fn (string $fid): bool => ($facilities[$fid]['area'] ?? '') === 'on_map'));
                $targets = $onMapFacs !== [] ? $onMapFacs : $sideFacilityIds;
                $perFac = max(1, (int) floor($totalSgsus / count($targets)));
                $rem = $totalSgsus;
                foreach ($targets as $fid) {
                    $give = min($rem, $perFac);
                    $facilities[$fid]['sgsus'] = (int) ($facilities[$fid]['sgsus'] ?? 0) + $give;
                    $rem -= $give;
                    if ($rem <= 0) {
                        break;
                    }
                }
                if ($rem > 0) {
                    $facilities[$targets[0]]['sgsus'] = (int) ($facilities[$targets[0]]['sgsus'] ?? 0) + $rem;
                }
            }

            // Helper to spawn squadrons from a planes list
            $spawnPlanes = static function (array $planes, array $candidateFacs, string $regionTag, bool $allRefitted = false) use (&$squadrons, $side): void {
                if ($candidateFacs === []) {
                    return;
                }
                $facIdx = 0;
                foreach ($planes as $pEntry) {
                    if (!is_array($pEntry)) {
                        continue;
                    }
                    $acId = (string) ($pEntry['aircraft_id'] ?? $pEntry['type'] ?? '');
                    if ($acId === '') {
                        continue;
                    }
                    $typeName = (string) ($pEntry['type'] ?? $acId);
                    $nation = $side === 'cw' ? 'cw' : (str_contains($acId, ':de:') ? 'de' : 'it');
                    $hasExplicitReady = array_key_exists('ready', $pEntry) || array_key_exists('refitted', $pEntry);
                    $total = (int) ($pEntry['available'] ?? $pEntry['count'] ?? ($pEntry['ready'] ?? ($pEntry['refitted'] ?? 0)));
                    $ready = $hasExplicitReady
                        ? (int) ($pEntry['ready'] ?? $pEntry['refitted'] ?? 0)
                        : ($allRefitted ? $total : 0);
                    if ($total <= 0 && $ready <= 0) {
                        continue;
                    }
                    $ready = min(max(0, $ready), max($ready, $total));
                    $notReady = max(0, $total - $ready);

                    // Split large air pools into realistic CNA squadrons (up to 18 aircraft each, §35.2)
                    $sqNum = 1;
                    $remReady = $ready;
                    $remNotReady = $notReady;
                    while ($remReady > 0 || $remNotReady > 0) {
                        $chunkReady = min(18, $remReady);
                        $space = 18 - $chunkReady;
                        $chunkNotReady = min($space, $remNotReady);
                        $remReady -= $chunkReady;
                        $remNotReady -= $chunkNotReady;

                        $facId = $candidateFacs[$facIdx % count($candidateFacs)];
                        $facIdx++;

                        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($typeName)), '-');
                        $sqId = "sq:{$nation}:{$regionTag}:{$slug}:{$sqNum}";
                        while (isset($squadrons[$sqId])) {
                            $sqNum++;
                            $sqId = "sq:{$nation}:{$regionTag}:{$slug}:{$sqNum}";
                        }
                        $squadrons[$sqId] = [
                            'id' => $sqId,
                            'name' => "{$typeName} Sq #{$sqNum}" . ($regionTag === 'malta' ? ' (Malta)' : ''),
                            'side' => $side,
                            'nation' => $nation,
                            'facility_id' => $facId,
                            'aircraft_type' => $acId,
                            'ready' => $chunkReady,
                            'damaged' => 0,
                            'refitting' => 0,
                            'not_ready' => $chunkNotReady,
                            'pilots' => $chunkReady + $chunkNotReady,
                            'mission' => null,
                            'target_hex' => null,
                            'fuel_needed' => 0.0,
                            'ammo_needed' => 0.0,
                        ];
                        $sqNum++;
                    }
                }
            };

            $sideAllRefitted = !empty($airCfg['all_refitted']);
            $onMapSideFacs = array_values(array_filter($sideFacilityIds, static fn (string $fid): bool => ($facilities[$fid]['area'] ?? '') === 'on_map'));
            $defaultFacs = $onMapSideFacs !== [] ? $onMapSideFacs : ($sideFacilityIds !== [] ? $sideFacilityIds : ($side === 'cw' ? ['abu-seier'] : ['tripoli']));

            // 2a. Standard `planes`
            if (!empty($airCfg['planes']) && is_array($airCfg['planes'])) {
                $spawnPlanes($airCfg['planes'], $defaultFacs, 'na', $sideAllRefitted);
            }

            // 2b. `german_planes` (Operation Crusader) & `german` (El Alamein array OR Rommel's Arrival schedule string)
            if (!empty($airCfg['german_planes']) && is_array($airCfg['german_planes'])) {
                $spawnPlanes($airCfg['german_planes'], $defaultFacs, 'de', $sideAllRefitted);
            }
            if (!empty($airCfg['german'])) {
                if (is_array($airCfg['german'])) {
                    $spawnPlanes($airCfg['german'], $defaultFacs, 'de', $sideAllRefitted);
                } elseif (is_string($airCfg['german']) && $side === 'axis') {
                    // e.g. Rommel's Arrival: "Every German plane due on the Axis Airplane Reinforcement Chart before GT 26 OpStage 3, all refitted."
                    try {
                        $axisSched = $data->table('axis-air-reinforcement-schedule');
                        $germanPool = [];
                        foreach (($axisSched['rows'] ?? []) as $row) {
                            $from = (int) ($row['game_turns']['from'] ?? 999);
                            if ($from >= $startTurn) {
                                continue;
                            }
                            foreach (($row['arrivals'] ?? []) as $arr) {
                                if (strtolower((string) ($arr['nation'] ?? '')) !== 'german' || empty($arr['count'])) {
                                    continue;
                                }
                                $acId = (string) ($arr['aircraft_id'] ?? $arr['aircraft'] ?? '');
                                if ($acId === '') {
                                    continue;
                                }
                                if (!isset($germanPool[$acId])) {
                                    $germanPool[$acId] = [
                                        'type' => (string) ($arr['aircraft'] ?? $acId),
                                        'aircraft_id' => $acId,
                                        'available' => 0,
                                        'refitted' => 0,
                                    ];
                                }
                                $germanPool[$acId]['available'] += (int) $arr['count'];
                                $germanPool[$acId]['refitted'] += (int) $arr['count'];
                            }
                        }
                        if ($germanPool !== []) {
                            $spawnPlanes(array_values($germanPool), $defaultFacs, 'de', true);
                        }
                    } catch (\Throwable) {
                        // Optional guard
                    }
                }
            }

            // 2c. `crete` bombers (El Alamein)
            if (!empty($airCfg['crete']) && is_array($airCfg['crete'])) {
                $creteFacs = isset($facilities['crete']) ? ['crete'] : $defaultFacs;
                $spawnPlanes($airCfg['crete'], $creteFacs, 'crete', $sideAllRefitted);
            }

            // 2d. `north_africa.planes` and `north_africa.squadrons` (Rommel's Arrival CW DAF)
            if (!empty($airCfg['north_africa']) && is_array($airCfg['north_africa'])) {
                $naAllRefitted = $sideAllRefitted || !empty($airCfg['north_africa']['all_refitted']);
                if (!empty($airCfg['north_africa']['planes']) && is_array($airCfg['north_africa']['planes'])) {
                    $spawnPlanes($airCfg['north_africa']['planes'], $defaultFacs, 'na', $naAllRefitted);
                }
                if (!empty($airCfg['north_africa']['squadrons']) && is_array($airCfg['north_africa']['squadrons'])) {
                    foreach ($airCfg['north_africa']['squadrons'] as $sIdx => $sqEntry) {
                        if (!is_array($sqEntry)) {
                            continue;
                        }
                        $sqHex = isset($sqEntry['hex']) ? (string) $sqEntry['hex'] : null;
                        if ($sqHex === null && !empty($sqEntry['place'])) {
                            $pl = $map->place((string) $sqEntry['place']);
                            $sqHex = $pl['hex'] ?? ($pl['hexes'][0] ?? null);
                        }
                        $targetFacs = $defaultFacs;
                        if ($sqHex !== null && isset($facByHex[$sqHex])) {
                            $targetFacs = [$facByHex[$sqHex]];
                        } elseif ($sqHex !== null && $map->hasHex($sqHex)) {
                            $newFid = "fac:{$side}:sqbase-" . strtolower($sqHex);
                            if (!isset($facilities[$newFid])) {
                                $facilities[$newFid] = [
                                    'id' => $newFid,
                                    'name' => (string) ($sqEntry['name'] ?? $sqHex),
                                    'side' => $side,
                                    'hex' => $sqHex,
                                    'area' => 'on_map',
                                    'kind' => 'airfield',
                                    'max_capacity' => 6,
                                    'damage' => 0,
                                    'sgsus' => 1,
                                ];
                                $facByHex[$sqHex] = $newFid;
                            }
                            $targetFacs = [$newFid];
                        }
                        $spawnPlanes([$sqEntry], $targetFacs, "na{$sIdx}", $naAllRefitted);
                    }
                }
            }

            // 2e. Top-level `squadrons` array (full ~700-plane DAF in El Alamein!)
            if (!empty($airCfg['squadrons']) && is_array($airCfg['squadrons'])) {
                foreach ($airCfg['squadrons'] as $bIdx => $baseBlock) {
                    if (!is_array($baseBlock) || empty($baseBlock['planes']) || !is_array($baseBlock['planes'])) {
                        continue;
                    }
                    $bHex = isset($baseBlock['hex']) ? (string) $baseBlock['hex'] : null;
                    $bName = (string) ($baseBlock['name'] ?? ($bHex ?? "base-{$bIdx}"));
                    $cleanName = strtolower(trim((string) preg_replace('/\s*\(off-map\)\s*/i', '', $bName)));
                    $cleanSlug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', $cleanName), '-'));

                    $targetFacs = [];
                    if ($bHex !== null && isset($facByHex[$bHex])) {
                        $targetFacs = [$facByHex[$bHex]];
                    } elseif (isset($facByName[$cleanName])) {
                        $targetFacs = $facByName[$cleanName];
                    } elseif (isset($facilities[$cleanSlug])) {
                        $targetFacs = [$cleanSlug];
                    } elseif ($bHex !== null && $map->hasHex($bHex)) {
                        // Create on-map airfield for named El Alamein bases like Idku (E3817), Jebel Hamzi (E2024), Degheila (E3512)
                        $newFid = "fac:{$side}:{$cleanSlug}-" . strtolower($bHex);
                        $facilities[$newFid] = [
                            'id' => $newFid,
                            'name' => $bName,
                            'side' => $side,
                            'hex' => $bHex,
                            'area' => 'on_map',
                            'kind' => 'airfield',
                            'max_capacity' => 6,
                            'damage' => 0,
                            'sgsus' => (int) ($baseBlock['sgsu'] ?? 1),
                        ];
                        $facByHex[$bHex] = $newFid;
                        $facByName[$cleanName][] = $newFid;
                        $targetFacs = [$newFid];
                    } else {
                        $targetFacs = $defaultFacs;
                    }

                    // Apply per-base SGSUs if listed
                    if (!empty($baseBlock['sgsu']) && is_numeric($baseBlock['sgsu']) && $targetFacs !== []) {
                        $baseSgsu = (int) $baseBlock['sgsu'];
                        $per = max(1, (int) floor($baseSgsu / count($targetFacs)));
                        foreach ($targetFacs as $tfid) {
                            if (isset($facilities[$tfid])) {
                                $facilities[$tfid]['sgsus'] = max((int) ($facilities[$tfid]['sgsus'] ?? 0), $per);
                            }
                        }
                    }

                    $spawnPlanes($baseBlock['planes'], $targetFacs, "daf{$bIdx}", $sideAllRefitted);
                }
            }

            // 2f. Malta setup (`facility_levels`: "standard" -> 18, `all_refitted: true`, `aa_points`, `planes`)
            if (!empty($airCfg['malta']) && is_array($airCfg['malta'])) {
                $malta = $airCfg['malta'];
                if (isset($malta['aa_points'])) {
                    $state->data['air']['malta']['aa_points'] = (int) $malta['aa_points'];
                }
                if (isset($malta['facility_levels'])) {
                    $rawLevels = $malta['facility_levels'];
                    $levels = (is_string($rawLevels) && strtolower($rawLevels) === 'standard')
                        ? 18
                        : (int) $rawLevels;
                    $state->data['air']['malta']['cw_availability'] = $levels;
                    $state->data['air']['malta']['status'] = ($levels <= 2) ? 'neutralized' : (($levels <= 10) ? 'suppressed' : 'active');
                    // Sync Malta facility damage with initial levels (3 airfields * 6 = 18 max)
                    $damageToApply = max(0, 18 - $levels);
                    $state->data['air']['malta']['airfield_damage'] = $damageToApply;
                    foreach ($facilities as $fid => &$f) {
                        if (($f['area'] ?? '') !== 'malta') {
                            continue;
                        }
                        $cap = (int) ($f['max_capacity'] ?? 6);
                        $take = min($cap, $damageToApply);
                        $f['damage'] = $take;
                        $damageToApply -= $take;
                    }
                    unset($f);
                }
                if (!empty($malta['planes']) && is_array($malta['planes'])) {
                    $maltaFacs = [];
                    foreach ($facilities as $fid => $f) {
                        if (($f['area'] ?? '') === 'malta') {
                            $maltaFacs[] = $fid;
                        }
                    }
                    if ($maltaFacs === []) {
                        $maltaFacs = ['luqa', 'takali', 'hal-far'];
                    }
                    $maltaAllRefitted = !empty($malta['all_refitted']) || $sideAllRefitted;
                    $spawnPlanes($malta['planes'], $maltaFacs, 'malta', $maltaAllRefitted);
                }
            }
        }
    }

    /**
     * Hydrates starting supply dumps from ScenarioLoader setup:
     * - Never multiplies `pooled: true` dumps by `count` (splits pool evenly across `count` dumps)
     * - Resolves `box`, `air_facility`, and `region`/`sheets` cleanly without placing onto enemy-held hexes
     *
     * @param array<string, mixed> $scenario
     * @param array<string, mixed> $setup
     */
    private static function hydrateSupplyDumps(
        self $state,
        DataLoader $data,
        MapGraph $map,
        array $scenario,
        array $setup,
        int $startTurn
    ): void {
        foreach (['axis', 'cw'] as $side) {
            $supplyList = $setup['sides'][$side]['supply'] ?? [];
            if (!is_array($supplyList) || $supplyList === []) {
                $rawSup = $scenario['sides'][$side]['supply'] ?? [];
                foreach ($rawSup as $sb) {
                    $supplyList[] = [
                        'placement' => $data->scenarioLoader()->resolvePlacement(is_array($sb['placement'] ?? null) ? $sb['placement'] : []),
                        'kind' => (string) ($sb['kind'] ?? 'dump'),
                        'count' => (int) ($sb['count'] ?? 1),
                        'pooled' => (bool) ($sb['pooled'] ?? false),
                        'ammo' => (int) ($sb['ammo'] ?? 0),
                        'fuel' => (int) ($sb['fuel'] ?? 0),
                        'stores' => (int) ($sb['stores'] ?? 0),
                        'water' => (int) ($sb['water'] ?? 0),
                    ];
                }
            }

            $friendlyOnMapAirHexes = [];
            foreach ($state->data['air']['facilities'] as $fac) {
                if (($fac['side'] ?? '') === $side && ($fac['area'] ?? '') === 'on_map' && !empty($fac['hex']) && $map->hasHex((string) $fac['hex'])) {
                    $friendlyOnMapAirHexes[] = (string) $fac['hex'];
                }
            }
            $friendlyOnMapAirHexes = array_values(array_unique($friendlyOnMapAirHexes));

            $fallbackHex = self::findSafeFriendlyBaseHex($state, $map, $side);
            $usedDumpHexes = [];

            foreach ($supplyList as $sIdx => $sup) {
                $placement = is_array($sup['placement'] ?? null) ? $sup['placement'] : [];
                $kind = (string) ($sup['kind'] ?? 'dump');
                $isDummy = str_contains($kind, 'dummy');
                $isAirFac = ($kind === 'air-facilities') || !empty($placement['air_facility']);
                $box = isset($placement['box']) && is_string($placement['box']) ? $placement['box'] : null;
                $count = max(1, (int) ($sup['count'] ?? 1));
                $pooled = !empty($sup['pooled']);

                $rawFuel = (float) ($sup['fuel'] ?? 0);
                $rawWater = (float) ($sup['water'] ?? 0);
                $rawAmmo = (float) ($sup['ammo'] ?? 0);
                $rawStores = (float) ($sup['stores'] ?? 0);

                // Box dump (e.g. Tripoli)
                if ($box !== null) {
                    $dumpId = "dump:{$side}:box-{$box}-{$sIdx}";
                    $total = $rawFuel + $rawWater + $rawAmmo + $rawStores;
                    $state->data['logistics']['dumps'][$dumpId] = [
                        'id' => $dumpId,
                        'side' => $side,
                        'hex' => $box,
                        'type' => $isDummy ? 'dummy' : 'real',
                        'constructed' => true,
                        'fuel' => $isDummy ? 0.0 : $rawFuel,
                        'water' => $isDummy ? 0.0 : $rawWater,
                        'ammo' => $isDummy ? 0.0 : $rawAmmo,
                        'stores' => $isDummy ? 0.0 : $rawStores,
                        'max_capacity' => max(10000.0, $total * 2.0),
                        'created_turn' => $startTurn,
                        'revealed' => false,
                    ];
                    continue;
                }

                // Air facility supply dump
                if ($isAirFac) {
                    $airHex = $friendlyOnMapAirHexes[0] ?? $fallbackHex;
                    if ($airHex !== null) {
                        $dumpId = "dump:{$side}:air-{$sIdx}";
                        $total = $rawFuel + $rawWater + $rawAmmo + $rawStores;
                        $state->data['logistics']['dumps'][$dumpId] = [
                            'id' => $dumpId,
                            'side' => $side,
                            'hex' => $airHex,
                            'type' => 'real',
                            'constructed' => true,
                            'fuel' => $rawFuel,
                            'water' => $rawWater,
                            'ammo' => $rawAmmo,
                            'stores' => $rawStores,
                            'max_capacity' => max(10000.0, $total * 2.0),
                            'created_turn' => $startTurn,
                            'revealed' => false,
                        ];
                    }
                    continue;
                }

                $notWithin = is_array($placement['not_within'] ?? null) ? $placement['not_within'] : null;
                $ranked = self::rankPassableCandidates($state, $map, is_array($placement['candidate_hexes'] ?? null) ? $placement['candidate_hexes'] : [], $side, $notWithin, false);
                if ($ranked === [] && $fallbackHex !== null) {
                    $ranked = [$fallbackHex];
                }
                if ($ranked === []) {
                    continue;
                }

                // Choose `$numDumps` distinct hexes (for pooled or multi-dump entries)
                $numDumps = ($pooled || $isDummy) ? min($count, count($ranked)) : 1;
                $pickedHexes = [];
                foreach ($ranked as $ch) {
                    if (count($pickedHexes) >= $numDumps) {
                        break;
                    }
                    if (!isset($usedDumpHexes[$ch]) || count($ranked) <= $numDumps) {
                        $pickedHexes[] = $ch;
                        $usedDumpHexes[$ch] = true;
                    }
                }
                if ($pickedHexes === []) {
                    $pickedHexes = [$ranked[0]];
                }

                $n = count($pickedHexes);
                // Pooled dumps divide the pool evenly across the $n dumps (NEVER multiply by count!)
                // Non-pooled single dumps get exact values (not multiplied by count if pooled, and only count if multi-unit non-pooled)
                $div = $pooled ? (float) $n : 1.0;
                $mult = (!$pooled && !$isDummy) ? (float) $count : 1.0;
                $fEach = $isDummy ? 0.0 : round(($rawFuel * $mult) / $div, 2);
                $wEach = $isDummy ? 0.0 : round(($rawWater * $mult) / $div, 2);
                $aEach = $isDummy ? 0.0 : round(($rawAmmo * $mult) / $div, 2);
                $sEach = $isDummy ? 0.0 : round(($rawStores * $mult) / $div, 2);
                $eachTotal = $fEach + $wEach + $aEach + $sEach;

                foreach ($pickedHexes as $pIdx => $dHex) {
                    $dumpId = $n > 1 ? "dump:{$side}:init-{$sIdx}-{$pIdx}" : "dump:{$side}:init-{$sIdx}";
                    $state->data['logistics']['dumps'][$dumpId] = [
                        'id' => $dumpId,
                        'side' => $side,
                        'hex' => $dHex,
                        'type' => $isDummy ? 'dummy' : 'real',
                        'constructed' => true,
                        'fuel' => $fEach,
                        'water' => $wEach,
                        'ammo' => $aEach,
                        'stores' => $sEach,
                        'max_capacity' => max(10000.0, $eachTotal * 2.0),
                        'created_turn' => $startTurn,
                        'revealed' => false,
                    ];
                }
            }
        }
    }

    /**
     * Hydrates scenario `sides.*.trucks` into 3–4 regional supply convoys per side
     * positioned at friendly rear dumps, ports, or railheads.
     *
     * @param array<string, mixed> $setup
     */
    private static function hydrateRegionalConvoys(self $state, MapGraph $map, array $setup): void
    {
        foreach (['axis', 'cw'] as $side) {
            $enemySide = self::enemySide($side);
            $enemyHexes = [];
            foreach ($state->data['units'] as $u) {
                if (($u['side'] ?? '') === $enemySide && !empty($u['hex'])) {
                    $enemyHexes[(string) $u['hex']] = true;
                }
            }

            // Sum scenario truck pools (prefer 'any' use; fall back to all truck blocks)
            $pool = ['light' => 0, 'medium' => 0, 'heavy' => 0];
            $truckBlocks = $setup['sides'][$side]['trucks'] ?? [];
            foreach ($truckBlocks as $tb) {
                if (($tb['use'] ?? 'any') !== 'any') {
                    continue;
                }
                $pool['light'] += (int) ($tb['trucks']['light'] ?? 0);
                $pool['medium'] += (int) ($tb['trucks']['medium'] ?? 0);
                $pool['heavy'] += (int) ($tb['trucks']['heavy'] ?? 0);
            }
            if (($pool['light'] + $pool['medium'] + $pool['heavy']) <= 0) {
                foreach ($truckBlocks as $tb) {
                    $pool['light'] += (int) ($tb['trucks']['light'] ?? 0);
                    $pool['medium'] += (int) ($tb['trucks']['medium'] ?? 0);
                    $pool['heavy'] += (int) ($tb['trucks']['heavy'] ?? 0);
                }
            }

            // Collect 3–4 distinct friendly rear dump / port / railhead hexes on map
            $anchorHexes = [];
            foreach ($state->data['logistics']['dumps'] as $d) {
                $dh = (string) ($d['hex'] ?? '');
                if (($d['side'] ?? '') === $side && ($d['type'] ?? 'real') === 'real' && $dh !== '' && $map->hasHex($dh) && !isset($enemyHexes[$dh])) {
                    $anchorHexes[$dh] = true;
                }
            }
            foreach ($state->data['logistics']['ports'] as $p) {
                $ph = (string) ($p['hex'] ?? '');
                if (($p['side'] ?? '') === $side && $ph !== '' && $map->hasHex($ph) && !isset($enemyHexes[$ph])) {
                    $anchorHexes[$ph] = true;
                }
            }
            if ($side === 'cw') {
                $rh = (string) ($state->data['logistics']['railroad']['cw_railhead'] ?? '');
                if ($rh !== '' && $map->hasHex($rh) && !isset($enemyHexes[$rh])) {
                    $anchorHexes[$rh] = true;
                }
            }
            if ($anchorHexes === []) {
                $fb = self::findSafeFriendlyBaseHex($state, $map, $side);
                if ($fb !== null && $map->hasHex($fb)) {
                    $anchorHexes[$fb] = true;
                }
            }

            // Trucks start where they can fill up: dumps with fuel, plus the Cairo base for the Commonwealth.
            $fueled = $side === 'cw' && $map->hasHex('E1830') && !isset($enemyHexes['E1830']) ? ['E1830' => true] : [];
            foreach ($state->data['logistics']['dumps'] as $d) {
                if (isset($anchorHexes[$d['hex'] ?? '']) && ($d['side'] ?? '') === $side && (float) ($d['fuel'] ?? 0.0) > 0.0) {
                    $fueled[(string) $d['hex']] = true;
                }
            }

            $anchors = array_slice(array_keys($fueled ?: $anchorHexes), 0, 6);
            if ($anchors === []) {
                continue;
            }

            // Default fallback pool if scenario listed no separate truck pool
            if (($pool['light'] + $pool['medium'] + $pool['heavy']) <= 0) {
                $pool = ['light' => 10, 'medium' => 30, 'heavy' => 10];
            }

            // Columns of about 30 truck points can serve several positions in the same stage.
            $numConvoys = min(max(count($anchors), (int) ceil(array_sum($pool) / 30)), 12);

            for ($i = 0; $i < $numConvoys; $i++) {
                $cHex = $anchors[$i % count($anchors)];
                $slice = [
                    'light' => (int) floor($pool['light'] / $numConvoys) + ($i < ($pool['light'] % $numConvoys) ? 1 : 0),
                    'medium' => (int) floor($pool['medium'] / $numConvoys) + ($i < ($pool['medium'] % $numConvoys) ? 1 : 0),
                    'heavy' => (int) floor($pool['heavy'] / $numConvoys) + ($i < ($pool['heavy'] % $numConvoys) ? 1 : 0),
                ];
                if (($slice['light'] + $slice['medium'] + $slice['heavy']) <= 0) {
                    continue;
                }
                $cid = "convoy:{$side}:supply-" . ($i + 1);
                $state->data['logistics']['convoys'][$cid] = [
                    'id' => $cid,
                    'side' => $side,
                    'nation' => $side === 'cw' ? 'cw' : 'it',
                    'hex' => $cHex,
                    'trucks' => $slice,
                    'cpa_base' => 30,
                    'cpa_used' => 0.0,
                    'cargo' => ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0],
                    'leapfrog_locked' => false,
                    'route' => [],
                ];
            }
        }
    }

    private static function findSafeFriendlyBaseHex(self $state, MapGraph $map, string $side): ?string
    {
        $enemySide = self::enemySide($side);
        $enemyHexes = [];
        foreach ($state->data['units'] as $u) {
            if (($u['side'] ?? '') === $enemySide && !empty($u['hex'])) {
                $enemyHexes[(string) $u['hex']] = true;
            }
        }

        // 1. Friendly on-map port
        foreach ($state->data['logistics']['ports'] as $p) {
            $ph = (string) ($p['hex'] ?? '');
            if (($p['side'] ?? '') === $side && $ph !== '' && $map->hasHex($ph) && !isset($enemyHexes[$ph])) {
                return $ph;
            }
        }
        // 2. CW railhead
        if ($side === 'cw') {
            $rh = (string) ($state->data['logistics']['railroad']['cw_railhead'] ?? '');
            if ($rh !== '' && $map->hasHex($rh) && !isset($enemyHexes[$rh])) {
                return $rh;
            }
        }
        // 3. First friendly deployed unit hex
        foreach ($state->data['units'] as $u) {
            $uh = (string) ($u['hex'] ?? '');
            if (($u['side'] ?? '') === $side && $uh !== '' && $map->hasHex($uh) && !isset($enemyHexes[$uh])) {
                return $uh;
            }
        }
        return $side === 'cw' ? 'E3613' : 'A1816';
    }
}
