<?php

declare(strict_types=1);

namespace CNA\AI;

use CNA\App\CampaignStore;
use CNA\App\Config;
use CNA\Data\DataLoader;
use CNA\Engine\AirEngine;
use CNA\Engine\CombatEngine;
use CNA\Engine\CommandDispatcher;
use CNA\Engine\GameState;
use CNA\Engine\LogisticsEngine;
use CNA\Engine\MovementEngine;
use CNA\Engine\SequenceOfPlay;
use CNA\Engine\TurnDriver;

/**
 * Coordinates stepping a CNA campaign across all 3 human modes:
 * - Spectator:        Drives both Axis & CW autonomously through phases & turns, recording
 *                     events, staff dispatches, directives, and automatic turn/stage checkpoints.
 * - Dynamic Takeover: Pauses cleanly whenever a phase is owned by a human role (`human_roles`
 *                     + `human_side`), executes all other AI roles/phases, and provides `takeover()`
 *                     which automatically creates a labelled campaign branch when `fow_tainted`.
 * - Player Command:   Executes AI staff roles & opponent automatically, pauses on human-controlled
 *                     phases, and exposes `applyHumanCommand()` to validate & persist human orders.
 *
 * Supports both PostgreSQL persistence (`CampaignStore`) and zero-DB in-memory mode (`$store === null`).
 */
final class SimulationRunner
{
    /** Coastal ports from west to east. */
    private const COAST = ['A4827', 'B5925', 'C4807', 'C4321', 'C4021', 'D3714'];

    private DataLoader $data;
    private CommandDispatcher $dispatcher;
    private TurnDriver $turnDriver;
    private CommandStaff $staff;
    private OperationalPlanner $planner;
    private ?CampaignStore $store;

    /** @var array<string, mixed> */
    private array $config;
    private array $roster = [];
    private ?string $loadedCampaign = null;

    /** @var array{axis: array<string, array<string, mixed>>, cw: array<string, array<string, mixed>>} */
    private array $directives = ['axis' => [], 'cw' => []];

    /** @var list<array<string, mixed>> */
    private array $messages = [];

    /** @var list<array<string, mixed>> */
    private array $checkpoints = [];

   private array $memory = [];

    /** @var array{axis: int, cw: int} Last Game-Turn at which each side's staff convened */
    private array $lastConsultedTurn = ['axis' => 0, 'cw' => 0];

