<?php

declare(strict_types=1);

namespace CNA\Engine;

use CNA\Data\DataLoader;

/**
 * Single authoritative command boundary for the entire CNA engine.
 *
 * Validates phase legality, active-side ownership, and rule constraints before routing
 * to MovementEngine, CombatEngine, OrganizationEngine, EngineeringEngine, LogisticsEngine,
 * AirEngine, and TurnDriver.
 */
final class CommandDispatcher
{
    public const FLEET_ROLES = ['rear', 'logistics', 'cinc'];

    /** @var array<string, string[]> Allowed SequenceOfPlay phases per command type. */
    private const array PHASE_MAP = [
        'declare_initiative'   => [SequenceOfPlay::OP_INITIATIVE],
        'move_unit'            => [SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND],
        'designate_reserve'    => [SequenceOfPlay::OP_RESERVE_DESIGNATION],
        'release_reserve'      => [SequenceOfPlay::OP_RESERVE_DESIGNATION, SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND],
        'resupply_unit'        => [SequenceOfPlay::OP_ORGANISATION, SequenceOfPlay::OP_TRUCK_CONVOY, SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND],
        'attack_barrage'       => [SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND],
        'attack_anti_armor'    => [SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND],
        'attack_close_assault' => [SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND],
        'patrol'               => [SequenceOfPlay::OP_PATROL],
        'build_engineering'    => [SequenceOfPlay::OP_ORGANISATION, SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND],
        'demolish'             => [SequenceOfPlay::OP_ORGANISATION, SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND, SequenceOfPlay::OP_TRUCK_CONVOY],
        'create_dump'          => [SequenceOfPlay::OP_ORGANISATION, SequenceOfPlay::OP_TRUCK_CONVOY, SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND],
        'create_convoy'        => [SequenceOfPlay::OP_ORGANISATION, SequenceOfPlay::OP_TRUCK_CONVOY],
        'convoy_load'          => [SequenceOfPlay::OP_ORGANISATION, SequenceOfPlay::OP_TRUCK_CONVOY],
        'convoy_move'          => [SequenceOfPlay::OP_TRUCK_CONVOY],
        'convoy_unload'        => [SequenceOfPlay::OP_ORGANISATION, SequenceOfPlay::OP_TRUCK_CONVOY],
        'convoy_transfer'      => [SequenceOfPlay::OP_ORGANISATION, SequenceOfPlay::OP_TRUCK_CONVOY],
        'rail_transport'       => [SequenceOfPlay::OP_RAIL_AND_PIPELINE],
        'plan_production'      => [SequenceOfPlay::GT_STORES_AND_PRODUCTION, SequenceOfPlay::OP_ORGANISATION],
        'assign_air_mission'   => [SequenceOfPlay::OP_AIR_ALLOCATION, SequenceOfPlay::GT_NAVAL_CONVOY_PLANNING],
        'execute_air_missions' => [SequenceOfPlay::OP_AIR_ALLOCATION, SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND, SequenceOfPlay::GT_NAVAL_CONVOY_PLANNING],
        'cw_fleet_action'      => [SequenceOfPlay::OP_CW_FLEET, SequenceOfPlay::OP_TRUCK_CONVOY],
        'siphon_fuel'          => [SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND, SequenceOfPlay::OP_ORGANISATION],
        'draw_water'           => [SequenceOfPlay::OP_ORGANISATION, SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND, SequenceOfPlay::OP_WATER_AND_STORES],
        'poison_well'          => [SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND],
        'sweeten_well'         => [SequenceOfPlay::OP_ORGANISATION, SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST, SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND],
        'coastal_ship_move'    => [SequenceOfPlay::OP_TRUCK_CONVOY],
        'malta_raid'           => [SequenceOfPlay::GT_NAVAL_CONVOY_PLANNING, SequenceOfPlay::OP_AIR_ALLOCATION],
        'reorganise'           => [SequenceOfPlay::OP_ORGANISATION],
        'set_directive'        => [], // Allowed in any phase
        'end_phase'            => [], // Allowed in any phase
    ];

    private MovementEngine $movement;
    private CombatEngine $combat;
    private LogisticsEngine $logistics;
    private AirEngine $air;
    private TurnDriver $turnDriver;

    public function __construct(
        ?MovementEngine $movement = null,
        ?CombatEngine $combat = null,
        ?LogisticsEngine $logistics = null,
        ?AirEngine $air = null,
        ?TurnDriver $turnDriver = null
    ) {
        $this->movement = $movement ?? new MovementEngine();
        $this->combat = $combat ?? new CombatEngine();
        $this->logistics = $logistics ?? new LogisticsEngine();
        $this->air = $air ?? new AirEngine();
        $this->turnDriver = $turnDriver ?? new TurnDriver($this->logistics, $this->air);
    }

    /**
     * Returns allowed phases for a command type (empty array for 'end_phase' means any phase).
     *
     * @return string[]
     */
    public static function legalPhasesForCommand(string $type): array
    {
        return self::PHASE_MAP[$type] ?? [];
    }

