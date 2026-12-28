<?php

declare(strict_types=1);

namespace CNA\AI;

use CNA\App\Config;
use CNA\Data\DataLoader;
use CNA\Data\MapGraph;
use CNA\Engine\FogOfWar;
use CNA\Engine\GameState;
use CNA\Engine\LogisticsEngine;
use CNA\Engine\SequenceOfPlay;

/**
 * Authentic 5-Role CNA Command Staff Hierarchy (cinc, logistics, frontline, air, rear).
 *
 * Strictly enforces Fog-of-War isolation via FogOfWar::filter() before building any sitrep
 * or LLM prompt, ensuring an AI side NEVER observes hidden enemy units, dumps, convoys,
 * air squadrons, minefields, or PRNG internals.
 *
 * Produces validated structured strategic directives and in-character staff dispatches
 * (including inter-staff disagreements). Never mutates GameState directly.
 */
final class CommandStaff
{
    public const array ROLES = Config::STAFF_ROLES; // ['cinc', 'logistics', 'air', 'frontline', 'rear']
    public const array VALID_POSTURES = ['offensive', 'defensive', 'consolidate', 'withdraw'];
    public const array VALID_SUPPLY_PRIORITIES = ['fuel', 'water', 'ammo', 'stores'];
    public const array VALID_AIR_PRIORITIES = ['recon', 'malta', 'tactical', 'interdiction'];
    public const array VALID_RISK_TOLERANCES = ['low', 'medium', 'high'];

    private const DOCTRINES = [
        'assault_doctrine' => ['attrition_barrage', 'armored_flank', 'fortress_storm'],
        'ration_policy' => ['fuel_to_armour', 'water_and_pasta_first', 'balanced_stockpile'],
        'production_focus' => ['heavy_armour', 'anti_tank_artillery', 'trucks', 'infantry'],
        'air_doctrine' => CommanderProfiles::AIR,
    ];

    private LlmClient $llm;
    private FogOfWar $fow;
    private LogisticsEngine $logistics;

    public function __construct(
        ?LlmClient $llm = null,
        ?FogOfWar $fow = null,
        ?LogisticsEngine $logistics = null
    ) {
        $this->llm = $llm ?? new LlmClient();
        $this->fow = $fow ?? new FogOfWar();
        $this->logistics = $logistics ?? new LogisticsEngine();
    }

    public function llm(): LlmClient
    {
        return $this->llm;
    }

    /**
     * Builds a strictly Fog-of-War-filtered situation report for `$side` ('axis'|'cw').
     * Never accesses unfiltered enemy state.
     *
     * @return array<string, mixed>
     */
    public function buildSitrep(GameState $state, DataLoader $data, string $side): array
    {
        $map = $data->mapGraph();
        // STRICT FoW ISOLATION: only ever inspect $filtered!
        $filtered = $this->fow->filter($state, $side, $map);

        $turn = (int) ($filtered['turn'] ?? 1);
        $opstage = (int) ($filtered['opstage'] ?? 1);
        $phase = (string) ($filtered['phase'] ?? '');
        $calendar = $data->table('calendar');
        $calInfo = SequenceOfPlay::calendarForTurn($calendar, $turn);

        $activeUnits = 0;
        $combatSp = 0;
        $readyCombatSp = 0;
        $motorizedCount = 0;
        $cohesionSum = 0;
        $dehydratedCount = 0;
        $pastaShortCount = 0;
        $lowFuelCount = 0;
        $lowAmmoCount = 0;
        $unitSupplies = ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0];
        $friendlySummary = [];
        $spottedEnemies = [];

        foreach (($filtered['units'] ?? []) as $uid => $u) {
            $uSide = (string) ($u['side'] ?? '');
            $status = (string) ($u['status'] ?? 'active');
            $hex = $u['hex'] ?? null;

            if ($uSide === $side) {
                if (!is_string($hex) || $hex === '' || in_array($status, ['eliminated', 'surrendered', 'withdrawn', 'reinforcement'], true)) {
                    continue;
                }
                $activeUnits++;
                $sp = (int) ($u['strength_points'] ?? 0);
                $combatSp += $sp;
                if (!empty($u['motorized'])) {
                    $motorizedCount++;
                }
                $unitCoh = (int) ($u['cohesion'] ?? 0);
                // Clamp per-unit cohesion to SPI §6.26 collapse floor (-26) so isolated stranded units don't skew theater avg
                $cohesionSum += max(-26, $unitCoh);
                $isDeh = !empty($u['dehydrated']) || (int) ($u['water_shortage_stages'] ?? 0) > 0;
                if ($sp > 0 && $unitCoh > -12 && !$isDeh) {
                    $readyCombatSp += $sp;
                }
                if ($isDeh) {
                    $dehydratedCount++;
                }
                if (($u['nation'] ?? '') === 'it' && array_key_exists('pasta_fed', $u) && $u['pasta_fed'] === false) {
                    $pastaShortCount++;
                }
                $sup = $u['supplies'] ?? [];
                foreach (['fuel', 'water', 'ammo', 'stores'] as $k) {
                    $unitSupplies[$k] += (float) ($sup[$k] ?? 0.0);
                }
                if (!empty($u['motorized']) && (float) ($sup['fuel'] ?? 0.0) < 4.0) {
                    $lowFuelCount++;
                }
                if ($sp > 0 && (float) ($sup['ammo'] ?? 0.0) < 2.0) {
                    $lowAmmoCount++;
                }
                if (count($friendlySummary) < 12) {
                    $friendlySummary[] = [
                        'id' => $uid,
                        'name' => (string) ($u['name'] ?? $uid),
                        'hex' => $hex,
                        'sp' => $sp,
                        'cohesion' => (int) ($u['cohesion'] ?? 0),
                        'fuel' => round((float) ($sup['fuel'] ?? 0.0), 1),
                        'water' => round((float) ($sup['water'] ?? 0.0), 1),
                    ];
                }
            } else {
                // Only enemy units that survived FogOfWar::filter() appear here!
                $spottedEnemies[] = [
                    'id' => $uid,
                    'name' => (string) ($u['name'] ?? 'Unidentified unit'),
                    'hex' => $hex,
                    'unit_class' => (string) ($u['unit_class'] ?? 'unknown'),
                    'echelon' => (string) ($u['echelon'] ?? 'unknown'),
                    'intel_level' => (string) ($u['intel_level'] ?? 'spotted'),
                    'strength_points' => $u['strength_points'] ?? null,
                ];
            }
        }