    /** @var array{axis: int, cw: int} Last OpStage at which a crisis consultation occurred */
    private array $lastCrisisStage = ['axis' => 0, 'cw' => 0];

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        DataLoader $data,
        ?CampaignStore $store = null,
        array $config = [],
        ?CommandStaff $staff = null,
        ?OperationalPlanner $planner = null,
        ?CommandDispatcher $dispatcher = null,
        ?TurnDriver $turnDriver = null
    ) {
        $this->data = $data;
        $this->store = $store;
        $this->config = $config !== [] ? $config : Config::defaults();

        $logistics = new LogisticsEngine();
        $air = new AirEngine();
        $movement = new MovementEngine();
        $combat = new CombatEngine();

        $this->turnDriver = $turnDriver ?? new TurnDriver($logistics, $air);
        $this->dispatcher = $dispatcher ?? new CommandDispatcher($movement, $combat, $logistics, $air, $this->turnDriver);
        $this->staff = $staff ?? new CommandStaff(new LlmClient($this->config), null, $logistics);
        $this->planner = $planner ?? new OperationalPlanner($movement, $combat, $logistics, $air,
            decisionMaker: new TacticalDecisionMaker(new DecisionClient($this->config)));
    }

    public function staff(): CommandStaff
    {
        return $this->staff;
    }

    public function planner(): OperationalPlanner
    {
        return $this->planner;
    }

    public function dispatcher(): CommandDispatcher
    {
        return $this->dispatcher;
    }

    /**
     * Maps a SequenceOfPlay phase to the owning command staff role (or null for engine automatic phases).
     */
    public static function phaseRole(string $phase): ?string
    {
        return match ($phase) {
            SequenceOfPlay::OP_INITIATIVE => 'cinc',
            SequenceOfPlay::OP_AIR_ALLOCATION => 'air',
            SequenceOfPlay::OP_ORGANISATION => 'rear',
            SequenceOfPlay::OP_CW_FLEET => 'rear',
            SequenceOfPlay::OP_RESERVE_DESIGNATION => 'frontline',
            SequenceOfPlay::OP_MOVEMENT_COMBAT_FIRST,
            SequenceOfPlay::OP_MOVEMENT_COMBAT_SECOND => 'frontline',
            SequenceOfPlay::OP_TRUCK_CONVOY,
            SequenceOfPlay::OP_RAIL_AND_PIPELINE => 'logistics',
            SequenceOfPlay::OP_PATROL => 'frontline',
            default => null,
        };
    }

    /**
     * Checks whether the current phase requires human commander input under the state's mode/side/roles.
     *
     * @return array{is_human: bool, role: ?string, side: ?string}
     */
    public function checkHumanOwnership(GameState $state): array
    {
        $arr = $state->toArray();
        $mode = (string) ($arr['mode'] ?? 'spectator');
        if ($mode === 'spectator') {
            return ['is_human' => false, 'role' => null, 'side' => null];
        }

        $phase = $state->phase();
        if ($this->turnDriver->isAutomaticPhase($phase)) {
            return ['is_human' => false, 'role' => null, 'side' => null];
        }

        $humanSide = $arr['human_side'] ?? null;
        $humanRoles = is_array($arr['human_roles'] ?? null) ? $arr['human_roles'] : [];
        if (!is_string($humanSide) || $humanSide === '' || $humanRoles === []) {
            return ['is_human' => false, 'role' => null, 'side' => null];
        }

        if ($phase === SequenceOfPlay::OP_CW_FLEET) {
            $roles = $humanSide === 'cw' ? array_intersect(CommandDispatcher::FLEET_ROLES, $humanRoles) : [];
            return ['is_human' => $roles !== [], 'role' => reset($roles) ?: null, 'side' => $roles ? 'cw' : null];
        }

        if (!empty($arr['ai_directives'][$humanSide]['human_issued'])) {
            $humanRoles = array_diff($humanRoles, ['cinc']);
        }
        $role = self::phaseRole($phase);
        if ($role === null) {
            return ['is_human' => false, 'role' => null, 'side' => null];
        }

        // Single-side movement & combat phases belong strictly to active_side!
        if (SequenceOfPlay::isMovementCombatPhase($phase)) {
            $active = $state->activeSide() ?? (string) ($state->initiative()['first_side'] ?? 'axis');
            $owned = ($active === $humanSide) && in_array('frontline', $humanRoles, true);
            return ['is_human' => $owned, 'role' => $owned ? 'frontline' : null, 'side' => $owned ? $humanSide : null];
        }

        // Joint / simultaneous phases pause if the human owns that role for their side
        $owned = in_array($role, $humanRoles, true);
        return ['is_human' => $owned, 'role' => $owned ? $role : null, 'side' => $owned ? $humanSide : null];
    }

    /**
     * Steps the campaign forward by one phase.
     *
     * @param array<string, mixed> $options [
     *   'ai_config' => array,
     *   'force_ai' => bool,
     *   'checkpoint_every_stage' => bool,
     * ]
     * @return array<string, mixed>
     */
    public function stepPhase(GameState $state, ?string $campaignId = null, array $options = []): array
    {
        $decisions = [];
        $victory = $state->victory();
        if (($victory['status'] ?? 'ongoing') !== 'ongoing') {
            return [
                'ok' => true,
                'decisions' => $decisions,
                'paused_for_human' => false,
                'finished' => true,
                'turn' => $state->turn(),
                'opstage' => $state->opstage(),
                'phase' => $state->phase(),
                'commands_executed' => 0,
                'illegal_attempts' => 0,
                'events' => [],
                'messages' => [],
                'victory' => $victory,
            ];
        }

        // Hydrate directives from PostgreSQL if store is active and in-memory cache is empty
        if ($this->store !== null && $campaignId !== null) {
            $this->loadRoster($campaignId);
            $this->hydrateDirectivesFromStore($campaignId);
        }

        $aiConfig = is_array($options['ai_config'] ?? null) ? $options['ai_config'] : [];
        $decisionConfig = $aiConfig['decision'] ?? $this->config['llm']['decision'] ?? [];
        $forceAi = (bool) ($options['force_ai'] ?? false);

        // 1. Check if current phase belongs to human commander (takeover / player modes)
        $ownership = $this->checkHumanOwnership($state);
        if (!$forceAi && $ownership['is_human']) {
            // For joint phases where the opponent is AI, let the AI opponent run its commands first
            // while leaving the phase open (end_phase = false) for the human player!
            $events = [];
            $commandsExecuted = 0;
            $illegalAttempts = 0;
            $phase = $state->phase();
            $humanSide = (string) $ownership['side'];
            $isJointPhase = in_array($phase, [
                SequenceOfPlay::OP_AIR_ALLOCATION,
                SequenceOfPlay::OP_ORGANISATION,
                SequenceOfPlay::OP_RESERVE_DESIGNATION,
                SequenceOfPlay::OP_TRUCK_CONVOY,
                SequenceOfPlay::OP_RAIL_AND_PIPELINE,
                SequenceOfPlay::OP_PATROL,
            ], true);

            $arr = $state->toArray();
            $aiDoneKey = "{$state->turn()}:{$state->opstage()}:{$phase}:ai_joint_done";
            if ($isJointPhase && ($arr['last_joint_ai_phase'] ?? '') !== $aiDoneKey) {
                $planRes = $this->planner->executePhase(
                    $state,
                    $this->data,
                    $this->dispatcher,
                    $this->mergedDirectivesForPlanner($state),
                    ['skip_sides' => [$humanSide], 'end_phase' => false, 'decision_config' => $decisionConfig, 'commanders' => $this->roster]
                );
                $events = $planRes['events'];
                $commandsExecuted = count($planRes['commands']);
                $illegalAttempts = $planRes['illegal_attempts'];
                $decisions = $planRes['decisions'];
                $this->recordDecisions($state, $campaignId, $decisions);

                $arr = LogisticsEngine::readState($state);
                $arr['last_joint_ai_phase'] = $aiDoneKey;
                LogisticsEngine::writeState($state, $arr);

                if ($this->store !== null && $campaignId !== null && $events !== []) {
                    $this->store->saveCampaignState($campaignId, $state->toArray(), $events, null);
                }
            }

            return [
                'ok' => true,
                'decisions' => $decisions,
                'paused_for_human' => true,
                'finished' => false,
                'waiting_role' => $ownership['role'],
                'waiting_side' => $ownership['side'],
                'turn' => $state->turn(),
                'opstage' => $state->opstage(),
                'phase' => $state->phase(),
                'commands_executed' => $commandsExecuted,
                'illegal_attempts' => $illegalAttempts,
                'events' => $events,
                'messages' => [],
                'victory' => $state->victory(),
            ];
        }

        $prevTurn = $state->turn();
        $prevOpStage = $state->opstage();
        $prevPhase = $state->phase();
        $newMessages = [];
        $allEvents = [];
        $commandsExecuted = 0;
        $illegalAttempts = 0;
        $errors = [];

        // 2. Strategic Command Staff Consultation at Game-Turn start (or major crisis)
        if ($prevPhase === SequenceOfPlay::OP_INITIATIVE) {
            foreach (['axis', 'cw'] as $side) {
                $this->lastConsultedTurn[$side] = $state->toArray()['staff_predictions'][$side]['turn'] ?? $this->lastConsultedTurn[$side];
                $shouldConsult = ($this->lastConsultedTurn[$side] < $prevTurn)
                    || ($this->hasCrisisNeedingConsultation($state, $side) && $this->lastCrisisStage[$side] < ($prevTurn * 10 + $prevOpStage));
                if ($shouldConsult) {
                    $reason = $this->lastConsultedTurn[$side] < $prevTurn ? 'game_turn_start' : 'operational_crisis';
                    $roles = $this->lastConsultedTurn[$side] < $prevTurn
                        ? ['logistics', 'frontline', 'air', 'rear', 'cinc']
                        : ['logistics', 'cinc'];
                    $consult = $this->consultStaff($state, $side, $campaignId, $reason, $roles, $aiConfig);
                    $order = $consult['directives']['cinc']['directive'] ?? [];
                    if ($reason === 'game_turn_start' && !empty($order['operation_name'])) {
                        $allEvents[] = ['turn' => $prevTurn, 'opstage' => $prevOpStage, 'phase' => $prevPhase,
                            'category' => 'ai', 'actor' => $side, 'cause' => 'operation',
                            'summary' => $order['operation_name'], 'payload' => ['hex' => $order['schwerpunkt_hex'], 'side' => $side]];
                    }
                    $newMessages = array_merge($newMessages, $consult['messages']);
                    $this->lastConsultedTurn[$side] = $prevTurn;
                    if ($reason === 'operational_crisis') {
                        $this->lastCrisisStage[$side] = $prevTurn * 10 + $prevOpStage;
                    }
                }
            }
        }

        // 3. Execute phase (automatic or AI operational planner)
        if ($this->turnDriver->isAutomaticPhase($prevPhase)) {
            $res = $this->dispatcher->dispatch($state, $this->data, [
                'type' => 'end_phase',
                'run_automatic' => true,
            ]);
            $allEvents = array_merge($allEvents, $res['events'] ?? []);
            $commandsExecuted = 1;
        } else {
            $planRes = $this->planner->executePhase(
                $state,
                $this->data,
                $this->dispatcher,
                $this->mergedDirectivesForPlanner($state),
                ['end_phase' => true, 'decision_config' => $decisionConfig, 'commanders' => $this->roster]
            );
            $allEvents = array_merge($allEvents, $planRes['events']);
            $commandsExecuted = count($planRes['commands']);
            $illegalAttempts = $planRes['illegal_attempts'];
            $decisions = $planRes['decisions'];
            $this->recordDecisions($state, $campaignId, $decisions);
            $errors = $planRes['errors'];
        }

        // Drain any direct GameState events not returned in dispatch array (avoid duplicates by checking seq)
        $drained = $state->drainEvents();
        if ($drained !== [] && $allEvents === []) {
            $allEvents = $drained;
        }

        foreach ($allEvents as $event) {
            if (($event['category'] ?? '') === 'combat' && ($event['next']['retreat_hexes'] ?? 0) >= 2
                && !empty($event['next']['advanced'])) {
                $arr = LogisticsEngine::readState($state);
                $army = $event['actor'];
                $focus = $arr['ai_directives'][$army]['phase_target_hex'] ?? null;
                if ($focus && str_contains($event['summary'], $focus)
                    && $arr['ai_directives'][$army]['campaign_phase'] === 'breakthrough') {
                    $arr['ai_directives'][$army]['collapse_pending'] = true;
                    LogisticsEngine::writeState($state, $arr);
                }
            }
            if (($event['cause'] ?? '') !== 'port_captured') {
                continue;
            }
            $army = $event['actor'];
            $hex = $event['payload']['hex'];
            $arr = LogisticsEngine::readState($state);
            if (isset($arr['ai_directives'][$army])) {
                $arr['ai_directives'][$army]['recent_port_captures'][$hex] = $prevTurn;
                $arr['ai_directives'][$army]['capture_pending'] = true;
                LogisticsEngine::writeState($state, $arr);
            }
        }
        // 4. Determine automatic checkpoint boundary (turn start / stage start / scenario end)
        $newTurn = $state->turn();
        $newOpStage = $state->opstage();
        $newVictory = $state->victory();
        $checkpoint = null;

        $autoCpEveryTurn = (bool) ($this->config['app']['auto_checkpoint_every_turn'] ?? true);
        $cpEveryStage = (bool) ($options['checkpoint_every_stage'] ?? true);

        if (($newVictory['status'] ?? 'ongoing') !== 'ongoing') {
            $checkpoint = ['kind' => 'victory', 'label' => "Campaign End ({$newVictory['status']})"];
        } elseif ($autoCpEveryTurn && $newTurn > $prevTurn) {
            $checkpoint = ['kind' => 'turn', 'label' => "Game-Turn {$newTurn} Start"];
        } elseif ($cpEveryStage && ($newOpStage !== $prevOpStage || $newTurn !== $prevTurn)) {
            $checkpoint = ['kind' => 'opstage', 'label' => "GT {$newTurn} OpStage {$newOpStage}"];
        }

        // 5. Persist state, events, and checkpoints (PostgreSQL or in-memory log)
        $checkpointId = null;
        if ($this->store !== null && $campaignId !== null) {
            $finish = $newTurn > $prevTurn || ($checkpoint['kind'] ?? '') === 'victory';
            $saveRes = $this->store->saveCampaignState($campaignId, $state->toArray(), $allEvents, $checkpoint,
                $finish ? fn () => $this->evaluateTurn($campaignId, $state, $prevTurn) : null);
            $checkpointId = $saveRes['checkpoint_id'];
        } elseif ($checkpoint !== null) {
            $this->checkpoints[] = [
                'turn' => $newTurn,
                'opstage' => $newOpStage,
                'phase' => $state->phase(),
                'kind' => $checkpoint['kind'],
                'label' => $checkpoint['label'],
                'state' => $state->toArray(),
            ];
            $checkpointId = count($this->checkpoints);
        }

        return [
            'decisions' => $decisions,
            'ok' => $illegalAttempts === 0,
            'paused_for_human' => false,
            'finished' => ($newVictory['status'] ?? 'ongoing') !== 'ongoing',
            'turn' => $newTurn,
            'opstage' => $newOpStage,
            'phase' => $state->phase(),
            'prev_phase' => $prevPhase,
            'commands_executed' => $commandsExecuted,
            'illegal_attempts' => $illegalAttempts,
            'errors' => $errors,
            'events' => $allEvents,
            'messages' => $newMessages,
            'checkpoint_id' => $checkpointId,
            'victory' => $newVictory,
        ];
    }

    /**
     * Advances up to `$count` phases, stopping early if human input is required or scenario ends.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function stepPhases(GameState $state, int $count = 1, ?string $campaignId = null, array $options = []): array
    {
        if (!array_key_exists('checkpoint_every_stage', $options)) {
            $options['checkpoint_every_stage'] = true;
        }
        $count = max(1, min(500, $count));
        $steps = 0;
        $totalCommands = 0;
        $totalIllegal = 0;
        $allEvents = [];
        $allMessages = [];
        $allErrors = [];
        $paused = false;
        $waitingRole = null;
        $waitingSide = null;

        for ($i = 0; $i < $count; $i++) {
            $res = $this->stepPhase($state, $campaignId, $options);
            $totalCommands += (int) ($res['commands_executed'] ?? 0);
            $totalIllegal += (int) ($res['illegal_attempts'] ?? 0);
            $allEvents = array_merge($allEvents, $res['events'] ?? []);
            $allMessages = array_merge($allMessages, $res['messages'] ?? []);
            $allErrors = array_merge($allErrors, $res['errors'] ?? []);

            if (!empty($res['paused_for_human'])) {
                $paused = true;
                $waitingRole = $res['waiting_role'] ?? null;
                $waitingSide = $res['waiting_side'] ?? null;
                break;
            }
            $steps++;
            if (!empty($res['finished'])) {
                break;
            }
        }

        return [
            'ok' => $totalIllegal === 0,
            'steps_completed' => $steps,
            'paused_for_human' => $paused,
            'waiting_role' => $waitingRole,
            'waiting_side' => $waitingSide,
            'finished' => ($state->victory()['status'] ?? 'ongoing') !== 'ongoing',
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
            'phase' => $state->phase(),
            'commands_executed' => $totalCommands,
            'illegal_attempts' => $totalIllegal,
            'errors' => $allErrors,
            'events' => $allEvents,
            'messages' => $allMessages,
            'victory' => $state->victory(),
        ];
    }

    /**
     * Runs autonomous phases until reaching `(targetTurn, targetOpstage)` or victory / pause / maxPhases.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function runUntilTurn(
        GameState $state,
        int $targetTurn,
        int $targetOpstage = 1,
        ?string $campaignId = null,
        int $maxPhases = 200,
        array $options = []
    ): array {
        if (!array_key_exists('checkpoint_every_stage', $options)) {
            $options['checkpoint_every_stage'] = true;
        }
        $steps = 0;
        $totalCommands = 0;
        $totalIllegal = 0;
        $allEvents = [];
        $allMessages = [];
        $allErrors = [];
        $paused = false;
        $waitingRole = null;
        $waitingSide = null;

        while ($steps < $maxPhases) {
            if ($state->turn() > $targetTurn || ($state->turn() === $targetTurn && $state->opstage() >= $targetOpstage)) {
                break;
            }
            if (($state->victory()['status'] ?? 'ongoing') !== 'ongoing') {
                break;
            }
            $res = $this->stepPhase($state, $campaignId, $options);
            $totalCommands += (int) ($res['commands_executed'] ?? 0);
            $totalIllegal += (int) ($res['illegal_attempts'] ?? 0);
            $allEvents = array_merge($allEvents, $res['events'] ?? []);
            $allMessages = array_merge($allMessages, $res['messages'] ?? []);
            $allErrors = array_merge($allErrors, $res['errors'] ?? []);

            if (!empty($res['paused_for_human'])) {
                $paused = true;
                $waitingRole = $res['waiting_role'] ?? null;
                $waitingSide = $res['waiting_side'] ?? null;
                break;
            }
            $steps++;
        }

        return [
            'ok' => $totalIllegal === 0,
            'steps_completed' => $steps,
            'paused_for_human' => $paused,
            'waiting_role' => $waitingRole,
            'waiting_side' => $waitingSide,
            'finished' => ($state->victory()['status'] ?? 'ongoing') !== 'ongoing',
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
            'phase' => $state->phase(),
            'commands_executed' => $totalCommands,
            'illegal_attempts' => $totalIllegal,
            'errors' => $allErrors,
            'events' => $allEvents,
            'messages' => $allMessages,
            'victory' => $state->victory(),
        ];
    }

    /**
     * Validates and applies a single human player command via CommandDispatcher and persists it.
     *
     * @param array<string, mixed> $command
     * @return array{ok: bool, events: list<array<string, mixed>>, error: ?string, turn: int, opstage: int, phase: string}
     */
    public function applyHumanCommand(GameState $state, array $command, ?string $campaignId = null): array
    {
        $arr = $state->toArray();
        $humanSide = $arr['human_side'] ?? null;
        if (is_string($humanSide) && !isset($command['side']) && ($command['type'] ?? '') !== 'end_phase') {
            $command['side'] = $humanSide;
        }

        $res = $this->dispatcher->dispatch($state, $this->data, $command);
        $events = $res['events'] ?? [];
        if ($events === []) {
            $events = $state->drainEvents();
        } else {
            $state->drainEvents();
        }

        if (!empty($res['ok']) && $this->store !== null && $campaignId !== null) {
            $this->store->saveCampaignState($campaignId, $state->toArray(), $events, null,
                $state->turn() > $arr['turn'] ? fn () => $this->evaluateTurn($campaignId, $state, $arr['turn']) : null);
        }

        return [
            'ok' => (bool) ($res['ok'] ?? false),
            'events' => $events,
            'error' => $res['error'] ?? null,
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
            'phase' => $state->phase(),
        ];
    }

    /**
     * Switches control mode safely between 'spectator', 'takeover', and 'player'.
     *
     * If a human switches into 'takeover' or 'player' after observing the omniscient 'spectator'
     * view (or if already `fow_tainted`), automatically flags `fow_tainted = true` and creates a
     * labelled campaign branch when PostgreSQL persistence is active.
     *
     * @param string[] $humanRoles
     * @return array<string, mixed>
     */
    public function takeover(
        GameState $state,
        string $newMode,
        ?string $humanSide = null,
        array $humanRoles = [],
        ?string $campaignId = null,
        bool $createBranch = false,
        ?string $branchName = null
    ): array {
        if (!in_array($newMode, ['spectator', 'takeover', 'player'], true)) {
            return ['ok' => false, 'error' => "Invalid mode: {$newMode}"];
        }

        $arr = LogisticsEngine::readState($state);
        $prevMode = (string) ($arr['mode'] ?? 'spectator');
        $wasFowTainted = (bool) ($arr['fow_tainted'] ?? false);

        $validRoles = array_values(array_intersect($humanRoles, Config::STAFF_ROLES));
        if ($newMode === 'spectator') {
            $humanSide = null;
            $validRoles = [];
            $fowTainted = $wasFowTainted;
        } else {
            if (!in_array($humanSide, ['axis', 'cw'], true)) {
                $humanSide = 'cw';
            }
            if ($validRoles === []) {
                $validRoles = ($newMode === 'player') ? Config::STAFF_ROLES : ['frontline', 'cinc'];
            }
            // Entering command after omniscient spectator view permanently flags FoW taint
            $fowTainted = $wasFowTainted || ($prevMode === 'spectator');
        }

        $branchCampaign = null;
        $shouldBranch = ($this->store !== null && $campaignId !== null)
            && ($createBranch || ($fowTainted && $prevMode === 'spectator' && $newMode !== 'spectator'));

        if ($shouldBranch && $this->store !== null && $campaignId !== null) {
            $label = $branchName ?? sprintf(
                'Takeover (%s %s @ GT %d.%d%s)',
                strtoupper((string) $humanSide),
                $newMode,
                $state->turn(),
                $state->opstage(),
                $fowTainted ? ' - FoW Tainted' : ''
            );
            $branchCampaign = $this->store->branchCurrent($campaignId, $label, [
                'mode' => $newMode,
                'human_side' => $humanSide,
                'human_roles' => $validRoles,
                'fow_tainted' => $fowTainted,
            ]);
            // Update local GameState object to reflect the branched state
            $arr = $branchCampaign['state'] ?? $arr;
            LogisticsEngine::writeState($state, $arr);
        } else {
            $arr['mode'] = $newMode;
            $arr['human_side'] = $humanSide;
            $arr['human_roles'] = $validRoles;
            $arr['fow_tainted'] = $fowTainted;
            $ev = LogisticsEngine::makeEvent(
                $arr,
                'system',
                $humanSide ?? 'spectator',
                'MODE',
                sprintf(
                    'Control mode changed: %s -> %s (side=%s, roles=[%s], fow_tainted=%s).',
                    $prevMode,
                    $newMode,
                    $humanSide ?? 'none',
                    implode(',', $validRoles),
                    $fowTainted ? 'true' : 'false'
                ),
                'mode_takeover',
                ['mode' => $prevMode, 'fow_tainted' => $wasFowTainted],
                ['mode' => $newMode, 'human_side' => $humanSide, 'human_roles' => $validRoles, 'fow_tainted' => $fowTainted]
            );
            LogisticsEngine::writeState($state, $arr);

            if ($this->store !== null && $campaignId !== null) {
                $this->store->updateControl($campaignId, [
                    'mode' => $newMode,
                    'human_side' => $humanSide,
                    'human_roles' => $validRoles,
                    'fow_tainted' => $fowTainted,
                    'auto_run' => $newMode === 'spectator',
                    'status' => $newMode === 'spectator' ? 'running' : 'paused',
                ]);
                $this->store->appendEvents($campaignId, [$ev]);
            }
        }

        return [
            'ok' => true,
            'mode' => $newMode,
            'human_side' => $humanSide,
            'human_roles' => $validRoles,
            'fow_tainted' => $fowTainted,
            'branched' => $branchCampaign !== null,
            'branch_campaign' => $branchCampaign,
            'campaign_id' => $branchCampaign['id'] ?? $campaignId,
        ];
    }

    private function recordDecisions(GameState $state, ?string $campaignId, array $decisions): void
    {
        if (!$decisions || $this->store === null || $campaignId === null) {
            return;
        }
        $seq = (int) (LogisticsEngine::readState($state)['stats']['events_total'] ?? 0);
        foreach ($decisions as $decision) {
            $this->store->recordAiDecision($campaignId, $decision + ['seq' => $seq]);
        }
    }

    /**
     * Convenes a side's AI Command Staff, stores messages & directives, and increments llm_calls counter.
     *
     * @param string[] $roles
     * @param array<string, mixed> $aiConfig
     * @return array<string, mixed>
     */
    public function consultStaff(
        GameState $state,
        string $side,
        ?string $campaignId = null,
        string $reason = 'strategic_boundary',
        array $roles = ['logistics', 'frontline', 'air', 'rear', 'cinc'],
        array $aiConfig = []
    ): array {
        $cfg = array_replace($this->config['llm']['council'] ?? [], $aiConfig['council'] ?? []);
        $limit = max(0, min(100, (int) ($cfg['memory_limit'] ?? 8)));
        $digest = [];
        $memories = [];
        if ($this->store !== null && $campaignId !== null) {
            $digest = $this->store->buildOperationalDigest($campaignId, $side, $state->turn(), (int) ($cfg['digest_turns'] ?? 3));
            if ($limit) {
                $hint = $reason === 'operational_crisis' ? 'water fuel pasta' : null;
                $memories = $this->store->queryAiMemory($campaignId, $side, $hint, $limit);
            }
        } elseif ($limit) {
            $memories = array_slice($this->memory[$state->campaignId()][$side] ?? [], -$limit);
        }
        $context = [];
        if ($this->store && $campaignId) {
            $this->loadRoster($campaignId);
            $context['credibility'] = $this->store->getAiCredibility($campaignId, $side);
            $context['sector_threats'] = $this->store->getSectorThreats($campaignId, $side, 6);
            $context['progress'] = fn (array $update) => $this->store->setCouncilProgress($campaignId,
                $update + ['side' => $side, 'turn' => $state->turn()]);
        }
        $previous = $state->toArray()['ai_directives'][$side] ?? [];
        if (in_array('cinc', $roles, true)) {
            $sitrep = $this->staff->buildSitrep($state, $this->data, $side);
            $hexes = ($previous['priority_hexes'] ?? []) ?: $sitrep['objective_hexes'];
            $plan = self::campaignOrder($state, $side, $previous, ['operation_name' => '', 'priority_hexes' => $hexes,
                'schwerpunkt_hex' => $previous['schwerpunkt_hex'] ?? $hexes[0] ?? null], $sitrep['friendly']);
            $context['campaign_plan'] = ['phase' => $plan['campaign_phase'] ?? null, 'target_hex' => $plan['schwerpunkt_hex'] ?? null,
                'turns_remaining' => $plan['phase_turns_remaining'], 'recommended_posture' => $plan['posture'],
                'supply_check_passed' => self::fitToAttack($sitrep['friendly']),
                'human_order' => !empty($plan['human_issued'])];
        }
        $result = $this->staff->conveneStaff($state, $this->data, $side, $roles, $aiConfig, $reason,
            $context + compact('digest', 'memories') + ['council_config' => $cfg]);

        // Update llm_calls telemetry in state
        $arr = LogisticsEngine::readState($state);
        if (isset($result['directives']['cinc'])) {
            $order = self::campaignOrder($state, $side, $previous, $result['directives']['cinc']['directive'], $result['sitrep']['friendly']);
            $result['council']['consensus_posture'] = $order['posture'];
            foreach ($result['messages'] as &$dispatch) {
                if ($dispatch['role'] === 'cinc') {
                    $dispatch['structured'] = $order + $dispatch['structured'];
                }
            }
            unset($dispatch);
            $result['council']['transcript'] = $result['messages'];
            $order['sector_threats'] = array_column($context['sector_threats'] ?? [], 'threat_score', 'hex');
            $arr['ai_directives'][$side] = $order;
            $result['directives']['cinc'] = ['directive' => $order, 'target_hexes' => $order['priority_hexes'],
                'objective' => $order['objective'], 'priority' => $order['priority']] + $result['directives']['cinc'];
            if (($arr['staff_predictions'][$side]['turn'] ?? null) !== $state->turn()) {
                $friendly = $result['sitrep']['friendly'];
                $briefs = array_column($result['directives'], 'directive', 'role');
                $logistics = $briefs['logistics'] ?? [];
                $arr['staff_predictions'][$side] = [
                    'turn' => $state->turn(), 'dehydrated' => $friendly['dehydrated_units'], 'fuel' => $friendly['low_fuel_units'],
                    'warning' => ($logistics['supply_priority'] ?? '') === 'water' || ($logistics['posture'] ?? '') !== 'offensive'
                        || ($logistics['risk_tolerance'] ?? '') === 'low',
                    'offensive' => ($briefs['frontline']['posture'] ?? '') === 'offensive',
                    'support' => ($briefs['air']['air_priority'] ?? '') === 'tactical'
                        || in_array($briefs['air']['air_doctrine'] ?? '', ['cap_supremacy', 'close_support'], true),
                ];
            }
        }
        $arr['stats']['llm_calls'] = (int) ($arr['stats']['llm_calls'] ?? 0) + (int) ($result['llm_calls'] ?? 0);
        $seq = (int) ($arr['stats']['events_total'] ?? 0);
        LogisticsEngine::writeState($state, $arr);

        if ($this->store !== null && $campaignId !== null) {
            $this->store->recordCouncilSession($campaignId, $result['council'] + ['seq' => $seq]);
            foreach ($result['memory_notes'] as $note) {
                $this->store->addAiMemory($campaignId, $note + ['seq' => $seq]);
            }
        } elseif ($limit) {
            $this->memory[$state->campaignId()][$side] = array_slice(array_merge($memories, $result['memory_notes']), -$limit);
        }

        foreach ($result['directives'] as $role => $dirRecord) {
            $this->directives[$side][$role] = $dirRecord;
            if ($this->store !== null && $campaignId !== null) {
                $this->store->addDirective($campaignId, $dirRecord, true);
            }
        }

        foreach ($result['messages'] as $msg) {
            $msg['seq'] = $seq;
            $this->messages[] = $msg;
            if ($this->store !== null && $campaignId !== null) {
                $this->store->addAiMessage($campaignId, $msg);
            }
        }

        return $result;
    }

    /**
     * Processes a direct human commander message/directive to a staff officer and persists reply + directive.
     *
     * @param array<string, mixed> $aiConfig
     * @return array<string, mixed>
     */
    public function handleHumanStaffMessage(
        GameState $state,
        string $side,
        string $role,
        string $humanMessage,
        ?string $campaignId = null,
        array $aiConfig = []
    ): array {
        if ($campaignId && $this->store) {
            $this->loadRoster($campaignId);
        }
        $current = $this->directives[$side] ?? [];
        $res = $this->staff->respondToHumanDirective($state, $this->data, $side, $role, $humanMessage, $current, $aiConfig);

        $arr = LogisticsEngine::readState($state);
        $seq = (int) ($arr['stats']['events_total'] ?? 0);

        // Store human's outgoing message as well as staff's reply
        $humanRecord = [
            'seq' => $seq,
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
            'phase' => $state->phase(),
            'side' => $side,
            'role' => 'human_commander',
            'recipient' => $role,
            'kind' => 'human_directive',
            'content' => $humanMessage,
            'structured' => [],
            'provider' => 'human',
            'model' => 'human',
            'latency_ms' => 0,
        ];
        $replyRecord = $res['message'];
        $replyRecord['seq'] = $seq;
        $dirRecord = $res['directive'];

        $this->directives[$side][$role] = $dirRecord;
        $this->messages[] = $humanRecord;
        $this->messages[] = $replyRecord;

        if ($this->store !== null && $campaignId !== null) {
            $this->store->addAiMessage($campaignId, $humanRecord);
            $this->store->addAiMessage($campaignId, $replyRecord);
            $this->store->addDirective($campaignId, $dirRecord, true);
        }

        return [
            'ok' => true,
            'message' => $replyRecord,
            'directive' => $dirRecord,
            'recommendations' => $res['recommendations'],
            'sitrep' => $res['sitrep'],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function activeDirectives(string $side): array
    {
        return $this->directives[$side] ?? [];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function allMessages(): array
    {
        return $this->messages;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function inMemoryCheckpoints(): array
    {
        return $this->checkpoints;
    }

    /**
     * Computes a canonical deterministic SHA-256 hash of a GameState for replay verification.
     */
    public static function stateHash(GameState $state): string
    {
        $arr = $state->toArray();
        self::recursiveKeySort($arr);
        $json = json_encode($arr, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        return hash('sha256', (string) $json);
    }

    // =========================================================================
    // INTERNAL HELPERS
    // =========================================================================

    /**
     * @return array{axis: array<string, mixed>, cw: array<string, mixed>}
     */
    private function mergedDirectivesForPlanner(GameState $state): array
    {
        $map = $this->data->mapGraph();
        return [
            'axis' => $state->toArray()['ai_directives']['axis'] ?? CommandStaff::mergeDirectives($this->directives['axis'] ?? [], $map),
            'cw' => $state->toArray()['ai_directives']['cw'] ?? CommandStaff::mergeDirectives($this->directives['cw'] ?? [], $map),
        ];
    }

    private function hydrateDirectivesFromStore(string $campaignId): void
    {
        if ($this->store === null) {
            return;
        }
        foreach (['axis', 'cw'] as $side) {
            if (($this->directives[$side] ?? []) !== []) {
                continue;
            }
            $rows = $this->store->listDirectives($campaignId, $side, true);
            foreach ($rows as $row) {
                $role = (string) ($row['role'] ?? 'cinc');
                $this->directives[$side][$role] = $row;
            }
        }
    }

    private function hasCrisisNeedingConsultation(GameState $state, string $side): bool
    {
        $activeCount = 0;
        $dehydrated = 0;
        $pastaShort = 0;
        $lowCohesion = 0;
        foreach ($state->units() as $u) {
            if (($u['side'] ?? '') !== $side || empty($u['hex'])) {
                continue;
            }
            if (in_array((string) ($u['status'] ?? 'active'), ['eliminated', 'surrendered', 'withdrawn', 'reinforcement'], true)) {
                continue;
            }
            $activeCount++;
            if (!empty($u['dehydrated'])) {
                $dehydrated++;
            }
            if (($u['nation'] ?? '') === 'it' && array_key_exists('pasta_fed', $u) && $u['pasta_fed'] === false) {
                $pastaShort++;
            }
            if ((int) ($u['cohesion'] ?? 0) <= -10) {
                $lowCohesion++;
            }
        }
        if ($activeCount <= 0) {
            return false;
        }
        return ($dehydrated / $activeCount >= 0.22)
            || ($pastaShort / $activeCount >= 0.25)
            || ($lowCohesion / $activeCount >= 0.25);
    }

    /**
     * @param array<mixed> $arr
     */
    private static function recursiveKeySort(array &$arr): void
    {
        if (!array_is_list($arr)) {
            ksort($arr);
        }
        foreach ($arr as &$v) {
            if (is_array($v)) {
                self::recursiveKeySort($v);
            }
        }
        unset($v);
    }

    private function loadRoster(string $cid): void
    {
        if ($this->loadedCampaign === $cid) {
            return;
        }
        $this->loadedCampaign = $cid;
        $this->directives = ['axis' => [], 'cw' => []];
        $this->lastConsultedTurn = $this->lastCrisisStage = ['axis' => 0, 'cw' => 0];
        $this->roster = $this->store->getCampaign($cid, false)['commander_roster'] ?: ($this->config['llm']['commanders'] ?? []);
        $this->staff->llm()->useRoster($this->roster);
    }

    // A few short units are normal in the desert, so only a large share of the army holds back an attack.
    private static function fitToAttack(array $friendly): bool
    {
        return ($friendly['low_fuel_pct'] ?? 0) < 30
            && max($friendly['dehydrated_units'] ?? 0, $friendly['low_ammo_units'] ?? 0) < 0.25 * max(1, $friendly['active_units'] ?? 1);
    }

    // Count game turns once, even across worker restarts or multiple crisis councils.
    public static function campaignOrder(GameState $state, string $side, array $old, array $order, array $friendly): array
    {
        $turn = $state->turn();
        $ports = [];
        foreach ($state->logistics()['ports'] ?? [] as $port) {
            if (in_array($port['hex'], self::COAST, true)) {
                $ports[$port['hex']] = $port['side'];
            }
        }
        $recent = array_filter($old['recent_port_captures'] ?? [],
            static fn ($at, $hex) => $turn - $at <= 4 && ($ports[$hex] ?? null) === $side, ARRAY_FILTER_USE_BOTH);
        $captured = $old['capture_pending'] ?? false;
        foreach ($ports as $hex => $owner) {
            if ($owner === $side && ($old['held_ports'] ?? null) !== null && !in_array($hex, $old['held_ports'], true)) {
                $recent[$hex] = $turn;
                $captured = true;
            }
        }
        $meta = ['held_ports' => array_keys($ports, $side, true), 'recent_port_captures' => $recent,
            'phase_turn' => $turn, 'capture_pending' => false];
        if (!empty($old['human_issued'])) {
            return $meta + ['phase_turns_remaining' => max(0, ($old['phase_turns_remaining'] ?? 2)
                - max(0, $turn - ($old['phase_turn'] ?? $turn)))] + $old;
        }
        $delta = [];
        $targets = array_values(array_intersect(self::COAST, array_keys($ports, GameState::enemySide($side), true)));
        // The automatic victory (§64.71) needs Alexandria and Cairo, but only once the coast road is open.
        if ($side === 'cw' || $targets === []) {
            foreach (['E3613', 'E3714', 'E1730', 'E1829', 'E1830', 'E1930', 'E1931'] as $hex) {
                if (($state->hexOwner($hex) === 'axis') === ($side === 'cw')) {
                    $delta[] = $hex;
                }
            }
            $targets = array_merge($targets, $delta);
        }
        // A target that is already ours pins the army in place, so take the nearest enemy-held one instead.
        $next = $side === 'axis' ? $targets[0] ?? null : $targets[array_key_last($targets)] ?? null;
        $held = static fn (?string $hex): bool => $hex !== null && ($ports[$hex] ?? $state->hexOwner($hex)) === $side
            && $state->enemyUnitsInHex($hex, $side) === [];
        // The Commonwealth retakes Alexandria and Cairo before it drives west.
        $preferred = $side === 'cw' ? array_merge($delta, $turn >= 25 ? ['C4321', 'C4807', 'B5925', 'A4827'] : []) : [];
        $target = array_values(array_intersect(array_merge($preferred, $order['priority_hexes']), $targets))[0]
            ?? ($held($order['schwerpunkt_hex']) ? $next : null) ?? $order['schwerpunkt_hex'];
        $goal = $target;
        $planned = $old['phase_target_hex'] ?? $target;
        if (($old['campaign_phase'] ?? null) !== 'consolidate_port' && $held($planned)) {
            $planned = $target;
        }
        $name = $order['operation_name'];
        $phase = $old['campaign_phase'] ?? null;
        $left = ($old['phase_turns_remaining'] ?? 0) - max(0, $turn - ($old['phase_turn'] ?? $turn));
        $strained = !self::fitToAttack($friendly);
        if ($captured || !empty($old['collapse_pending'])) {
            $phase = 'exploit';
            $left = 2;
        } elseif ($left > 0) {
            $target = $planned;
            $order['operation_name'] = $old['operation_name'];
        } elseif ($phase === 'exploit') {
            $phase = 'consolidate_port';
            $target = array_key_last($recent) ?? $target;
            $left = 1;
        } elseif (!$strained && ($phase === 'stockpile' || (!$phase && !isset($ports[$target])))) {
            $target = $planned;
            $phase = 'breakthrough';
            $left = $side === 'cw' && $turn >= 25 ? 3 : 2;
        } else {
            $phase = 'stockpile';
            $left = $strained ? 2 : 1;
        }
        // The commander, not the clock, decides whether the army attacks.
        if (isset($order['posture'])) {
            $attacking = in_array($phase, ['breakthrough', 'exploit'], true);
            if ($order['posture'] === 'offensive' && !$attacking) {
                $target = $phase === 'consolidate_port' ? $goal : $target;
                $phase = 'breakthrough';
                $left = 2;
                $order['operation_name'] = $name;
            } elseif ($order['posture'] !== 'offensive' && $attacking) {
                $phase = 'stockpile';
                $left = 1;
                $order['operation_name'] = $name;
            }
        }
        $order['schwerpunkt_hex'] = $target;
        $order['priority_hexes'] = array_values(array_unique(array_filter([$target, ...$order['priority_hexes']])));
        $tuning = match ($phase) {
            'stockpile' => ['posture' => 'consolidate', 'min_attack_odds' => 2.8, 'ration_policy' => 'balanced_stockpile',
                'supply_priority' => ($friendly['dehydrated_units'] ?? 0) ? 'water' : 'fuel'],
            'breakthrough' => ['posture' => 'offensive', 'air_priority' => 'tactical', 'air_doctrine' => 'close_support',
                'assault_doctrine' => 'fortress_storm', 'min_attack_odds' => $side === 'cw' && $turn >= 25 ? 1.6 : 1.9],
            'exploit' => ['posture' => 'offensive', 'assault_doctrine' => 'armored_flank', 'ration_policy' => 'fuel_to_armour'],
            'consolidate_port' => ['posture' => 'defensive', 'min_attack_odds' => 2.7],
        };
        return $meta + ['campaign_phase' => $phase, 'phase_turns_remaining' => $left, 'phase_target_hex' => $target]
            + array_intersect_key($order, ['posture' => true]) + $tuning + $order;
    }

    // Read only resolved engagements and own service outcomes, never enemy rear activity.
    private function evaluateTurn(string $cid, GameState $state, int $turn): void
    {
        $events = $this->store->turnOutcomes($cid, $turn);
        $aircraft = [];
        foreach ($this->data->table('aircraft-characteristics')['rows'] as $type) {
            $aircraft[$type['aircraft']][$type['nation'] === 'cw' ? 'cw' : 'axis'] = true;
        }
        foreach (['axis', 'cw'] as $side) {
            $prediction = $state->toArray()['staff_predictions'][$side] ?? [];
            if (($prediction['turn'] ?? null) !== $turn) {
                continue;
            }
            $friendly = $this->staff->buildSitrep($state, $this->data, $side)['friendly'];
            $losses = $kills = $gains = $damage = 0;
            $air = $disrupted = false;
            $rear = !empty($state->toArray()['ai_directives'][$side]['held_ports']);
            $sectors = [];
            foreach ($events as $e) {
                $actor = $e['actor'];
                $cause = $e['cause'];
                $next = $e['next'] ?? [];
                $own = $actor === $side || ($state->logistics()['convoys'][$actor]['side'] ?? null) === $side || str_starts_with($actor, "convoy:$side:")
                    || ($state->air()['squadrons'][$actor]['side'] ?? null) === $side;
                if ($cause === 'port_captured') {
                    $gains += (int) $own;
                    $disrupted = $disrupted || ($e['prev']['side'] ?? null) === $side;
                }
                if ($own && $cause === 'convoy_move') {
                    $rear = true;
                }
                if ($own && ($cause === 'salt_marsh_abandonment' || preg_match('/convoy.*(lost|abandon|destroy|bomb)/', (string) $cause))) {
                    $disrupted = true;
                }
                // The engine logs aircraft names, not sides, in public air-to-air results.
                if ($cause === 'air_to_air_combat'
                    && preg_match('/Air combat \(\d+x (.+?) vs \d+x (.+?), diff/', $e['summary'], $planes)) {
                    $att = array_keys($aircraft[$planes[1]] ?? []);
                    $def = array_keys($aircraft[$planes[2]] ?? []);
                    if (count($att) === 1 && count($def) === 1 && $att !== $def) {
                        $difference = ($next['defender_losses'] ?? 0) - ($next['attacker_losses'] ?? 0);
                        $air = $air || ($att[0] === $side ? $difference > 0 : $difference < 0);
                    }
                }
                if ($own && $cause === 'air_bombardment' && ($next['result'] ?? 0) > 0) {
                    $air = true;
                }
                $elim = $cause === 'unit_eliminated' || ($next['status'] ?? '') === 'surrendered';
                if ($e['category'] !== 'combat') {
                    // Logistics and minefield losses are private to the victim.
                    $victim = $e['payload']['unit_id'] ?? $actor;
                    if (!$elim || ($state->units()[$victim]['side'] ?? null) !== $side) {
                        continue;
                    }
                    $own = false;
                } elseif (!in_array($actor, ['axis', 'cw'], true)) {
                    continue;
                }
                $lost = (int) ($next[$own ? 'att_points_lost' : 'def_points_lost'] ?? 0);
                if (!$own && isset($e['payload']['target_hex']) && is_numeric($next['losses'] ?? null)) {
                    $lost += (int) $next['losses'];
                }
                $damage += $lost;
                $losses += (int) ($elim && !$own);
                $kills += (int) ($elim && $own);
                if (!$elim && $lost < 3) {
                    continue;
                }
                preg_match('/\b[A-E]\d{4}\b/', $e['summary'], $match);
                $hex = $e['payload']['hex'] ?? $e['payload']['target_hex'] ?? $e['prev']['hex'] ?? $match[0] ?? null;
                if (!$hex || !$this->data->mapGraph()->hasHex($hex)) {
                    continue;
                }
                $sectors[$hex] ??= [0, 0, 0];
                $sectors[$hex][0] += $lost;
                $sectors[$hex][$own ? 2 : 1] += (int) $elim;
            }
            foreach ($sectors as $hex => [$sp, $dead, $enemy]) {
                if ($dead || $sp) {
                    $this->store->recordSectorThreat($cid, $side, $hex, 10 * $dead + $sp, $dead, $enemy, $turn, "Lost $sp SP and $dead units");
                }
            }
            $score = fn ($role, $delta, $reason) => $this->store->updateAiCredibility($cid, $side, $role, $delta, $delta > 0, $reason);
            $thirst = $friendly['dehydrated_units'] - $prediction['dehydrated'];
            if ($prediction['warning'] && ($thirst > 0 || $friendly['low_fuel_units'] > $prediction['fuel'])) {
                $score('logistics', 6, 'Supply warning confirmed');
            } elseif (!$prediction['warning'] && $thirst >= 2) {
                $score('logistics', -5, 'Missed dehydration spike');
            }
            if ($prediction['offensive'] && ($kills || $gains)) {
                $score('frontline', 6, 'Offensive gained a port or eliminated opposition');
            } elseif ($prediction['offensive'] && ($losses >= 2 || $damage >= 6)) {
                $score('frontline', -5, 'Costly attack without gains');
            }
            if ($prediction['support'] && $air) {
                $score('air', 4, 'Air combat won or bombardment hit');
            }
            if ($rear && !$disrupted) {
                $score('rear', 3, 'Convoys moved without disruption');
            }
        }
    }
}