    public static function isCommandAllowedInPhase(string $type, string $phase): bool
    {
        if (!array_key_exists($type, self::PHASE_MAP)) {
            return false;
        }
        if ($type === 'end_phase' || $type === 'set_directive') {
            return true;
        }
        return in_array($phase, self::PHASE_MAP[$type], true);
    }

    /**
     * Lists all command types legal in a given phase.
     *
     * @return string[]
     */
    public static function legalCommandsForPhase(string $phase): array
    {
        $out = [];
        foreach (self::PHASE_MAP as $cmd => $phases) {
            if ($cmd === 'end_phase' || $cmd === 'set_directive' || in_array($phase, $phases, true)) {
                $out[] = $cmd;
            }
        }
        return $out;
    }

    /**
     * Authoritative single command dispatcher.
     *
     * @param array<string, mixed> $command Must contain 'type' and command-specific parameters
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    public function dispatch(GameState $state, DataLoader $data, array $command): array
    {
        $type = (string) ($command['type'] ?? '');
        if ($type === '' || !array_key_exists($type, self::PHASE_MAP)) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown command type: '{$type}'."];
        }

        // Reject commands once scenario has concluded (except inspecting or end_phase no-op)
        $victory = $state->victory();
        if (($victory['status'] ?? 'ongoing') !== 'ongoing' && $type !== 'end_phase') {
            return ['ok' => false, 'events' => [], 'error' => "Game has already ended ({$victory['status']}: {$victory['level']})."];
        }

        $phase = $state->phase();
        if (!self::isCommandAllowedInPhase($type, $phase)) {
            $allowed = implode(', ', self::PHASE_MAP[$type]);
            return [
                'ok' => false,
                'events' => [],
                'error' => "Command '{$type}' is illegal during phase '{$phase}' (allowed in: {$allowed}).",
            ];
        }

        // Strict active-side gating on movement/combat phases & CW fleet
        $reqSide = isset($command['side']) ? (string) $command['side'] : null;
        $activeSide = $state->activeSide();
        if ($type !== 'end_phase' && $activeSide !== null && $reqSide !== null && $reqSide !== $activeSide) {
            return [
                'ok' => false,
                'events' => [],
                'error' => "Side '{$reqSide}' cannot issue '{$type}' while active side is '{$activeSide}'.",
            ];
        }

        $map = $data->mapGraph();

        return match ($type) {
            'declare_initiative' => $this->handleDeclareInitiative($state, $data, $command),
            'move_unit' => $this->handleMoveUnit($state, $data, $map, $command),
            'designate_reserve' => $this->handleDesignateReserve($state, $command),
            'release_reserve' => $this->handleReleaseReserve($state, $command),
            'resupply_unit' => $this->handleResupplyUnit($state, $data, $map, $command),
            'attack_barrage' => $this->handleBarrage($state, $data, $map, $command),
            'attack_anti_armor' => $this->handleAntiArmor($state, $data, $map, $command),
            'attack_close_assault' => $this->handleCloseAssault($state, $data, $map, $command),
            'patrol' => $this->handlePatrol($state, $data, $map, $command),
            'build_engineering' => $this->handleBuildEngineering($state, $data, $map, $command),
            'demolish' => $this->handleDemolish($state, $data, $map, $command),
            'create_dump' => $this->handleCreateDump($state, $data, $map, $command),
            'create_convoy' => $this->handleCreateConvoy($state, $map, $command),
            'convoy_load' => $this->handleConvoyLoad($state, $data, $command),
            'convoy_move' => $this->handleConvoyMove($state, $data, $map, $command),
            'convoy_unload' => $this->handleConvoyUnload($state, $data, $map, $command),
            'convoy_transfer' => $this->handleConvoyTransfer($state, $data, $map, $command),
            'rail_transport' => $this->handleRailTransport($state, $data, $map, $command),
            'plan_production' => $this->handlePlanProduction($state, $data, $command),
            'assign_air_mission' => $this->handleAssignAirMission($state, $data, $map, $command),
            'execute_air_missions' => $this->handleExecuteAirMissions($state, $data, $map, $command),
            'cw_fleet_action' => $this->handleCwFleetAction($state, $data, $map, $command),
            'siphon_fuel' => $this->handleSiphonFuel($state, $data, $command),
            'draw_water' => $this->handleDrawWater($state, $data, $map, $command),
            'poison_well' => $this->handlePoisonWell($state, $data, $map, $command),
            'sweeten_well' => $this->handleSweetenWell($state, $data, $command),
            'coastal_ship_move' => $this->handleCoastalShipMove($state, $data, $map, $command),
            'malta_raid' => $this->handleMaltaRaid($state, $data, $command),
            'reorganise' => $this->handleReorganise($state, $data, $map, $command),
            'set_directive' => $this->handleSetDirective($state, $command),
            'end_phase' => $this->handleEndPhase($state, $data, $command),
        };
    }

    // =========================================================================
    // COMMAND HANDLERS
    // =========================================================================

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleDeclareInitiative(GameState $state, DataLoader $data, array $cmd): array
    {
        $preferred = isset($cmd['first_side']) ? (string) $cmd['first_side'] : null;
        if ($preferred !== null && !in_array($preferred, ['axis', 'cw'], true)) {
            return ['ok' => false, 'events' => [], 'error' => "Invalid first_side: '{$preferred}'."];
        }
        $declaringSide = isset($cmd['side']) && in_array((string) $cmd['side'], ['axis', 'cw'], true)
            ? (string) $cmd['side']
            : null;

        // Ensure initiative is rolled once for this OpStage first (idempotent if already rolled)
        $initEvents = [];
        $stageTag = $state->turn() . ':' . $state->opstage();
        $init = $state->initiative();
        if (($init['stage_tag'] ?? '') !== $stageTag || empty($init['winner'])) {
            $initEvents = $this->turnDriver->resolveInitiative($state, $data, null, null);
            $init = $state->initiative();
        }

        $winner = is_string($init['winner'] ?? null) ? (string) $init['winner'] : null;
        if ($declaringSide !== null && $winner !== null && $declaringSide !== $winner) {
            return [
                'ok' => false,
                'events' => $initEvents,
                'error' => "Only the initiative winner ({$winner}) may choose the first mover (§7.1).",
            ];
        }

        $choiceEvents = ($preferred !== null)
            ? $this->turnDriver->resolveInitiative($state, $data, $preferred, $winner)
            : [];

        return ['ok' => true, 'events' => array_merge($initEvents, $choiceEvents), 'error' => null];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleMoveUnit(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $unitId = (string) ($cmd['unit_id'] ?? '');
        $path = (array) ($cmd['path'] ?? (isset($cmd['to_hex']) ? [(string) $cmd['to_hex']] : []));
        $unit = $state->unit($unitId);
        if ($unit === null) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown unit: {$unitId}"];
        }
        if ($state->activeSide() !== null && ($unit['side'] ?? '') !== $state->activeSide()) {
            return ['ok' => false, 'events' => [], 'error' => "Unit {$unitId} does not belong to active side {$state->activeSide()}."];
        }
        // §52.51: Dehydrated vehicle/gun cannot move!
        if (!empty($unit['dehydrated']) && (in_array((string) ($unit['unit_class'] ?? ''), ['armor', 'gun', 'truck'], true) || !empty($unit['motorized']))) {
            return ['ok' => false, 'events' => [], 'error' => "Unit {$unitId} is dehydrated and cannot move (§52.51)."];
        }

        $res = $this->movement->moveUnit($state, $map, $data, $unitId, $path, (array) ($cmd['options'] ?? []));
        if (empty($res['ok'])) {
            return ['ok' => false, 'events' => $res['events'] ?? [], 'error' => (string) ($res['error'] ?? 'Illegal move.')];
        }

        $events = $res['events'] ?? [];
        // Full logistics fuel draw (§49.13) & salt marsh check (§53.31)
        if (!empty($state->rulesOptions()['full_logistics']) && ($res['cp_spent'] ?? 0.0) > 0.0) {
            $fuelRes = $this->logistics->consumeFuelForMove($state, $data, $unitId, (float) $res['cp_spent']);
            if (!empty($fuelRes['events'])) {
                $events = array_merge($events, $fuelRes['events']);
            }
        }
        $marshEvents = $this->logistics->enforceSaltMarshAbandonment($state, $map, $unitId, false);
        $events = array_merge($events, $marshEvents);

        return ['ok' => true, 'events' => $events, 'error' => null];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleDesignateReserve(GameState $state, array $cmd): array
    {
        $unitId = (string) ($cmd['unit_id'] ?? '');
        $unit = $state->unit($unitId);
        if ($unit === null) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown unit: {$unitId}"];
        }
        if (isset($cmd['side']) && ($unit['side'] ?? '') !== $cmd['side']) {
            return ['ok' => false, 'events' => [], 'error' => "Unit {$unitId} does not belong to side {$cmd['side']}."];
        }
        $res = $this->movement->designateReserve($state, $unitId);
        return [
            'ok' => (bool) ($res['ok'] ?? false),
            'events' => $res['events'] ?? [],
            'error' => $res['error'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleReleaseReserve(GameState $state, array $cmd): array
    {
        $unitId = (string) ($cmd['unit_id'] ?? '');
        $unit = $state->unit($unitId);
        if ($unit === null) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown unit: {$unitId}"];
        }
        if (isset($cmd['side']) && ($unit['side'] ?? '') !== $cmd['side']) {
            return ['ok' => false, 'events' => [], 'error' => "Unit {$unitId} does not belong to side {$cmd['side']}."];
        }
        if ($state->activeSide() !== null && ($unit['side'] ?? '') !== $state->activeSide()) {
            return ['ok' => false, 'events' => [], 'error' => "Unit {$unitId} does not belong to active side {$state->activeSide()}."];
        }
        $res = $this->movement->releaseFromReserve($state, $unitId);
        return [
            'ok' => (bool) ($res['ok'] ?? false),
            'events' => $res['events'] ?? [],
            'error' => $res['error'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleResupplyUnit(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $unitId = (string) ($cmd['unit_id'] ?? '');
        $unit = $state->unit($unitId);
        if ($unit === null) {
            return ['ok' => false, 'events' => [], 'error' => "Unknown unit: {$unitId}"];
        }
        if (isset($cmd['side']) && ($unit['side'] ?? '') !== $cmd['side']) {
            return ['ok' => false, 'events' => [], 'error' => "Unit {$unitId} does not belong to side {$cmd['side']}."];
        }
        if ($state->activeSide() !== null && ($unit['side'] ?? '') !== $state->activeSide()) {
            return ['ok' => false, 'events' => [], 'error' => "Unit {$unitId} does not belong to active side {$state->activeSide()}."];
        }
        $res = $this->logistics->resupplyUnitFromDumps($state, $data, $map, $unitId);
        return [
            'ok' => (bool) ($res['ok'] ?? false),
            'events' => $res['events'] ?? [],
            'error' => $res['error'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleBarrage(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $firers = (array) ($cmd['unit_ids'] ?? (isset($cmd['unit_id']) ? [(string) $cmd['unit_id']] : []));
        $targetHex = (string) ($cmd['target_hex'] ?? '');
        $targetUnitId = isset($cmd['target_unit_id']) ? (string) $cmd['target_unit_id'] : null;

        if ($firers === [] || $targetHex === '') {
            return ['ok' => false, 'events' => [], 'error' => 'Barrage requires unit_ids and target_hex.'];
        }
        foreach ($firers as $fid) {
            $u = $state->unit((string) $fid);
            if ($u === null) {
                return ['ok' => false, 'events' => [], 'error' => "Unknown firing unit: {$fid}"];
            }
            if ($state->activeSide() !== null && ($u['side'] ?? '') !== $state->activeSide()) {
                return ['ok' => false, 'events' => [], 'error' => "Unit {$fid} cannot fire during {$state->activeSide()}'s phase."];
            }
        }

        $res = $this->combat->resolveBarrage($state, $map, $data, $firers, $targetHex, $targetUnitId, (array) ($cmd['options'] ?? []));
        return [
            'ok' => (bool) ($res['ok'] ?? false),
            'events' => $res['events'] ?? [],
            'error' => $res['error'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleAntiArmor(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $attackers = (array) ($cmd['unit_ids'] ?? (isset($cmd['unit_id']) ? [(string) $cmd['unit_id']] : []));
        $targetHex = (string) ($cmd['target_hex'] ?? '');
        $defenders = (array) ($cmd['defender_ids'] ?? []);
        if ($attackers === [] || $targetHex === '') {
            return ['ok' => false, 'events' => [], 'error' => 'Anti-armor fire requires unit_ids and target_hex.'];
        }
        foreach ($attackers as $aid) {
            $u = $state->unit((string) $aid);
            if ($u === null) {
                return ['ok' => false, 'events' => [], 'error' => "Unknown unit: {$aid}"];
            }
            if ($state->activeSide() !== null && ($u['side'] ?? '') !== $state->activeSide()) {
                return ['ok' => false, 'events' => [], 'error' => "Unit {$aid} cannot fire during {$state->activeSide()}'s phase."];
            }
        }

        $res = $this->combat->resolveAntiArmour($state, $map, $data, $attackers, $targetHex, $defenders, (array) ($cmd['options'] ?? []));
        return [
            'ok' => (bool) ($res['ok'] ?? false),
            'events' => $res['events'] ?? [],
            'error' => $res['error'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleCloseAssault(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $attackers = (array) ($cmd['unit_ids'] ?? (isset($cmd['unit_id']) ? [(string) $cmd['unit_id']] : []));
        $targetHex = (string) ($cmd['target_hex'] ?? '');
        if ($attackers === [] || $targetHex === '') {
            return ['ok' => false, 'events' => [], 'error' => 'Close assault requires unit_ids and target_hex.'];
        }
        foreach ($attackers as $aid) {
            $u = $state->unit((string) $aid);
            if ($u === null) {
                return ['ok' => false, 'events' => [], 'error' => "Unknown unit: {$aid}"];
            }
            if ($state->activeSide() !== null && ($u['side'] ?? '') !== $state->activeSide()) {
                return ['ok' => false, 'events' => [], 'error' => "Unit {$aid} cannot assault during {$state->activeSide()}'s phase."];
            }
            // §52.51-52.52: Dehydrated units may NOT make offensive close assaults!
            if (!empty($u['dehydrated'])) {
                return ['ok' => false, 'events' => [], 'error' => "Unit {$aid} is dehydrated and cannot make an offensive close assault (§52.51/52.52)."];
            }
        }

        $res = $this->combat->resolveCloseAssault($state, $map, $data, $attackers, $targetHex, (array) ($cmd['options'] ?? []));
        return [
            'ok' => (bool) ($res['ok'] ?? false),
            'events' => $res['events'] ?? [],
            'error' => $res['error'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handlePatrol(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $specs = (array) ($cmd['patrol_specs'] ?? []);
        if ($specs === [] && isset($cmd['unit_id'])) {
            $specs = [['unit_id' => (string) $cmd['unit_id'], 'points' => (int) ($cmd['points'] ?? 1)]];
        }
        $targetHex = (string) ($cmd['target_hex'] ?? '');
        if ($specs === [] || $targetHex === '') {
            return ['ok' => false, 'events' => [], 'error' => 'Patrol requires patrol_specs (or unit_id) and target_hex.'];
        }

        $res = $this->combat->resolvePatrol($state, $map, $data, $specs, $targetHex, (array) ($cmd['options'] ?? []));
        return [
            'ok' => (bool) ($res['ok'] ?? false),
            'events' => $res['events'] ?? [],
            'error' => $res['error'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleBuildEngineering(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $unitId = (string) ($cmd['unit_id'] ?? '');
        $item = (string) ($cmd['item'] ?? $cmd['kind'] ?? 'fortification');
        if (isset($cmd['item']) && class_exists(EngineeringEngine::class)) {
            $eng = new EngineeringEngine();
            $res = $eng->startConstruction($state, $map, $data, $unitId, $item, (array) ($cmd['options'] ?? []));
            return [
                'ok' => (bool) ($res['ok'] ?? false),
                'events' => $res['events'] ?? [],
                'error' => $res['error'] ?? null,
            ];
        }

        $kind = strtolower($item);
        $hex = (string) ($cmd['hex'] ?? '');
        $unit = $state->unit($unitId);
        if ($unit === null || ($unit['hex'] ?? '') !== $hex) {
            return ['ok' => false, 'events' => [], 'error' => 'Engineer unit must occupy the construction hex.'];
        }

        $arr = LogisticsEngine::readState($state);
        $side = (string) ($unit['side'] ?? 'cw');
        if ($kind === 'pipeline') {
            $arr['logistics']['pipeline']['hexes'][] = $hex;
            $arr['logistics']['pipeline']['end_hex'] = $hex;
            $summary = "Engineer {$unitId} extended water pipeline to {$hex} (10 stores, §52.24).";
        } elseif ($kind === 'clear_harbour') {
            $portId = (string) ($cmd['port_id'] ?? '');
            if (!isset($arr['logistics']['ports'][$portId])) {
                return ['ok' => false, 'events' => [], 'error' => "Unknown port: {$portId}"];
            }
            $port = &$arr['logistics']['ports'][$portId];
            if ((int) ($port['blockship_penalty'] ?? 0) > 0) {
                $port['blockship_penalty']--;
                $port['efficiency'] = min((int) $port['max_level'], (int) $port['efficiency'] + 1);
            }
            unset($port);
            $summary = "Engineer {$unitId} cleared 1 blocked harbour level at {$portId} (§55.26/R-082).";
        } elseif ($kind === 'airfield' || $kind === 'landing_strip') {
            $facId = 'built:' . $kind . ':' . $hex;
            $arr['air']['facilities'][$facId] = [
                'id' => $facId,
                'name' => ucfirst($kind) . ' ' . $hex,
                'side' => $side,
                'hex' => $hex,
                'area' => 'on_map',
                'kind' => $kind,
                'max_capacity' => ($kind === 'airfield') ? 6 : 1,
                'damage' => 0,
                'sgsus' => 0,
            ];
            $summary = "Engineer {$unitId} constructed {$kind} at {$hex} (§36).";
        } else {
            $cur = (int) ($arr['markers']['fortifications'][$hex]['level'] ?? 0);
            $arr['markers']['fortifications'][$hex] = ['side' => $side, 'level' => min(3, $cur + 1)];
            $summary = "Engineer {$unitId} raised fortification at {$hex} to level " . min(3, $cur + 1) . ' (§24).';
        }

        $events = [LogisticsEngine::makeEvent($arr, 'logistics', $unitId, '24.0', $summary, 'build_engineering')];
        LogisticsEngine::writeState($state, $arr);
        return ['ok' => true, 'events' => $events, 'error' => null];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleDemolish(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        if (isset($cmd['dump_id'])) {
            $res = $this->logistics->demolishDump(
                $state,
                $data,
                $map,
                (string) ($cmd['unit_id'] ?? ''),
                (string) $cmd['dump_id'],
                (int) ($cmd['extra_thirds'] ?? 0),
                !empty($cmd['just_captured'])
            );
            return ['ok' => $res['ok'], 'events' => $res['events'], 'error' => $res['error']];
        }

        if (isset($cmd['item']) && class_exists(EngineeringEngine::class)) {
            $eng = new EngineeringEngine();
            $res = $eng->demolishFacility(
                $state,
                $map,
                $data,
                (string) ($cmd['unit_id'] ?? ''),
                (string) $cmd['item'],
                (string) ($cmd['hex'] ?? '')
            );
            return [
                'ok' => (bool) ($res['ok'] ?? false),
                'events' => $res['events'] ?? [],
                'error' => $res['error'] ?? null,
            ];
        }

        return ['ok' => false, 'events' => [], 'error' => 'Demolition requires dump_id or item+hex target.'];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleCreateDump(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $res = $this->logistics->createDump(
            $state,
            $data,
            $map,
            (string) ($cmd['unit_id'] ?? ''),
            (string) ($cmd['hex'] ?? ''),
            !empty($cmd['dummy'])
        );
        return ['ok' => $res['ok'], 'events' => $res['events'], 'error' => $res['error']];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleConvoyLoad(GameState $state, DataLoader $data, array $cmd): array
    {
        $freeOrg = ($state->phase() === SequenceOfPlay::OP_ORGANISATION);
        return $this->logistics->loadConvoy(
            $state,
            $data,
            (string) ($cmd['convoy_id'] ?? ''),
            (string) ($cmd['dump_id'] ?? ''),
            (array) ($cmd['cargo'] ?? []),
            $freeOrg
        );
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleConvoyMove(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        return $this->logistics->moveConvoy(
            $state,
            $data,
            $map,
            (string) ($cmd['convoy_id'] ?? ''),
            (array) ($cmd['path'] ?? [])
        );
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleConvoyUnload(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $freeOrg = ($state->phase() === SequenceOfPlay::OP_ORGANISATION);
        return $this->logistics->unloadConvoy(
            $state,
            $data,
            $map,
            (string) ($cmd['convoy_id'] ?? ''),
            isset($cmd['dump_id']) ? (string) $cmd['dump_id'] : null,
            (array) ($cmd['cargo'] ?? []),
            $freeOrg
        );
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleRailTransport(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        // CW already checks the full path in runRailTransport. Axis also needs a connected map route.
        if (($cmd['side'] ?? 'cw') === 'axis' && !$this->logistics->isRailLineIntact(
            $state, $map, (string) ($cmd['from_hex'] ?? ''), (string) ($cmd['to_hex'] ?? ''), 'axis'
        )) {
            return ['ok' => false, 'events' => [], 'error' => 'Rail line is disconnected, damaged or enemy-occupied.'];
        }
        return $this->logistics->runRailTransport(
            $state,
            $data,
            $map,
            (string) ($cmd['side'] ?? 'cw'),
            (string) ($cmd['from_hex'] ?? ''),
            (string) ($cmd['to_hex'] ?? ''),
            isset($cmd['supply_type']) ? (string) $cmd['supply_type'] : null,
            (float) ($cmd['points'] ?? 0.0),
            (array) ($cmd['unit_ids'] ?? ($cmd['unit_id'] ?? []))
        );
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handlePlanProduction(GameState $state, DataLoader $data, array $cmd): array
    {
        return $this->logistics->planStrategicProduction(
            $state,
            $data,
            (string) ($cmd['side'] ?? 'cw'),
            (array) ($cmd['orders'] ?? [])
        );
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleAssignAirMission(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        return $this->air->assignAirMission($state, $data, $map, $cmd);
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleExecuteAirMissions(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $kindFilter = isset($cmd['kind']) ? (string) $cmd['kind'] : null;
        $events = $this->air->executeAirMissions($state, $data, $map, $kindFilter);
        return ['ok' => true, 'events' => $events, 'error' => null];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleCwFleetAction(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        // Sea troop transport happens in Truck Convoy phase (§30.51); bombardment/repair in CW Fleet phase
        $mode = strtolower((string) ($cmd['mode'] ?? $cmd['subaction'] ?? 'bombard'));
        if ($mode === 'transport' && $state->phase() !== SequenceOfPlay::OP_TRUCK_CONVOY && $state->phase() !== SequenceOfPlay::OP_CW_FLEET) {
            return ['ok' => false, 'events' => [], 'error' => 'Naval troop transport must occur in Truck Convoy or CW Fleet phase (§30.51).'];
        }
        if (($cmd['side'] ?? 'cw') !== 'cw') {
            return ['ok' => false, 'events' => [], 'error' => 'Only CW may order fleet actions.'];
        }
        if ($mode === 'transport') {
            $ids = (array) ($cmd['unit_ids'] ?? ($cmd['unit_id'] ?? []));
            $port = $state->logistics()['ports'][$cmd['from_port'] ?? 'alexandria-west'] ?? null;
            $present = $state->unitsInHex((string) ($port['hex'] ?? ''), 'cw');
            if (!$ids) {
                return ['ok' => false, 'events' => [], 'error' => 'Sea transport requires a unit.'];
            }
            foreach ($ids as $id) {
                if (!is_string($id) || ($present[$id]['strength_points'] ?? 0) <= 0) {
                    return ['ok' => false, 'events' => [], 'error' => 'Every unit must be a live CW unit in the embarkation port hex.'];
                }
            }
            $cmd['unit_ids'] = $ids;
        }
        return $this->air->executeCwFleetAction($state, $data, $map, $cmd);
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleSiphonFuel(GameState $state, DataLoader $data, array $cmd): array
    {
        $res = $this->logistics->siphonFuel(
            $state,
            $data,
            (string) ($cmd['donor_unit_id'] ?? ''),
            (string) ($cmd['receiver_unit_id'] ?? ''),
            (float) ($cmd['amount'] ?? 0.0)
        );
        return ['ok' => $res['ok'], 'events' => $res['events'], 'error' => $res['error']];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleDrawWater(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $res = $this->logistics->drawWaterFromWell($state, $data, $map, (string) ($cmd['unit_id'] ?? ''), (string) ($cmd['hex'] ?? ''));
        return ['ok' => $res['ok'], 'events' => $res['events'], 'error' => $res['error']];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handlePoisonWell(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $res = $this->logistics->poisonWell($state, $data, $map, (string) ($cmd['unit_id'] ?? ''), (string) ($cmd['hex'] ?? ''));
        return ['ok' => $res['ok'], 'events' => $res['events'], 'error' => $res['error']];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleSweetenWell(GameState $state, DataLoader $data, array $cmd): array
    {
        $res = $this->logistics->sweetenWell($state, $data, (string) ($cmd['unit_id'] ?? ''), (string) ($cmd['hex'] ?? ''));
        return ['ok' => $res['ok'], 'events' => $res['events'], 'error' => $res['error']];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleCoastalShipMove(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        return $this->logistics->moveAxisCoastalShip(
            $state,
            $data,
            $map,
            (string) ($cmd['ship_id'] ?? 'ship:axis:a'),
            (string) ($cmd['from_port'] ?? ''),
            (string) ($cmd['to_port'] ?? ''),
            (string) ($cmd['supply_type'] ?? 'fuel'),
            (float) ($cmd['points'] ?? 0.0)
        );
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleMaltaRaid(GameState $state, DataLoader $data, array $cmd): array
    {
        $res = $this->air->resolveMaltaRaids($state, $data, (int) ($cmd['commitment_level'] ?? 1));
        return ['ok' => $res['ok'], 'events' => $res['events'], 'error' => $res['error']];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleReorganise(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        if (class_exists(OrganizationEngine::class)) {
            $org = new OrganizationEngine();
            $sub = strtolower((string) ($cmd['subaction'] ?? 'rest'));
            if ($sub === 'attach') {
                $res = $org->attachUnit($state, $data, (string) ($cmd['unit_id'] ?? ''), (string) ($cmd['parent_id'] ?? ''));
            } elseif ($sub === 'detach') {
                $res = $org->detachUnit($state, (string) ($cmd['unit_id'] ?? ''));
            } elseif ($sub === 'absorb_replacements') {
                $poolKey = (string) ($cmd['pool_key'] ?? ($cmd['weapon'] ?? 'infantry'));
                if ($poolKey === '') {
                    $poolKey = 'infantry';
                }
                $res = $org->absorbReplacements($state, $data, (string) ($cmd['unit_id'] ?? ''), max(1, (int) ($cmd['points'] ?? 1)), $poolKey);
            } else {
                $res = $org->processRestRecovery($state);
            }
            return [
                'ok' => (bool) ($res['ok'] ?? true),
                'events' => $res['events'] ?? [],
                'error' => $res['error'] ?? null,
            ];
        }
        return ['ok' => true, 'events' => [], 'error' => null];
    }

    private function handleCreateConvoy(GameState $state, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $side = in_array((string) ($cmd['side'] ?? ''), ['axis', 'cw'], true)
            ? (string) $cmd['side']
            : ($state->humanSide() ?? 'cw');
        $hex = (string) ($cmd['hex'] ?? '');
        if (!$map->hasHex($hex)) {
            return ['ok' => false, 'events' => [], 'error' => "Invalid hex for new convoy: '{$hex}'."];
        }
        $light = max(0, (int) ($cmd['light'] ?? ($cmd['trucks']['light'] ?? 0)));
        $medium = max(0, (int) ($cmd['medium'] ?? ($cmd['trucks']['medium'] ?? 10)));
        $heavy = max(0, (int) ($cmd['heavy'] ?? ($cmd['trucks']['heavy'] ?? 0)));
        if (($light + $medium + $heavy) <= 0) {
            return ['ok' => false, 'events' => [], 'error' => 'Convoy must include at least 1 truck (light, medium, or heavy).'];
        }
        $arr = LogisticsEngine::readState($state);
        $idx = count($arr['logistics']['convoys'] ?? []) + 1;
        $convoyId = "convoy:{$side}:{$idx}";
        while (isset($arr['logistics']['convoys'][$convoyId])) {
            $idx++;
            $convoyId = "convoy:{$side}:{$idx}";
        }
        $nation = (string) ($cmd['nation'] ?? ($side === 'cw' ? 'cw' : 'it'));
        $arr['logistics']['convoys'][$convoyId] = [
            'id' => $convoyId,
            'side' => $side,
            'nation' => $nation,
            'hex' => $hex,
            'trucks' => ['light' => $light, 'medium' => $medium, 'heavy' => $heavy],
            'cpa_base' => 30,
            'cpa_used' => 0.0,
            'cargo' => ['fuel' => 0.0, 'water' => 0.0, 'ammo' => 0.0, 'stores' => 0.0],
            'leapfrog_locked' => false,
            'route' => [],
        ];
        $ev = LogisticsEngine::makeEvent(
            $arr,
            'logistics',
            $convoyId,
            '53.1',
            sprintf('Formed %s truck convoy %s at %s (%dL/%dM/%dH).', strtoupper($side), $convoyId, $hex, $light, $medium, $heavy),
            'convoy_created',
            null,
            $arr['logistics']['convoys'][$convoyId]
        );
        LogisticsEngine::writeState($state, $arr);
        return ['ok' => true, 'events' => [$ev], 'error' => null];
    }

    /**
     * Atomic convoy transfer helper: loads cargo (optional), moves convoy (optional), and unloads
     * to a target dump while strictly enforcing LogisticsEngine & §53.25 rules.
     *
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleConvoyTransfer(GameState $state, DataLoader $data, \CNA\Data\MapGraph $map, array $cmd): array
    {
        $convoyId = (string) ($cmd['convoy_id'] ?? '');
        if ($convoyId === '') {
            return ['ok' => false, 'events' => [], 'error' => 'convoy_transfer requires convoy_id.'];
        }
        $events = [];

        $source = $cmd['source_dump_id'] ?? $cmd['from_dump_id'] ?? $cmd['load_dump_id'] ?? $cmd['dump_id'] ?? null;
        $target = $cmd['target_dump_id'] ?? $cmd['to_dump_id'] ?? $cmd['unload_dump_id'] ?? null;
        $load = $cmd['load_cargo'] ?? ($source !== null ? ($cmd['cargo'] ?? []) : []);
        $unloadCargo = $cmd['unload_cargo'] ?? ($cmd['cargo'] ?? ($target !== null ? $load : []));
        if (!$load && !$unloadCargo && empty($cmd['path']) && empty($cmd['to_hex'])) {
            return ['ok' => false, 'events' => [], 'error' => 'convoy_transfer requires cargo or movement.'];
        }
        if ($load) {
            $loadRes = $this->handleConvoyLoad($state, $data, [
                'convoy_id' => $convoyId,
                'dump_id' => (string) $source,
                'cargo' => $load,
            ]);
            if (empty($loadRes['ok'])) {
                return $loadRes;
            }
            $events = array_merge($events, $loadRes['events']);
        }

        if (!empty($cmd['path']) || !empty($cmd['to_hex'])) {
            $moveRes = $this->handleConvoyMove($state, $data, $map, [
                'convoy_id' => $convoyId,
                'path' => is_array($cmd['path'] ?? null) ? $cmd['path'] : [(string) $cmd['to_hex']],
            ]);
            if (empty($moveRes['ok'])) {
                return ['ok' => false, 'events' => $events, 'error' => $moveRes['error']];
            }
            $events = array_merge($events, $moveRes['events']);
        }

        if ($unloadCargo !== []) {
            $unloadRes = $this->handleConvoyUnload($state, $data, $map, [
                'convoy_id' => $convoyId,
                'dump_id' => $target,
                'cargo' => $unloadCargo,
            ]);
            if (empty($unloadRes['ok'])) {
                return ['ok' => false, 'events' => $events, 'error' => $unloadRes['error']];
            }
            $events = array_merge($events, $unloadRes['events']);
        }

        return ['ok' => true, 'events' => $events, 'error' => null];
    }

    /**
     * Records a high-level strategic directive into state telemetry without mutating map units.
     *
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleSetDirective(GameState $state, array $cmd): array
    {
        $side = in_array((string) ($cmd['side'] ?? ''), ['axis', 'cw'], true)
            ? (string) $cmd['side']
            : ($state->humanSide() ?? 'axis');
        $role = trim((string) ($cmd['role'] ?? 'cinc'));
        $objective = trim((string) ($cmd['objective'] ?? ($cmd['message'] ?? '')));
        if ($objective === '') {
            return ['ok' => false, 'events' => [], 'error' => 'set_directive requires a non-empty objective or message.'];
        }
        $arr = LogisticsEngine::readState($state);
        $entry = [
            'side' => $side,
            'role' => $role,
            'objective' => $objective,
            'posture' => (string) ($cmd['posture'] ?? 'consolidate'),
            'supply_priority' => (string) ($cmd['supply_priority'] ?? 'fuel'),
            'air_priority' => (string) ($cmd['air_priority'] ?? 'recon'),
            'target_hexes' => array_values(array_map('strval', (array) ($cmd['target_hexes'] ?? []))),
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
        ];
        $arr['directives'][$side][$role] = $entry;
        $ev = LogisticsEngine::makeEvent(
            $arr,
            'ai',
            "{$side}:{$role}",
            'DIRECTIVE',
            strtoupper($side) . " {$role} directive updated: {$objective}",
            'set_directive',
            null,
            $entry
        );
        LogisticsEngine::writeState($state, $arr);
        return ['ok' => true, 'events' => [$ev], 'error' => null];
    }

    /**
     * @param array<string, mixed> $cmd
     * @return array{ok: bool, events: array<int, array<string, mixed>>, error: ?string}
     */
    private function handleEndPhase(GameState $state, DataLoader $data, array $cmd): array
    {
        $runAuto = (bool) ($cmd['run_automatic'] ?? true);
        $res = $this->turnDriver->advancePhase($state, $data, $runAuto);
        return ['ok' => true, 'events' => $res['events'], 'error' => null];
    }
}