        // Friendly & spotted enemy dumps
        $dumpSupplies = ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0];
        $friendlyDumpCount = 0;
        $dumpHexes = [];
        $spottedEnemyDumps = [];
        foreach (($filtered['logistics']['dumps'] ?? []) as $did => $dump) {
            if (($dump['side'] ?? '') === $side) {
                if (($dump['type'] ?? 'real') !== 'dummy') {
                    $friendlyDumpCount++;
                    if (!empty($dump['hex'])) {
                        $dumpHexes[$dump['hex']] = true;
                    }
                    foreach (['fuel', 'water', 'ammo', 'stores'] as $k) {
                        $dumpSupplies[$k] += (float) ($dump[$k] ?? 0.0);
                    }
                }
            } else {
                $spottedEnemyDumps[] = [
                    'id' => $did,
                    'hex' => (string) ($dump['hex'] ?? ''),
                    'type' => (string) ($dump['type'] ?? 'unknown'),
                ];
            }
        }

        // Friendly & spotted enemy convoys
        $friendlyConvoys = 0;
        $spottedEnemyConvoys = [];
        foreach (($filtered['logistics']['convoys'] ?? []) as $cid => $convoy) {
            if (($convoy['side'] ?? '') === $side) {
                $friendlyConvoys++;
            } else {
                $spottedEnemyConvoys[] = ['id' => $cid, 'hex' => (string) ($convoy['hex'] ?? '')];
            }
        }

        // Friendly ports effective tonnage + actual Tobruk port telemetry (no 1940 hardcoding!)
        $portCount = 0;
        $totalEffectiveTons = 0.0;
        $friendlyPortsDetail = [];
        $tobrukInfo = null;
        foreach (($filtered['logistics']['ports'] ?? []) as $pid => $port) {
            if (($port['side'] ?? '') === $side) {
                $portCount++;
                $effTons = round($this->logistics->effectivePortTonnage($port, $data), 1);
                $totalEffectiveTons += $effTons;
                $friendlyPortsDetail[(string) $pid] = [
                    'hex' => (string) ($port['hex'] ?? ''),
                    'efficiency' => (int) ($port['efficiency'] ?? 0),
                    'max_level' => (int) ($port['max_level'] ?? 0),
                    'blockship_penalty' => (int) ($port['blockship_penalty'] ?? 0),
                    'effective_tons' => $effTons,
                ];
            }
            if (strtolower((string) $pid) === 'tobruk') {
                $tobrukInfo = [
                    'side' => (string) ($port['side'] ?? ''),
                    'hex' => (string) ($port['hex'] ?? 'C4807'),
                    'efficiency' => ($port['side'] ?? '') === $side ? (int) ($port['efficiency'] ?? 0) : null,
                    'blockship_penalty' => ($port['side'] ?? '') === $side ? (int) ($port['blockship_penalty'] ?? 0) : 0,
                ];
            }
        }

        // Collect real named frontline divisions/HQs for historically accurate dispatches
        $namedFormations = [];
        foreach (($filtered['units'] ?? []) as $uid => $u) {
            if (($u['side'] ?? '') !== $side || empty($u['hex'])) {
                continue;
            }
            if (in_array((string) ($u['status'] ?? 'active'), ['eliminated', 'surrendered', 'withdrawn', 'reinforcement'], true)) {
                continue;
            }
            $echelon = strtolower((string) ($u['echelon'] ?? ''));
            $uType = strtolower((string) ($u['unit_type'] ?? ''));
            $name = trim((string) ($u['name'] ?? ''));
            if ($name !== '' && ($echelon === 'division' || $echelon === 'super-brigade' || $echelon === 'brigade' || $uType === 'hq')) {
                if (!in_array($name, $namedFormations, true)) {
                    $namedFormations[] = $name;
                }
            }
            if (count($namedFormations) >= 6) {
                break;
            }
        }
        if ($namedFormations === []) {
            foreach (array_slice($friendlySummary, 0, 4) as $fs) {
                $namedFormations[] = (string) $fs['name'];
            }
        }

        $railheadHex = $side === 'cw'
            ? ($filtered['logistics']['railroad']['cw_railhead'] ?? null)
            : ($filtered['logistics']['railroad']['axis_railhead'] ?? null);
        $railheadLabel = 'forward supply hubs';
        if (is_string($railheadHex) && $railheadHex !== '') {
            $railPlace = null;
            foreach ($map->places() as $placeId => $place) {
                $pHex = $place['hex'] ?? null;
                $pHexes = is_array($place['hexes'] ?? null) ? $place['hexes'] : [];
                if ($pHex === $railheadHex || in_array($railheadHex, $pHexes, true)) {
                    $railPlace = (string) ($place['name'] ?? ucwords(str_replace('-', ' ', (string) $placeId)));
                    break;
                }
            }
            $railheadLabel = $railPlace !== null
                ? "{$railPlace} railhead ({$railheadHex})"
                : "forward railhead ({$railheadHex})";
        }

        // Actual fuel evaporation rate (§49.3: CW 9% Sep 1940..Aug 1941 = GT 1..46, 6% thereafter; Axis 6%)
        $evapPct = ($side === 'cw' && $turn <= 46) ? 9 : 6;
        $scenarioId = (string) ($filtered['scenario_id'] ?? 'scenario:grazianis-offensive');
        $scenarioName = $scenarioId;
        try {
            $scMeta = $data->scenario($scenarioId, false);
            if (!empty($scMeta['name'])) {
                $scenarioName = (string) $scMeta['name'];
            }
        } catch (\Throwable) {
            // Keep scenarioId
        }

        // Friendly air squadrons (enemy squadrons are already stripped by FogOfWar::filter)
        $readyAircraft = $readySquadrons = 0;
        $notReadyAircraft = 0;
        $squadronCount = 0;
        foreach (($filtered['air']['squadrons'] ?? []) as $sq) {
            if (($sq['side'] ?? '') === $side) {
                $squadronCount++;
                $readySquadrons += (int) (($sq['ready'] ?? 0) > 0);
                $readyAircraft += (int) ($sq['ready'] ?? 0);
                $notReadyAircraft += (int) ($sq['not_ready'] ?? 0);
            }
        }

        $avgCohesion = $activeUnits > 0 ? round($cohesionSum / $activeUnits, 2) : 0.0;
        $readySpRatio = $combatSp > 0 ? round($readyCombatSp / $combatSp, 3) : 1.0;
        $totalSupplies = [
            'fuel' => round($unitSupplies['fuel'] + $dumpSupplies['fuel'], 1),
            'water' => round($unitSupplies['water'] + $dumpSupplies['water'], 1),
            'ammo' => round($unitSupplies['ammo'] + $dumpSupplies['ammo'], 1),
            'stores' => round($unitSupplies['stores'] + $dumpSupplies['stores'], 1),
        ];

        $objectiveHexes = self::scenarioObjectiveHexes($data, $scenarioId, $side, $state);

        // Detect operational crises from FoW-filtered data
        $crises = [];
        if ($pastaShortCount > 0) {
            $crises[] = "italian_pasta_shortage:{$pastaShortCount}";
        }
        if ($dehydratedCount > 0) {
            $crises[] = "dehydration:{$dehydratedCount}";
        }
        if ($lowFuelCount >= 3 || ($motorizedCount > 0 && $totalSupplies['fuel'] < 20.0)) {
            $crises[] = "fuel_shortage:{$lowFuelCount}";
        }
        if ($avgCohesion <= -8.0) {
            $crises[] = 'cohesion_degraded';
        }
        if (($filtered['weather']['condition'] ?? 'normal') === 'hot') {
            $crises[] = 'hot_weather_evaporation';
        }
        if ($side === 'axis' && !str_contains($scenarioId, 'the-last-chance') && (($filtered['air']['malta']['status'] ?? 'active') === 'active')) {
            $crises[] = 'malta_active';
        }
        if ($side === 'axis' && $totalEffectiveTons < 2000.0 && $portCount > 0) {
            $crises[] = 'port_bottleneck';
        }

        $vic = is_array($filtered['victory'] ?? null) ? $filtered['victory'] : [];
        $axisVp = (float) ($vic['axis_vp'] ?? 0.0);
        $cwVp = (float) ($vic['cw_vp'] ?? 0.0);
        $ownVp = $side === 'axis' ? $axisVp : $cwVp;
        $enemyVp = $side === 'axis' ? $cwVp : $axisVp;

        return [
            'side' => $side,
            'scenario_id' => $scenarioId,
            'scenario_name' => $scenarioName,
            'turn' => $turn,
            'opstage' => $opstage,
            'phase' => $phase,
            'date_label' => $calInfo['label'],
            'victory' => [
                'axis_vp' => $axisVp,
                'cw_vp' => $cwVp,
                'own_vp' => $ownVp,
                'enemy_vp' => $enemyVp,
                'vp_margin' => round($ownVp - $enemyVp, 1),
            ],
            'weather' => $filtered['weather'] ?? ['season' => 'autumn', 'condition' => 'normal', 'water_mult' => 1],
            'malta' => [
                'status' => (string) ($filtered['air']['malta']['status'] ?? 'active'),
                'airfield_damage' => (int) ($filtered['air']['malta']['airfield_damage'] ?? 0),
            ],
            'friendly' => [
                'active_units' => $activeUnits,
                'combat_sp' => $combatSp,
                'ready_combat_sp' => $readyCombatSp,
                'ready_sp_ratio' => $readySpRatio,
                'motorized_units' => $motorizedCount,
                'avg_cohesion' => $avgCohesion,
                'low_fuel_units' => $lowFuelCount,
                'low_ammo_units' => $lowAmmoCount,
                'dehydrated_units' => $dehydratedCount,
                'pasta_short_units' => $pastaShortCount,
                'supplies' => $totalSupplies,
                'dumps_count' => $friendlyDumpCount,
                'dump_hexes' => array_slice(array_keys($dumpHexes), 0, 20),
                'low_fuel_pct' => round(100 * $lowFuelCount / max(1, $motorizedCount), 1),
                'convoys_count' => $friendlyConvoys,
                'evaporation_pct' => $evapPct,
                'tobruk' => $tobrukInfo,
                'named_formations' => $namedFormations,
                'ports' => [
                    'count' => $portCount,
                    'total_effective_tons' => round($totalEffectiveTons, 1),
                    'list' => $friendlyPortsDetail,
                ],
                'air' => [
                    'squadrons' => $squadronCount, 'ready_squadrons' => $readySquadrons,
                    'ready_aircraft' => $readyAircraft,
                    'not_ready_aircraft' => $notReadyAircraft,
                ],
                'railhead' => $railheadHex,
                'railhead_label' => $railheadLabel,
                'units_sample' => $friendlySummary,
            ],
            'spotted_enemies' => $spottedEnemies,
            'spotted_enemy_dumps' => $spottedEnemyDumps,
            'spotted_enemy_convoys' => $spottedEnemyConvoys,
            'objective_hexes' => $objectiveHexes,
            'crises' => $crises,
        ];
    }

    /**
     * Convenes the AI Command Staff at a strategic boundary (Game-Turn start, crisis, or manual consultation).
     * Returns in-character staff dispatches (including inter-staff disagreements) and validated directives.
     *
     * @param string[] $rolesToConsult Defaults to ['logistics', 'frontline', 'air', 'cinc'] (full council adds 'rear')
     * @param array<string, mixed> $aiConfigOverrides
     * @return array{
     *   sitrep: array<string, mixed>,
     *   messages: list<array<string, mixed>>,
     *   directives: array<string, array<string, mixed>>,
     *   council: array, memory_notes: list<array>, llm_calls: int
     * }
     */
    public function conveneStaff(
        GameState $state,
        DataLoader $data,
        string $side,
        array $rolesToConsult = ['logistics', 'frontline', 'air', 'rear', 'cinc'],
        array $aiConfigOverrides = [],
        string $reason = 'strategic_boundary',
        array $councilContext = []
    ): array {
        $progress = $councilContext['progress'] ?? static function (array $update): void {};
        try {
            return $this->runTurnCouncil($state, $data, $side, $rolesToConsult, $aiConfigOverrides, $reason, $councilContext, $progress);
        } finally {
            $progress(['active' => false, 'round' => 0, 'last_completed_at' => gmdate('c')]);
        }
    }

    private function runTurnCouncil(GameState $state, DataLoader $data, string $side, array $rolesToConsult,
        array $aiConfigOverrides, string $reason, array $councilContext, callable $progress): array
    {
        $start = hrtime(true);
        $progress(['active' => true, 'round' => 1, 'label' => 'R1 Parallel Specialist Briefs']);
        $map = $data->mapGraph();
        $sitrep = $this->buildSitrep($state, $data, $side);
        $turn = (int) $sitrep['turn'];
        $opstage = (int) $sitrep['opstage'];
        $phase = (string) $sitrep['phase'];

        $messages = [];
        $directives = [];
        $cfg = $councilContext['council_config'] ?? [];
        $specialists = array_unique(array_intersect($rolesToConsult, ['logistics', 'frontline', 'air', 'rear']));
        $hasCinc = in_array('cinc', $rolesToConsult, true);
        $debate = $hasCinc && count($specialists) >= 2 && ($cfg['enabled'] ?? true)
            && ($cfg['mode'] ?? 'council') === 'council' && ($cfg['max_rounds'] ?? 3) >= 3;
        $orderRound = $debate ? 3 : ($specialists ? 2 : 1);
        $stage = compact('turn', 'opstage', 'phase', 'side');
        $context = compact('side', 'sitrep');

        // Only forward this side's operational aggregates and distilled lessons, never raw event metadata.
        $digest = $councilContext['digest'] ?? [];
        $digest = ($digest['side'] ?? null) === $side ? array_intersect_key($digest, array_flip([
            'side', 'from_turn', 'to_turn', 'combats', 'eliminations', 'surrenders', 'dogfights',
            'own_dehydrations', 'own_pasta_shortages', 'own_convoy_moves', 'port_flips', 'recent_highlights',
        ])) : [];
        $memories = [];
        foreach ($councilContext['memories'] ?? [] as $note) {
            if (($note['side'] ?? null) === $side && is_string($note['summary'] ?? null) && ($note['turn'] ?? 0) <= $turn) {
                $memories[] = array_intersect_key($note, array_flip(['turn', 'opstage', 'role', 'kind', 'summary', 'sector_hex']));
            }
        }
        $history = compact('digest', 'memories');
        $plan = $councilContext['campaign_plan'] ?? [];

        // Normalize orders and exchanges separately so a reply cannot supersede a directive.
        $record = function (string $role, array $res, int $round, ?string $recipient = null, ?string $topic = null)
            use (&$messages, &$directives, $stage, $side, $turn, $opstage, $sitrep, $map, $plan): array {
            $structured = $res['structured'] ?? [];
            $message = $stage + [
                'role' => $role,
                'speaker' => LlmClient::personaName($side, $role, $turn, $sitrep['scenario_id'] ?? ''),
                'recipient' => $recipient ?? ($role === 'cinc' ? 'all' : 'cinc'),
                'kind' => $recipient !== null ? 'disagreement' : ($role === 'cinc' ? 'directive' : 'sitrep'),
                'content' => $res['content'] ?? '',
                'provider' => $res['provider'], 'model' => $res['model'], 'latency_ms' => $res['latency_ms'],
            ];
            $profile = $this->llm->commanderProfile($side, $role);
            $brief = ['commander_archetype' => $profile['archetype'], 'role' => $role, 'dispatch' => $message['content'], 'council_round' => $round];
            if ($recipient !== null) {
                $brief += ['topic' => $topic, 'challenger_role' => $recipient, 'responder_role' => $role];
                $messages[] = $message + ['structured' => $brief];
                return $brief;
            }
            $validated = self::validateDirective($this->staffOrders($structured, $side, $turn), $map, [
                'priority_hexes' => $sitrep['objective_hexes'] ?? [],
                'role' => $role,
                'side' => $side,
            ] + ($role === 'cinc' && $plan ? ['posture' => $plan['recommended_posture']] : []));

            $validated['priority'] = $role === 'cinc' ? 90 : min(89, $validated['priority']);
            $directives[$role] = [
                'side' => $side,
                'role' => $role,
                'turn' => $turn,
                'opstage' => $opstage,
                'priority' => $validated['priority'],
                'objective' => $validated['objective'],
                'target_hexes' => $validated['priority_hexes'],
                'directive' => $validated,
                'active' => true,
            ];

            $brief += $validated;
            if (is_array($structured['recommendations'] ?? null)) {
                $brief['recommendations'] = array_slice(array_values(array_filter($structured['recommendations'], 'is_string')), 0, 4);
            }
            $objection = $structured['disagreement'] ?? null;
            if (is_string($objection) && trim($objection) !== '') {
                $brief['disagreement'] = trim($objection);
            }
            $messages[] = $message + ['structured' => $brief];
            if (isset($brief['disagreement'])) {
                $messages[] = [
                    'kind' => 'disagreement', 'content' => $brief['disagreement'], 'latency_ms' => 0,
                    'recipient' => $role === 'frontline' ? 'logistics' : 'frontline',
                    'structured' => ['topic' => $role === 'air' ? 'air_support' : 'supply_vs_tempo'] + $brief,
                ] + $message;
            }
            return $brief;
        };

        $requests = [];
        $briefs = [];
        $rebuttals = [];
        $conflicts = [];
        $memoryNotes = [];
        foreach ($specialists as $role) {
            $compact = $sitrep;
            unset($compact['friendly']['units_sample']);
            if ($role !== 'frontline' && $role !== 'air') {
                $compact['spotted_enemies'] = array_slice($compact['spotted_enemies'], 0, 5);
            }
            $requests[$role] = [
                'role' => $role, 'context' => $context + compact('role'),
                'override' => $this->extractRoleOverride($aiConfigOverrides, $role),
                'messages' => $this->buildRolePrompt($side, $role, $compact, $reason, null, [], $history),
            ];
        }
        foreach ($this->llm->completeBatch($requests) as $role => $res) {
            $briefs[$role] = $record($role, $res, 1);
        }

        if ($debate) {
            $progress(['active' => true, 'round' => 2, 'label' => 'R2 Cross-Staff Rebuttals']);
        }
        // Limit debate to one response per officer.
        foreach ($briefs as $challenger => $left) {
            foreach ($briefs as $role => $right) {
                if ($role === $challenger) {
                    continue;
                }
                $vocal = $this->llm->commanderProfile($side, $challenger)['friction'] >= 60;
                $airClash = $challenger === 'frontline' && $role === 'air' && $left['air_priority'] === 'tactical'
                    && in_array($right['air_priority'], ['malta', 'interdiction'], true);
                $tempo = ($left['posture'] === 'offensive') !== ($right['posture'] === 'offensive');
                $supply = $left['supply_priority'] !== $right['supply_priority'];
                $risk = $left['risk_tolerance'] !== $right['risk_tolerance'];
                $opposed = $risk && !in_array('medium', [$left['risk_tolerance'], $right['risk_tolerance']], true);
                $explicit = isset($left['disagreement']) && $role === ($challenger === 'frontline' ? 'logistics' : 'frontline');
                if (isset($conflicts[$role]) && !$explicit && !$airClash) {
                    continue;
                }
                if ($explicit || $airClash || $tempo || $opposed || ($supply && $risk)
                    || ($vocal && ($supply || $risk || $left['posture'] !== $right['posture']))) {
                    $conflicts[$role] = [$challenger, $airClash ? 'air_support' : 'supply_vs_tempo'];
                }
            }
        }
        if ($debate && $conflicts && ($cfg['rebuttal_enabled'] ?? true)) {
            $requests = [];
            foreach ($conflicts as $role => [$challenger, $topic]) {
                $challenge = $briefs[$challenger];
                $exchange = [
                    'topic' => $topic, 'challenger_role' => $challenger, 'own_brief' => $briefs[$role],
                    'challenge_text' => $topic === 'air_support'
                        ? 'Frontline requests tactical air support. ' . $challenge['dispatch']
                        : ($challenge['disagreement'] ?? $challenge['dispatch']),
                    'challenger_brief' => $challenge,
                ];
                $requests[$role] = [
                    'role' => $role, 'context' => $context + $exchange + compact('role'),
                    'override' => $this->extractRoleOverride($aiConfigOverrides, $role),
                    'messages' => [
                        ['role' => 'system', 'content' => CommanderProfiles::promptPersonaBlock(
                            $side, $role, $this->llm->commanderProfile($side, $role), $turn
                        ) . " As $side $role, answer $challenger on $topic using only these reports. "
                            . 'Respond ONLY with valid JSON: {"dispatch": string}. Put the whole answer in dispatch as plain text, at most 80 words.'],
                        ['role' => 'user', 'content' => json_encode($exchange, JSON_INVALID_UTF8_SUBSTITUTE)],
                    ],
                ];
            }
            foreach ($this->llm->completeBatch($requests) as $role => $res) {
                $rebuttals[$role] = $record($role, $res, 2, ...$conflicts[$role]);
            }
        }

        $order = [];
        if ($hasCinc) {
            $reports = $history + ['subordinate_briefs' => $briefs, 'rebuttals' => $rebuttals] + ($plan ? ['campaign_plan' => $plan] : []);
            if ($debate) {
                $progress(['active' => true, 'round' => 3, 'label' => 'R3 C-in-C Synthesis']);
            }
            foreach (['credibility', 'sector_threats'] as $key) {
                $reports[$key] = array_values(array_filter($councilContext[$key] ?? [],
                    static fn ($row) => ($row['side'] ?? null) === $side));
            }
            $scores = array_column($reports['credibility'], 'score', 'role');
            uasort($reports['subordinate_briefs'], static fn ($a, $b) =>
                ($scores[$b['role']] ?? 50) <=> ($scores[$a['role']] ?? 50));
            $res = $this->llm->completeForRole('cinc',
                $this->buildRolePrompt($side, 'cinc', $sitrep, $reason, null, [], $reports),
                $context + ['role' => 'cinc'] + $reports, $this->extractRoleOverride($aiConfigOverrides, 'cinc'));
            $order = $record('cinc', $res, $orderRound);
            $notes = $res['structured']['memory_notes'] ?? [];
            if (is_array($notes) && $notes) {
                foreach (array_unique([reset($notes), end($notes)], SORT_REGULAR) as $note) {
                    $summary = is_array($note) ? ($note['summary'] ?? '') : $note;
                    if (!is_string($summary) || trim($summary) === '') {
                        continue;
                    }
                    $memoryNotes[] = [
                        'side' => $side, 'role' => 'cinc', 'turn' => $turn, 'opstage' => $opstage,
                        'kind' => 'aar_lesson', 'sector_hex' => $order['priority_hexes'][0] ?? null,
                        'importance' => $conflicts ? 75 : 50, 'summary' => mb_substr(trim($summary), 0, 320),
                        'tags' => [$order['posture'], $order['supply_priority'], $order['air_priority']],
                    ];
                }
            }
        }
        foreach ($messages as &$message) {
            $message['structured']['operation_name'] = $order['operation_name'] ?? "GT $turn";
        }
        unset($message);
        return compact('sitrep', 'messages', 'directives') + [
            'llm_calls' => count($briefs) + count($rebuttals) + (int) $hasCinc,
            'memory_notes' => $memoryNotes,
            'council' => $stage + [
                'reason' => $reason, 'rounds_count' => $hasCinc ? $orderRound : 1,
                'disputes_count' => count($conflicts), 'consensus_posture' => $order['posture'] ?? '',
                'summary' => $order['dispatch'] ?? '', 'transcript' => $messages,
                'latency_ms' => (int) ((hrtime(true) - $start) / 1e6),
            ],
        ];
    }

    /**
     * Handles a direct human commander message/directive to a specific staff officer.
     * Strictly uses Fog-of-War sitrep and never mutates GameState directly.
     *
     * @param array<string, mixed> $currentDirectives
     * @param array<string, mixed> $aiConfigOverrides
     * @return array{
     *   message: array<string, mixed>,
     *   directive: array<string, mixed>,
     *   recommendations: string[],
     *   sitrep: array<string, mixed>,
     *   llm_calls: int
     * }
     */
    public function respondToHumanDirective(
        GameState $state,
        DataLoader $data,
        string $side,
        string $role,
        string $humanMessage,
        array $currentDirectives = [],
        array $aiConfigOverrides = []
    ): array {
        $role = in_array($role, self::ROLES, true) ? $role : 'cinc';
        $map = $data->mapGraph();
        $sitrep = $this->buildSitrep($state, $data, $side);

        $promptMessages = $this->buildRolePrompt($side, $role, $sitrep, 'human_directive', $humanMessage, $currentDirectives);
        if ($role === 'cinc') {
            $promptMessages[0]['content'] .= ' Translate the human order faithfully into binding JSON. Use only valid map hexes. Preserve explicit targets, posture and supply instructions.';
        }
        $roleOverride = $this->extractRoleOverride($aiConfigOverrides, $role);

        $res = $this->llm->completeForRole(
            $role,
            $promptMessages,
            [
                'side' => $side,
                'role' => $role,
                'sitrep' => $sitrep,
                'human_message' => $humanMessage,
                'order_schema' => $role === 'cinc' ? self::orderSchema() : null,
            ],
            $roleOverride
        );

        $structured = is_array($res['structured'] ?? null) ? $res['structured'] : [];
        $validated = self::validateDirective($this->staffOrders($structured, $side, (int) $sitrep['turn']), $map, [
            'priority_hexes' => $sitrep['objective_hexes'] ?? [],
            'role' => $role,
            'side' => $side,
            'priority' => 95,
        ]);
        $validated['commander_archetype'] = $this->llm->commanderProfile($side, $role)['archetype'];
        $validated['human_issued'] = true;

        $recommendations = [];
        if (is_array($structured['recommendations'] ?? null)) {
            foreach ($structured['recommendations'] as $rec) {
                if (is_string($rec) && trim($rec) !== '') {
                    $recommendations[] = trim($rec);
                }
            }
        }
        if ($recommendations === []) {
            $recommendations[] = 'Execute updated ' . strtoupper($validated['posture']) . ' directive with ' . strtoupper($validated['supply_priority']) . ' supply priority.';
        }

        $directiveRecord = [
            'side' => $side,
            'role' => $role,
            'turn' => (int) $sitrep['turn'],
            'opstage' => (int) $sitrep['opstage'],
            'priority' => 95,
            'objective' => $validated['objective'],
            'target_hexes' => $validated['priority_hexes'],
            'directive' => $validated,
            'active' => true,
        ];

        $messageRecord = [
            'turn' => (int) $sitrep['turn'],
            'opstage' => (int) $sitrep['opstage'],
            'phase' => (string) $sitrep['phase'],
            'side' => $side,
            'role' => $role,
            'speaker' => LlmClient::personaName($side, $role, (int) $sitrep['turn'], (string) ($sitrep['scenario_id'] ?? '')),
            'recipient' => 'human_commander',
            'kind' => 'directive_reply',
            'content' => (string) ($res['content'] ?? $validated['objective']),
            'structured' => array_merge($validated, ['recommendations' => $recommendations]),
            'provider' => (string) ($res['provider'] ?? 'mock'),
            'model' => (string) ($res['model'] ?? 'cna-deterministic-staff-v1'),
            'latency_ms' => (int) ($res['latency_ms'] ?? 0),
        ];

        return [
            'message' => $messageRecord,
            'directive' => $directiveRecord,
            'recommendations' => $recommendations,
            'sitrep' => $sitrep,
            'llm_calls' => 1,
        ];
    }

    /**
     * Validates and normalizes an LLM-produced directive structure against strict schema bounds
     * and real MapGraph hex IDs.
     *
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $fallback
     * @return array<string, mixed>
     */
    public static function validateDirective(array $raw, MapGraph $map, array $fallback = []): array
    {
        $posture = strtolower(trim((string) ($raw['posture'] ?? ($fallback['posture'] ?? 'consolidate'))));
        if (!in_array($posture, self::VALID_POSTURES, true)) {
            $posture = 'consolidate';
        }

        $supplyPriority = strtolower(trim((string) ($raw['supply_priority'] ?? ($fallback['supply_priority'] ?? 'fuel'))));
        if (!in_array($supplyPriority, self::VALID_SUPPLY_PRIORITIES, true)) {
            $supplyPriority = 'fuel';
        }

        $airPriority = strtolower(trim((string) ($raw['air_priority'] ?? ($fallback['air_priority'] ?? 'recon'))));
        if (!in_array($airPriority, self::VALID_AIR_PRIORITIES, true)) {
            $airPriority = 'recon';
        }

        $risk = strtolower(trim((string) ($raw['risk_tolerance'] ?? ($fallback['risk_tolerance'] ?? 'medium'))));
        if (!in_array($risk, self::VALID_RISK_TOLERANCES, true)) {
            $risk = 'medium';
        }

        $hexCandidates = is_array($raw['priority_hexes'] ?? null)
            ? $raw['priority_hexes']
            : (is_array($fallback['priority_hexes'] ?? null) ? $fallback['priority_hexes'] : []);
        $validHexes = [];
        foreach ($hexCandidates as $h) {
            if (!is_string($h)) {
                continue;
            }
            $h = strtoupper(trim($h));
            if ($map->hasHex($h) && !in_array($h, $validHexes, true)) {
                $validHexes[] = $h;
            }
            if (count($validHexes) >= 12) {
                break;
            }
        }
        if ($validHexes === [] && is_array($fallback['priority_hexes'] ?? null)) {
            foreach ($fallback['priority_hexes'] as $h) {
                if (is_string($h) && $map->hasHex($h)) {
                    $validHexes[] = $h;
                }
            }
        }

        $objective = trim((string) ($raw['objective'] ?? ($fallback['objective'] ?? 'Maintain operational readiness and secure supply lines.')));
        if ($objective === '') {
            $objective = 'Maintain operational readiness and secure supply lines.';
        }
        if (strlen($objective) > 400) {
            $objective = substr($objective, 0, 397) . '...';
        }

        $priority = max(1, min(100, (int) ($raw['priority'] ?? ($fallback['priority'] ?? 60))));

        $knobs = [];
        foreach (self::DOCTRINES as $key => $allowed) {
            if (in_array($raw[$key] ?? null, $allowed, true)) {
                $knobs[$key] = $raw[$key];
            } elseif (isset($fallback[$key])) {
                $knobs[$key] = $fallback[$key];
            }
        }
        foreach (['commander_aggression', 'commander_logistics_caution', 'frontline_aggression', 'logistics_caution'] as $key) {
            if (is_numeric($raw[$key] ?? null)) {
                $knobs[$key] = max(0, min(100, (int) $raw[$key]));
            }
        }
        if (is_numeric($raw['min_attack_odds'] ?? null)) {
            $knobs['min_attack_odds'] = max(1.5, min(3.0, (float) $raw['min_attack_odds']));
        }
        $hex = is_string($raw['schwerpunkt_hex'] ?? null) ? strtoupper(trim($raw['schwerpunkt_hex'])) : '';
        $knobs['schwerpunkt_hex'] = $map->hasHex($hex) ? $hex : ($validHexes[0] ?? null);
        if (is_string($raw['operation_name'] ?? null)) {
            $knobs['operation_name'] = mb_substr(trim(preg_replace('/[[:cntrl:]{}\x60]+/', '', $raw['operation_name'])), 0, 80);
        }

        return $knobs + [
            'objective' => $objective,
            'posture' => $posture,
            'priority_hexes' => $validHexes,
            'supply_priority' => $supplyPriority,
            'air_priority' => $airPriority,
            'risk_tolerance' => $risk,
            'priority' => $priority,
        ];
    }

    /**
     * Resolves key scenario victory objective hexes for a side from canonical scenario JSON,
     * prioritizing tactical & nearest achievable victory hexes first (plus friendly high-VP city
     * garrison protection and enemy-scoring VP denial in asymmetric scenarios like The Long Retreat).
     *
     * @return string[]
     */
    public static function scenarioObjectiveHexes(
        DataLoader $data,
        string $scenarioId,
        string $side,
        ?GameState $state = null
    ): array {
        $map = $data->mapGraph();
        $enemySide = GameState::enemySide($side);
        $candidates = []; // hex => ['hex' => string, 'score' => float, 'tier' => int, 'vp' => float]

        $addCandidate = static function (string $hex, int $tier, float $vp, bool $isDenial = false) use (&$candidates, $map): void {
            $hex = strtoupper(trim($hex));
            if ($hex === '' || !$map->hasHex($hex)) {
                return;
            }
            if (!isset($candidates[$hex])) {
                $candidates[$hex] = [
                    'hex' => $hex,
                    'tier' => $tier,
                    'vp' => $vp,
                    'denial' => $isDenial,
                ];
            } else {
                // Keep strongest tactical priority (lower tier number) & highest VP weight
                if ($tier < $candidates[$hex]['tier']) {
                    $candidates[$hex]['tier'] = $tier;
                }
                if ($vp > $candidates[$hex]['vp']) {
                    $candidates[$hex]['vp'] = $vp;
                }
            }
        };

        $resolvePlaceHex = static function (string $placeId) use ($map): ?string {
            $p = $map->place($placeId);
            if ($p === null) {
                return null;
            }
            $h = (string) ($p['hex'] ?? ($p['hexes'][0] ?? ''));
            return ($h !== '' && $map->hasHex($h)) ? $h : null;
        };

        try {
            $scenario = $data->scenario($scenarioId, false);
            $vic = $scenario['victory'] ?? [];

            // 1. Level-based victories (e.g. Graziani's Offensive, Rommel's Arrival, Campaign Game)
            foreach (($vic['levels'] ?? []) as $lvl) {
                if (($lvl['side'] ?? '') !== $side) {
                    continue;
                }
                $levelName = strtolower((string) ($lvl['level'] ?? 'tactical'));
                $tier = match ($levelName) {
                    'tactical' => 1,
                    'decisive' => 2,
                    default => 3, // strategic
                };
                $tierVp = match ($tier) {
                    1 => 60.0,
                    2 => 45.0,
                    default => 30.0,
                };
                foreach (($lvl['all_of'] ?? []) as $cond) {
                    $hold = $cond['hold'] ?? [];
                    $anyHex = !empty($cond['any_hex']);
                    if (!empty($hold['place'])) {
                        $ph = $resolvePlaceHex((string) $hold['place']);
                        if ($ph !== null) {
                            $addCandidate($ph, $tier, $tierVp);
                        }
                    }
                    $condHexes = is_array($hold['hexes'] ?? null) ? $hold['hexes'] : [];
                    if ($anyHex && $condHexes !== []) {
                        // Representative hex only (e.g., Alexandria E3613) instead of burning 7 slots on Cairo/Alex
                        $addCandidate((string) $condHexes[0], $tier, $tierVp);
                    } else {
                        foreach ($condHexes as $h) {
                            if (is_string($h)) {
                                $addCandidate($h, $tier, $tierVp);
                            }
                        }
                    }
                }
            }

            // 2. Point-based victories (Campaign Game, Desert Fox, Crusader, Italian Campaign, The Long Retreat)
            $pointsRows = is_array($vic['points'] ?? null) ? $vic['points'] : [];
            $ownPositiveCount = 0;
            foreach ($pointsRows as $pt) {
                if ((float) ($pt[$side] ?? 0) > 0.0) {
                    $ownPositiveCount++;
                }
            }

            // If our side has 0 scoring rows (asymmetric table like The Long Retreat where CW=0, Axis>0),
            // target Axis-scoring VP hexes so CW actively pursues west to deny Axis points!
            $asymmetricDenial = ($ownPositiveCount === 0 && $pointsRows !== []);

            foreach ($pointsRows as $pt) {
                $ownVal = (float) ($pt[$side] ?? 0.0);
                $enemyVal = (float) ($pt[$enemySide] ?? 0.0);
                if ($ownVal <= 0.0 && !$asymmetricDenial && $enemyVal < 50.0) {
                    continue;
                }
                $effectiveVp = $ownVal > 0.0
                    ? ($ownVal + ($enemyVal * 0.25))
                    : ($asymmetricDenial ? ($enemyVal * 25.0) : ($enemyVal * 0.5));
                if ($effectiveVp <= 0.0) {
                    continue;
                }
                $tier = ($ownVal > 0.0 || $asymmetricDenial) ? 1 : 2;
                if (!empty($pt['place'])) {
                    $ph = $resolvePlaceHex((string) $pt['place']);
                    if ($ph !== null) {
                        $addCandidate($ph, $tier, $effectiveVp, $ownVal <= 0.0);
                    }
                }
                foreach (($pt['hexes'] ?? []) as $h) {
                    if (is_string($h)) {
                        $addCandidate($h, $tier, $effectiveVp, $ownVal <= 0.0);
                    }
                }
            }
        } catch (\Throwable) {
            // Fall through to theater defaults
        }

        // 3. Garrison protection for friendly high-VP cities (Tobruk / Benghazi / Mersa Matruh)
        if ($state !== null) {
            foreach (['tobruk', 'benghazi', 'bardia', 'mersa-matruh'] as $citySlug) {
                $port = $state->logistics()['ports'][$citySlug] ?? null;
                if (is_array($port) && ($port['side'] ?? '') === $side && !empty($port['hex'])) {
                    $addCandidate((string) $port['hex'], 2, 35.0);
                }
            }
        }

        if ($candidates === []) {
            $fallbackPlaces = $side === 'axis'
                ? ['sollum', 'sidi-barrani', 'mersa-matruh', 'tobruk']
                : ['sollum', 'bardia', 'tobruk', 'benghazi'];
            foreach ($fallbackPlaces as $idx => $pid) {
                $ph = $resolvePlaceHex($pid);
                if ($ph !== null) {
                    $addCandidate($ph, 1, 50.0 - ($idx * 5.0));
                }
            }
        }

        // 4. Compute reference frontline hexes for nearest-objective prioritization
        $friendlyHexes = [];
        $enemyHexes = [];
        if ($state !== null) {
            foreach ($state->units() as $u) {
                if (empty($u['hex']) || in_array((string) ($u['status'] ?? 'active'), ['eliminated', 'surrendered', 'withdrawn', 'reinforcement'], true)) {
                    continue;
                }
                if (!$state->isCombatUnit($u)) {
                    continue;
                }
                $h = (string) $u['hex'];
                if (($u['side'] ?? '') === $side) {
                    $friendlyHexes[$h] = true;
                } elseif (!empty($u['spotted_by'][$side])) {
                    $enemyHexes[$h] = true;
                }
            }
        }
        $friendlyList = array_keys($friendlyHexes);
        // Sample up to 24 evenly spaced friendly combat hexes to keep distance sorting O(1) fast on 200-unit armies
        if (count($friendlyList) > 24) {
            sort($friendlyList);
            $step = max(1, (int) floor(count($friendlyList) / 24));
            $sampled = [];
            for ($i = 0; $i < count($friendlyList); $i += $step) {
                $sampled[] = $friendlyList[$i];
            }
            $friendlyList = $sampled;
        }
        if ($friendlyList === []) {
            // Reasonable default theater anchor when $state is omitted
            $slug = strtolower(str_replace('scenario:', '', $scenarioId));
            $anchorPlace = match (true) {
                in_array($slug, ['the-last-chance', 'the-long-retreat'], true) => ($side === 'cw' ? 'mersa-matruh' : 'mersa-matruh'),
                in_array($slug, ['rommels-arrival', 'desert-fox-campaign'], true) => ($side === 'axis' ? 'benghazi' : 'tobruk'),
                $slug === 'operation-crusader' => ($side === 'cw' ? 'sidi-barrani' : 'tobruk'),
                default => ($side === 'axis' ? 'bardia' : 'sollum'),
            };
            $ah = $resolvePlaceHex($anchorPlace);
            if ($ah !== null) {
                $friendlyList = [$ah];
            }
        }

        // Score every candidate: prioritize tactical tier + nearer achievable victory hexes + high VP
        $scored = [];
        foreach ($candidates as $hex => $meta) {
            $minDist = 999;
            foreach ($friendlyList as $fh) {
                $d = $map->distance($fh, $hex);
                if ($d < $minDist) {
                    $minDist = $d;
                }
            }
            if ($minDist >= 999) {
                $minDist = 40;
            }

            // Slightly deprioritize hexes we ALREADY strongly garrison with no nearby threat so armies push forward
            $alreadyHeld = false;
            if ($state !== null) {
                $alreadyHeld = ($state->unitsInHex($hex, $side, true) !== [] || $state->hexOwner($hex) === $side)
                    && $state->enemyUnitsInHex($hex, $side) === [];
            }
            $nearEnemyThreat = false;
            foreach (array_keys($enemyHexes) as $eh) {
                if ($map->distance($eh, $hex) <= 8) {
                    $nearEnemyThreat = true;
                    break;
                }
            }

            $tierBonus = match ((int) $meta['tier']) {
                1 => 120.0,
                2 => 65.0,
                default => 20.0,
            };
            $vpBonus = min(100.0, (float) $meta['vp'] * 0.45);
            $distPenalty = $minDist * 1.4;
            // Strongly deprioritize already-owned, unthreatened rear cities so armies push after enemy VP objectives!
            $heldAdjust = ($alreadyHeld && !$nearEnemyThreat) ? -125.0 : ($alreadyHeld && $nearEnemyThreat ? 25.0 : 35.0);

            $scored[] = [
                'hex' => $hex,
                'score' => $tierBonus + $vpBonus + $heldAdjust - $distPenalty,
                'dist' => $minDist,
            ];
        }

        usort($scored, static function (array $a, array $b): int {
            if (abs($b['score'] - $a['score']) > 0.01) {
                return $b['score'] <=> $a['score'];
            }
            if ($a['dist'] !== $b['dist']) {
                return $a['dist'] <=> $b['dist'];
            }
            return strcmp($a['hex'], $b['hex']);
        });

        // Return up to 16 prioritized hexes (never dropping Sidi Barrani / Bardia / Giarabub / Benghazi / Derna!)
        return array_slice(array_column($scored, 'hex'), 0, 16);
    }

    private static function orderSchema(): array
    {
        $fields = [
            'dispatch' => ['type' => 'string'], 'operation_name' => ['type' => 'string'],
            'priority_hexes' => ['type' => 'array', 'items' => ['type' => 'string']],
            'schwerpunkt_hex' => ['type' => 'string'], 'min_attack_odds' => ['type' => 'number'],
        ];
        foreach (self::DOCTRINES + ['posture' => self::VALID_POSTURES, 'air_priority' => self::VALID_AIR_PRIORITIES,
            'supply_priority' => self::VALID_SUPPLY_PRIORITIES] as $key => $values) {
            $fields[$key] = ['type' => 'string', 'enum' => $values];
        }
        return ['type' => 'object', 'properties' => $fields, 'additionalProperties' => false, 'required' => array_keys($fields)];
    }

    // Explicit map references and instructions take precedence over inferred staff recommendations.
    public static function compileOrder(string $message, array $base, MapGraph $map, string $side): array
    {
        $text = strtolower($message);
        $places = array_column($map->places(), 'hex', 'name');
        // The gazetteer omits Sidi Rezegh. Use the Crusader approach southeast of Tobruk.
        $places['Sidi Rezegh'] ??= 'C4410';
        $places = array_change_key_case($places);
        preg_match_all('/\b(?:[a-z]\d{4}|tobruk|bardia|sollum|derna|benghazi|sidi rezegh|mersa matruh)\b/', $text, $matches);
        $hexes = [];
        foreach ($matches[0] as $token) {
            $hex = $places[$token] ?? strtoupper($token);
            if ($map->hasHex($hex)) {
                $hexes[$hex] = true;
            }
        }
        if ($hexes) {
            $base['priority_hexes'] = array_keys($hexes);
            $base['schwerpunkt_hex'] = array_key_first($hexes);
        }
        foreach ([
            'posture' => ['defensive' => 'hold|defend', 'consolidate' => 'consolidate|stockpile', 'offensive' => 'attack|push|encircle|storm'],
            'supply_priority' => ['water' => 'water|pasta', 'fuel' => 'fuel', 'stores' => 'stockpile'],
            'ration_policy' => ['water_and_pasta_first' => 'water|pasta', 'fuel_to_armour' => 'fuel', 'balanced_stockpile' => 'stockpile'],
            'air_priority' => ['malta' => 'malta', 'interdiction' => 'interdict', 'tactical' => 'cas|cap|bomb'],
            'air_doctrine' => ['cap_supremacy' => 'cap', 'close_support' => 'cas|bomb', 'interdiction' => 'interdict'],
            'assault_doctrine' => ['armored_flank' => 'flank|encircle', 'fortress_storm' => 'storm', 'attrition_barrage' => 'barrage'],
        ] as $field => $patterns) {
            foreach ($patterns as $value => $pattern) {
                if (preg_match("/\b(?:$pattern)\b/", $text)) {
                    $base[$field] = $value;
                    break;
                }
            }
        }
        $dir = self::validateDirective($base, $map) + CommanderProfiles::planningDefaults(CommanderProfiles::historicalDefaults()[$side]);
        $dir['campaign_phase'] = str_contains($text, 'stockpile') ? 'stockpile'
            : ($dir['posture'] === 'offensive' ? 'breakthrough' : 'consolidate_port');
        if ($dir['campaign_phase'] === 'stockpile') {
            $dir['min_attack_odds'] = 2.8;
        }
        return ['priority' => 100, 'human_intent' => $message, 'human_issued' => true,
            'objective' => mb_substr($message, 0, 240), 'phase_target_hex' => $dir['schwerpunkt_hex'],
            'phase_turns_remaining' => 2] + $dir + ['operation_name' => 'Commander order'];
    }

    /**
     * Merges active role directives for a side into a single operational command summary.
     *
     * @param array<int|string, array<string, mixed>> $directives
     * @return array<string, mixed>
     */
    public static function mergeDirectives(array $directives, MapGraph $map, array $defaultHexes = []): array
    {
        $sorted = array_values($directives);
        usort($sorted, static fn (array $a, array $b): int => ((int) ($b['priority'] ?? 50)) <=> ((int) ($a['priority'] ?? 50)));

        $merged = [
            'objective' => 'Advance on theater objectives and secure desert supply lines.',
            'posture' => 'consolidate',
            'priority_hexes' => $defaultHexes,
            'supply_priority' => 'fuel',
            'air_priority' => 'recon',
            'risk_tolerance' => 'medium',
            'priority' => 50,
        ];

        // A binding C-in-C order already incorporates specialist priorities.
        if ($sorted !== []) {
            $top = is_array($sorted[0]['directive'] ?? null) ? $sorted[0]['directive'] : $sorted[0];
            $merged = self::validateDirective($top, $map, $merged) + array_intersect_key($top, array_flip([
                'campaign_phase', 'phase_target_hex', 'phase_turns_remaining', 'recent_port_captures', 'sector_threats', 'human_issued',
            ]));
        }

        if (($sorted[0]['role'] ?? '') === 'cinc') {
            return $merged;
        }
        foreach ($sorted as $entry) {
            $role = (string) ($entry['role'] ?? '');
            $d = is_array($entry['directive'] ?? null) ? $entry['directive'] : $entry;
            if ($role === 'logistics' && isset($d['supply_priority']) && in_array($d['supply_priority'], self::VALID_SUPPLY_PRIORITIES, true)) {
                $merged['supply_priority'] = (string) $d['supply_priority'];
            }
            if ($role === 'air' && isset($d['air_priority']) && in_array($d['air_priority'], self::VALID_AIR_PRIORITIES, true)) {
                $merged['air_priority'] = (string) $d['air_priority'];
            }
        }

        return $merged;
    }

    // Keep tuning values local. The model may select doctrine but cannot change the sliders.
    private function staffOrders(array $raw, string $side, int $turn): array
    {
        $profiles = [];
        foreach (self::ROLES as $role) {
            $profiles[$role] = $this->llm->commanderProfile($side, $role);
        }
        $defaults = CommanderProfiles::planningDefaults($profiles);
        foreach (self::DOCTRINES as $key => $allowed) {
            if (in_array($raw[$key] ?? null, $allowed, true)) {
                $defaults[$key] = $raw[$key];
            }
        }
        if (is_string($raw['operation_name'] ?? null) && trim($raw['operation_name']) !== '') {
            $defaults['operation_name'] = $raw['operation_name'];
        }
        if (is_numeric($raw['min_attack_odds'] ?? null)) {
            $defaults['min_attack_odds'] = $raw['min_attack_odds'];
        }
        return $defaults + ['operation_name' => strtoupper($side) . " GT $turn"] + $raw;
    }

    /**
     * @param array<string, mixed> $sitrep
     * @param array<string, mixed> $currentDirectives
     * @return list<array{role: string, content: string}>
     */
    private function buildRolePrompt(
        string $side,
        string $role,
        array $sitrep,
        string $reason,
        ?string $humanMessage,
        array $currentDirectives = [],
        array $reports = []
    ): array {
        $turn = (int) ($sitrep['turn'] ?? 1);
        $scenarioId = (string) ($sitrep['scenario_id'] ?? '');
        $scenarioName = (string) ($sitrep['scenario_name'] ?? $scenarioId);
        $dateLabel = (string) ($sitrep['date_label'] ?? "GT {$turn}");
        $persona = LlmClient::personaName($side, $role, $turn, $scenarioId);
        $profile = LlmClient::scenarioProfile($scenarioId, $side, $turn);
        $sideLabel = $side === 'axis' ? 'Axis (Italian/German)' : 'Commonwealth';

        $system = "You are {$persona}, serving as the {$role} officer on the {$sideLabel} Command Staff in The Campaign for North Africa. "
            . "Current operation: {$scenarioName} ({$profile['era_label']}; {$dateLabel}, Game-Turn {$turn}). "
            . "Historical doctrine: {$profile['doctrine']} "
            . "Ground every statement strictly in the Fog-of-War sitrep below: cite actual figures and hexes from this report only. "
            . "NEVER invent hidden enemy units and NEVER introduce anachronisms from other years (e.g. do not mention 1940 Tobruk San Giorgio wreck or Mersa Matruh railhead unless they appear in the current sitrep). "
            . "Respond ONLY with valid JSON containing keys: "
            . '{"objective": string, "posture": "offensive"|"defensive"|"consolidate"|"withdraw", '
            . '"priority_hexes": string[], "supply_priority": "fuel"|"water"|"ammo"|"stores", '
            . '"air_priority": "recon"|"malta"|"tactical"|"interdiction", '
            . '"risk_tolerance": "low"|"medium"|"high", "dispatch": string, "disagreement": string|null, "recommendations": string[]}.';

        $system .= ' ' . CommanderProfiles::promptPersonaBlock($side, $role, $this->llm->commanderProfile($side, $role), $turn);
        if ($role !== 'cinc') {
            $system .= ' Never repeat the C-in-C scenario objective sentence. Report ONLY on ' . match ($role) {
                'logistics' => 'fuel %, water shortages, Italian pasta §52.6 deficits, forward dump hexes and truck/rail bottlenecks. Challenge overextension when caution is high or supply strained.',
                'frontline' => 'front-line SP ratios, weak points, Schwerpunkt assault hex, armour flanking vs fortress-storming odds and cohesion.',
                'air' => 'ready squadrons, CAP coverage, enemy bombers, Malta raids and CAS vs convoy interdiction.',
                default => 'ports, coastal shipping, harbour damage, railhead security, defensive minefields, replacement pools and production queue priorities.',
            } . ' Keep objective to one sentence, dispatch under 120 words, disagreement under 40 words and recommendations to three short sentences.';
        } else {
            $system .= ' Weight more credible officers higher in disputes and prepare fires in threatened sectors. Resolve disputes in a binding order. Also include operation_name, schwerpunkt_hex, '
                . 'assault_doctrine (attrition_barrage|armored_flank|fortress_storm), min_attack_odds (1.5 to 3.0), '
                . 'ration_policy (fuel_to_armour|water_and_pasta_first|balanced_stockpile), '
                . 'production_focus (heavy_armour|anti_tank_artillery|trucks|infantry), '
                . 'air_doctrine (balanced|cap_supremacy|close_support|interdiction). '
                . 'In memory_notes record ONLY concrete events or battlefield changes from THIS turn. '
                . 'No slogans, plans or repeated lessons. Return [] if none, otherwise at most two short strings. '
                . 'Your posture binds the whole army: offensive = attack schwerpunkt_hex now; defensive = hold ground and dig in; '
                . 'consolidate = build up supply with no major attack; withdraw = fall back. '
                . 'posture, objective and dispatch must state the same decision. '
                . 'Write the short order fields first, then objective, dispatch, disagreement, recommendations and memory_notes. '
                . 'Keep dispatch under 120 words, disagreement under 40 words and recommendations to three short sentences.';
            if (isset($reports['campaign_plan'])) {
                $system .= empty($reports['campaign_plan']['human_order'])
                    ? ' campaign_plan is the staff proposal for this Game-Turn. Follow it, or overrule it and say why. '
                        . 'Stockpiling alone never wins. supply_check_passed means most of the army has water, fuel and ammo: '
                        . 'a few short units, evaporation and small railheads are normal in the desert and are not reasons to wait. '
                        . 'When it is true and the plan recommends offensive, attack, or name a weaker target and attack that. '
                        . 'Wait only for a specific enemy threat you can name.'
                    : ' campaign_plan is a standing order from the human commander. Use its posture and target and explain how to carry it out.';
            }
        }
        $userPayload = $reports + [
            'reason' => $reason,
            'sitrep' => $sitrep,
        ];
        if ($currentDirectives !== []) {
            $userPayload['current_directives'] = $currentDirectives;
        }
        if ($humanMessage !== null && $humanMessage !== '') {
            $userPayload['human_commander_message'] = $humanMessage;
        }

        return [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => (string) json_encode($userPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)],
        ];
    }

    /**
     * @param array<string, mixed> $aiConfigOverrides
     * @return array<string, mixed>
     */
    private function extractRoleOverride(array $aiConfigOverrides, string $role): array
    {
        $out = [];
        foreach (['mode', 'base_url', 'model', 'api_key', 'timeout_seconds', 'max_tokens', 'temperature'] as $k) {
            if (isset($aiConfigOverrides[$k]) && $aiConfigOverrides[$k] !== '') {
                $out[$k] = $aiConfigOverrides[$k];
            }
        }
        if (isset($aiConfigOverrides['roles'][$role]) && is_array($aiConfigOverrides['roles'][$role])) {
            foreach ($aiConfigOverrides['roles'][$role] as $k => $v) {
                if ($v !== '' && $v !== null) {
                    $out[$k] = $v;
                }
            }
        }
        return $out;
    }
}
