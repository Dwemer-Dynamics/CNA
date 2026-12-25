<?php
declare(strict_types=1);

namespace CNA\Api;

use CNA\App\CampaignStore;
use CNA\AI\CommanderProfiles;
use CNA\App\Config;
use CNA\Data\DataLoader;
use CNA\Engine\AirEngine;
use CNA\Engine\CommandDispatcher;
use CNA\Engine\FogOfWar;
use CNA\Engine\GameState;
use CNA\Engine\SequenceOfPlay;
use CNA\Engine\TurnDriver;
use InvalidArgumentException;
use OutOfBoundsException;

/**
 * Campaign lifecycle, FoW-filtered state view, phase stepping, autonomous worker control,
 * and Spectator/Takeover/Player switching (with automatic FoW-taint branching).
 */
final class CampaignApi
{
    public const VALID_MODES = ['spectator', 'takeover', 'player'];
    public const VALID_SIDES = ['axis', 'cw'];

    private FogOfWar $fow;
    private TurnDriver $turnDriver;
    private ?object $simulationRunner;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly CampaignStore $store,
        private readonly DataLoader $data,
        private readonly array $config = [],
        ?FogOfWar $fow = null,
        ?TurnDriver $turnDriver = null,
        ?object $simulationRunner = null
    ) {
        $this->fow = $fow ?? new FogOfWar();
        $this->turnDriver = $turnDriver ?? new TurnDriver();
        $this->simulationRunner = $simulationRunner;
    }

    /**
     * Lists saved campaigns enriched with calendar date and phase label.
     *
     * @return array<string, mixed>
     */
    public function list(int $limit = 100): array
    {
        $calendar = $this->data->table('calendar');
        $campaigns = $this->store->listCampaigns($limit);

        foreach ($campaigns as &$c) {
            $cal = SequenceOfPlay::calendarForTurn($calendar, (int) ($c['turn'] ?? 1));
            $c['calendar'] = $cal;
            $c['date'] = $cal['label'];
            $c['phase_label'] = SequenceOfPlay::phaseLabel((string) ($c['phase'] ?? ''));
        }
        unset($c);

        return [
            'count' => count($campaigns),
            'campaigns' => $campaigns,
        ];
    }

    /**
     * Initializes a new campaign from a canonical scenario, creates its initial checkpoint,
     * persists to PostgreSQL, and returns the initial CampaignView payload.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Campaign name must be 1-120 characters.');
        }

        $scenarioId = trim((string) ($payload['scenario_id'] ?? 'scenario:grazianis-offensive'));
        try {
            $scenarioMeta = $this->data->scenario($scenarioId, false);
        } catch (\Throwable $e) {
            throw new InvalidArgumentException("Unknown scenario_id: '{$scenarioId}'.", 0, $e);
        }
        $canonicalScenarioId = (string) ($scenarioMeta['id'] ?? $scenarioId);

        $mode = strtolower(trim((string) ($payload['mode'] ?? 'spectator')));
        if (!in_array($mode, self::VALID_MODES, true)) {
            throw new InvalidArgumentException('Invalid mode. Allowed: ' . implode(', ', self::VALID_MODES));
        }

        $humanSide = isset($payload['human_side']) && is_string($payload['human_side']) && trim($payload['human_side']) !== ''
            ? strtolower(trim($payload['human_side']))
            : null;
        if ($humanSide !== null && !in_array($humanSide, self::VALID_SIDES, true)) {
            throw new InvalidArgumentException("Invalid human_side: '{$humanSide}'. Must be 'axis', 'cw', or null.");
        }
        if ($mode === 'spectator') {
            $humanSide = null;
        } elseif ($humanSide === null) {
            throw new InvalidArgumentException("Mode '{$mode}' requires human_side ('axis' or 'cw').");
        }

        $humanRoles = self::validateRoles(
            is_array($payload['human_roles'] ?? null) ? $payload['human_roles'] : null,
            $humanSide !== null
        );

        $seed = isset($payload['seed']) && is_numeric($payload['seed'])
            ? (int) $payload['seed']
            : random_int(1, 2147483647);

        $rawOpts = is_array($payload['rules_options'] ?? null) ? $payload['rules_options'] : [];
        $rulesOptions = [
            'full_logistics' => array_key_exists('full_logistics', $rawOpts) ? (bool) $rawOpts['full_logistics'] : true,
            'full_air' => array_key_exists('full_air', $rawOpts) ? (bool) $rawOpts['full_air'] : true,
            'pasta_rule' => array_key_exists('pasta_rule', $rawOpts) ? (bool) $rawOpts['pasta_rule'] : true,
        ];

        $aiConfig = is_array($payload['ai_config'] ?? null) ? $payload['ai_config'] : [];
        $speedMs = max(100, min(60000, (int) ($payload['speed_ms'] ?? ($this->config['worker']['default_speed_ms'] ?? 1500))));

        $campaignId = CampaignStore::generateId();
        $state = GameState::fromScenario($this->data, $canonicalScenarioId, [
            'campaign_id' => $campaignId,
            'mode' => $mode,
            'human_side' => $humanSide,
            'human_roles' => $humanRoles,
            'seed' => $seed,
            'rules_options' => $rulesOptions,
        ]);

        // Ensure fixed air facilities are populated for air ops
        (new AirEngine())->initFixedAirFacilities($state, $this->data);
        FogOfWar::refreshSpotting($state, $this->data->mapGraph());

        $roster = CommanderProfiles::historicalDefaults();
        if (($payload['randomize_commanders'] ?? false) === true) {
            $roster = CommanderProfiles::randomizeAll($seed);
        } else {
            $source = $payload['commander_roster'] ?? $this->config['llm']['commanders'] ?? [];
            foreach ($roster as $army => $roles) {
                foreach ($roles as $role => $fallback) {
                    $profile = $source[$army][$role] ?? [];
                    $roster[$army][$role] = CommanderProfiles::sanitizeProfile(is_array($profile) ? $profile : [], $fallback);
                }
            }
        }
        $initEvents = $state->drainEvents();
        $this->store->createCampaign([
            'id' => $campaignId,
            'name' => $name,
            'scenario_id' => $canonicalScenarioId,
            'mode' => $mode,
            'human_side' => $humanSide,
            'human_roles' => $humanRoles,
            'fow_tainted' => false,
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
            'phase' => $state->phase(),
            'status' => 'paused',
            'auto_run' => false,
            'speed_ms' => $speedMs,
            'seed' => $seed,
            'state' => $state->toArray(),
            'ai_config' => $aiConfig,
            'commander_roster' => $roster,
        ]);

        if ($initEvents !== []) {
            $this->store->appendEvents($campaignId, $initEvents);
        }

        return $this->state($campaignId, 'auto');
    }

    /**
     * Returns FoW-filtered GameState + campaign summary + legal commands + legal actions summary
     * + recent events + active directives + calendar date.
     *
     * @return array<string, mixed>
     */
    public function state(string $campaignId, string $perspective = 'auto', int $recentEventsLimit = 50): array
    {
        $campaign = $this->store->getCampaign($campaignId, true);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $rawState = $campaign['state'];
        $summary = $campaign;
        unset($summary['state']);

        $effectivePerspective = self::resolvePerspective($summary, $perspective);
        $state = GameState::fromArray($rawState);
        $filteredState = $this->fow->filter($state, $effectivePerspective, $this->data->mapGraph());

        $calendar = SequenceOfPlay::calendarForTurn($this->data->table('calendar'), $state->turn());
        $phase = $state->phase();
        $legalCommands = CommandDispatcher::legalCommandsForPhase($phase);

        $seq = (int) ($summary['seq'] ?? 0);
        $recentEventsLimit = max(1, min($recentEventsLimit, 200));
        $afterSeq = max(0, $seq - $recentEventsLimit);
        $recentEvents = $this->store->listEvents($campaignId, $afterSeq, $recentEventsLimit);
        if ($effectivePerspective !== 'spectator') {
            $recentEvents = $this->fow->filterEvents($recentEvents, $state, $effectivePerspective);
        }

        $directiveSide = $effectivePerspective === 'spectator' ? null : $effectivePerspective;
        $directives = $this->store->listDirectives($campaignId, $directiveSide, true);

        ReplayApi::filterMetadata($summary, $effectivePerspective);
        $overlays = (new ReplayApi($this->store, $this->data, $this->fow))->overlays(
            $campaignId, $seq, $state, $effectivePerspective, $filteredState);
        $summary['calendar'] = $calendar;
        $summary['date'] = $calendar['label'];
        $summary['phase_label'] = SequenceOfPlay::phaseLabel($phase);

        return [
            'campaign' => $summary,
            'war_room_overlays' => $overlays,
            'state' => $filteredState,
            'perspective' => $effectivePerspective,
            'calendar' => $calendar,
            'phase_label' => SequenceOfPlay::phaseLabel($phase),
            'phase_rule_ref' => SequenceOfPlay::phaseRuleRef($phase),
            'phase_spi_letter' => SequenceOfPlay::phaseSpiLetter($phase),
            'legal_commands' => $legalCommands,
            'legal_actions_summary' => $this->buildLegalActionsSummary($filteredState, $legalCommands, $effectivePerspective),
            'events' => $recentEvents,
            'directives' => $directives,
        ];
    }

    /**
     * Advances 1..N phases synchronously via CNA\AI\SimulationRunner (or TurnDriver fallback)
     * and returns the updated CampaignView along with step telemetry.
     *
     * @return array<string, mixed>
     */
    public function step(string $campaignId, int $count = 1): array
    {
        $campaign = $this->store->getCampaign($campaignId, true);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $steps = max(1, min($count, 20));
        $runner = $this->resolveSimulationRunner();

        if ($runner !== null) {
            $stepResult = $this->invokeSimulationRunner($runner, $campaignId, $steps);
            $view = $this->state($campaignId, 'auto');
            $view['steps_executed'] = (int) ($stepResult['steps_executed'] ?? $steps);
            $view['emitted_events'] = is_array($stepResult['events'] ?? null) ? $stepResult['events'] : [];
            $view['ai_messages'] = is_array($stepResult['ai_messages'] ?? null) ? $stepResult['ai_messages'] : [];
            if ($view['perspective'] !== 'spectator') {
                $view['emitted_events'] = $this->fow->filterEvents($view['emitted_events'],
                    GameState::fromArray($view['state']), $view['perspective']);
                $view['ai_messages'] = array_values(array_filter($view['ai_messages'],
                    static fn ($message) => ($message['side'] ?? '') === $view['perspective']));
            }
            $view['runner'] = 'simulation_runner';
            return $view;
        }

        // Engine-only fallback when lib/AI/SimulationRunner.php is not yet loaded
        $state = GameState::fromArray($campaign['state']);
        $allEmitted = [];
        $executed = 0;

        for ($i = 0; $i < $steps; $i++) {
            if (($state->victory()['status'] ?? 'ongoing') !== 'ongoing') {
                break;
            }

            $prevTurn = $state->turn();
            $prevOpstage = $state->opstage();
            $stepEvents = [];

            if ($state->phase() === SequenceOfPlay::OP_INITIATIVE) {
                $stepEvents = array_merge($stepEvents, $this->turnDriver->resolveInitiative($state, $this->data));
            }

            $adv = $this->turnDriver->advancePhase($state, $this->data, true);
            $stepEvents = array_merge($stepEvents, $adv['events']);
            $drained = $state->drainEvents();
            if ($drained !== []) {
                $stepEvents = array_merge($stepEvents, $drained);
            }

            $checkpoint = null;
            if ($state->turn() !== $prevTurn) {
                $cal = SequenceOfPlay::calendarForTurn($this->data->table('calendar'), $state->turn());
                $checkpoint = [
                    'kind' => 'auto_turn',
                    'label' => sprintf('GT %d (%s) Start', $state->turn(), $cal['label']),
                ];
            } elseif ($state->opstage() !== $prevOpstage) {
                $checkpoint = [
                    'kind' => 'auto_opstage',
                    'label' => sprintf('GT %d OpStage %d Start', $state->turn(), $state->opstage()),
                ];
            }

            $this->store->saveCampaignState($campaignId, $state->toArray(), $stepEvents, $checkpoint);
            $allEmitted = array_merge($allEmitted, $stepEvents);
            $executed++;
        }

        $view = $this->state($campaignId, 'auto');
        $view['steps_executed'] = $executed;
        $view['emitted_events'] = $allEmitted;
        $view['ai_messages'] = [];
        $view['runner'] = 'turn_driver_fallback';
        return $view;
    }

    /**
     * Toggles autonomous background worker execution (`auto_run` / `running`), `speed_ms`,
     * and optional pause flags (`pause_on_combat`, `pause_on_turn`, `pause_on_human_phase`).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function control(string $campaignId, array $payload): array
    {
        $campaign = $this->store->getCampaign($campaignId, false);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $fields = [];
        if (array_key_exists('running', $payload) || array_key_exists('auto_run', $payload)) {
            $running = (bool) ($payload['running'] ?? $payload['auto_run']);
            if ($running && ($campaign['status'] ?? '') === 'finished') {
                throw new InvalidArgumentException('Cannot resume auto-run on a finished campaign.');
            }
            $fields['auto_run'] = $running;
            $fields['status'] = $running ? 'running' : 'paused';
        }

        if (array_key_exists('speed_ms', $payload)) {
            if (!is_numeric($payload['speed_ms'])) {
                throw new InvalidArgumentException('speed_ms must be an integer between 100 and 60000.');
            }
            $fields['speed_ms'] = max(100, min(60000, (int) $payload['speed_ms']));
        }

        $aiConfig = is_array($campaign['ai_config'] ?? null) ? $campaign['ai_config'] : [];
        $controlFlags = is_array($aiConfig['control'] ?? null) ? $aiConfig['control'] : [];
        $flagsChanged = false;
        foreach (['pause_on_combat', 'pause_on_turn', 'pause_on_human_phase'] as $flag) {
            if (array_key_exists($flag, $payload)) {
                $controlFlags[$flag] = (bool) $payload[$flag];
                $flagsChanged = true;
            }
        }
        if ($flagsChanged) {
            $aiConfig['control'] = $controlFlags;
            $fields['ai_config'] = $aiConfig;
        }

        $updated = $fields !== []
            ? $this->store->updateControl($campaignId, $fields)
            : $campaign;

        ReplayApi::filterMetadata($updated, self::resolvePerspective($updated, 'auto'));
        return [
            'campaign' => $updated,
            'control' => [
                'running' => (bool) ($updated['auto_run'] ?? false),
                'status' => (string) ($updated['status'] ?? 'paused'),
                'speed_ms' => (int) ($updated['speed_ms'] ?? 1500),
                'pause_on_combat' => (bool) ($updated['ai_config']['control']['pause_on_combat'] ?? false),
                'pause_on_turn' => (bool) ($updated['ai_config']['control']['pause_on_turn'] ?? false),
                'pause_on_human_phase' => (bool) ($updated['ai_config']['control']['pause_on_human_phase'] ?? true),
            ],
        ];
    }

    /**
     * Switches control between Spectator, Takeover, and Player modes safely.
     * Automatically forks a labelled campaign branch when transitioning from omniscient
     * spectating into human control (FoW tainted) unless create_branch is explicitly false.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function takeover(string $campaignId, array $payload): array
    {
        $campaign = $this->store->getCampaign($campaignId, false);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $newMode = strtolower(trim((string) ($payload['mode'] ?? 'takeover')));
        if (!in_array($newMode, self::VALID_MODES, true)) {
            throw new InvalidArgumentException('Invalid mode. Allowed: ' . implode(', ', self::VALID_MODES));
        }

        $newSide = array_key_exists('human_side', $payload)
            ? (is_string($payload['human_side']) && trim($payload['human_side']) !== '' ? strtolower(trim($payload['human_side'])) : null)
            : (isset($campaign['human_side']) && is_string($campaign['human_side']) ? $campaign['human_side'] : null);

        if ($newMode === 'spectator') {
            $newSide = null;
        } else {
            if ($newSide === null || !in_array($newSide, self::VALID_SIDES, true)) {
                throw new InvalidArgumentException("Mode '{$newMode}' requires human_side ('axis' or 'cw').");
            }
        }

        $newRoles = self::validateRoles(
            is_array($payload['human_roles'] ?? null) ? $payload['human_roles'] : null,
            $newSide !== null
        );

        $wasSpectator = (string) ($campaign['mode'] ?? 'spectator') === 'spectator';
        $alreadyTainted = (bool) ($campaign['fow_tainted'] ?? false);
        $becomesTainted = $alreadyTainted || ($wasSpectator && $newMode !== 'spectator');

        $explicitBranch = array_key_exists('create_branch', $payload) ? (bool) $payload['create_branch'] : null;
        $shouldBranch = $explicitBranch ?? ($wasSpectator && $newMode !== 'spectator');

        if ($shouldBranch) {
            $branchLabel = isset($payload['branch_name']) && is_string($payload['branch_name']) && trim($payload['branch_name']) !== ''
                ? trim($payload['branch_name'])
                : sprintf(
                    '%s [%s Takeover GT%d/%d%s]',
                    (string) $campaign['name'],
                    strtoupper((string) ($newSide ?? 'Spectator')),
                    (int) $campaign['turn'],
                    (int) $campaign['opstage'],
                    $becomesTainted ? ' · FoW-Tainted' : ''
                );

            $branched = $this->store->branchCurrent($campaignId, $branchLabel, [
                'mode' => $newMode,
                'human_side' => $newSide,
                'human_roles' => $newRoles,
                'fow_tainted' => $becomesTainted,
            ]);

            $targetId = (string) $branched['id'];
            $this->store->appendEvents($targetId, [[
                'turn' => (int) $branched['turn'],
                'opstage' => (int) $branched['opstage'],
                'phase' => (string) $branched['phase'],
                'category' => 'system',
                'actor' => $newSide ?? 'spectator',
                'summary' => sprintf(
                    'Branched for %s mode (%s)%s.',
                    $newMode,
                    $newSide ?? 'omniscient',
                    $becomesTainted ? ' [FoW tainted after spectating]' : ''
                ),
                'cause' => 'campaign_takeover',
                'prev' => ['mode' => $campaign['mode'], 'human_side' => $campaign['human_side']],
                'next' => ['mode' => $newMode, 'human_side' => $newSide, 'fow_tainted' => $becomesTainted],
            ]]);

            $view = $this->state($targetId, 'auto');
            $view['branched'] = true;
            $view['parent_campaign_id'] = $campaignId;
            return $view;
        }

        $updateFields = [
            'mode' => $newMode,
            'human_side' => $newSide,
            'human_roles' => $newRoles,
            'fow_tainted' => $becomesTainted,
        ];
        if ($newMode !== 'spectator') {
            $updateFields['auto_run'] = false;
            $updateFields['status'] = 'paused';
        }
        $this->store->updateControl($campaignId, $updateFields);
        $this->store->appendEvents($campaignId, [[
            'turn' => (int) $campaign['turn'],
            'opstage' => (int) $campaign['opstage'],
            'phase' => (string) $campaign['phase'],
            'category' => 'system',
            'actor' => $newSide ?? 'spectator',
            'summary' => sprintf(
                'Switched control to %s mode (%s)%s.',
                $newMode,
                $newSide ?? 'omniscient',
                $becomesTainted ? ' [FoW tainted]' : ''
            ),
            'cause' => 'campaign_takeover',
            'prev' => ['mode' => $campaign['mode'], 'human_side' => $campaign['human_side']],
            'next' => ['mode' => $newMode, 'human_side' => $newSide, 'fow_tainted' => $becomesTainted],
        ]]);

        $view = $this->state($campaignId, 'auto');
        $view['branched'] = false;
        $view['parent_campaign_id'] = $campaign['parent_campaign_id'] ?? null;
        return $view;
    }

    /**
     * @param array<string, mixed> $filteredState
     * @param string[] $legalCommands
     * @return array<string, mixed>
     */
    private function buildLegalActionsSummary(array $filteredState, array $legalCommands, string $perspective): array
    {
        $focusSide = $perspective !== 'spectator'
            ? $perspective
            : (is_string($filteredState['active_side'] ?? null) ? (string) $filteredState['active_side'] : null);

        $activeUnits = 0;
        $unitsWithCp = 0;
        foreach (($filteredState['units'] ?? []) as $u) {
            if ($focusSide !== null && ($u['side'] ?? '') !== $focusSide) {
                continue;
            }
            if (($u['status'] ?? '') !== 'active' || empty($u['hex'])) {
                continue;
            }
            $activeUnits++;
            $cpaBase = (float) ($u['cpa_base'] ?? 0);
            $cpaUsed = (float) ($u['cpa_used'] ?? 0);
            if ($cpaBase > $cpaUsed) {
                $unitsWithCp++;
            }
        }

        $readySquadrons = 0;
        foreach (($filteredState['air']['squadrons'] ?? []) as $sq) {
            if ($focusSide !== null && ($sq['side'] ?? '') !== $focusSide) {
                continue;
            }
            if ((int) ($sq['ready'] ?? 0) > 0 && empty($sq['mission'])) {
                $readySquadrons++;
            }
        }

        $convoys = 0;
        foreach (($filteredState['logistics']['convoys'] ?? []) as $c) {
            if ($focusSide !== null && ($c['side'] ?? '') !== $focusSide) {
                continue;
            }
            $convoys++;
        }

        return [
            'focus_side' => $focusSide,
            'active_side' => $filteredState['active_side'] ?? null,
            'commands' => $legalCommands,
            'active_units' => $activeUnits,
            'units_with_remaining_cp' => $unitsWithCp,
            'ready_squadrons' => $readySquadrons,
            'convoys' => $convoys,
            'can_move' => in_array('move_unit', $legalCommands, true),
            'can_combat' => in_array('attack_close_assault', $legalCommands, true),
            'can_air' => in_array('assign_air_mission', $legalCommands, true),
            'can_logistics' => in_array('convoy_move', $legalCommands, true) || in_array('rail_transport', $legalCommands, true),
        ];
    }

    /**
     * Resolves or instantiates CNA\AI\SimulationRunner without hard compile-time coupling.
     */
    private function resolveSimulationRunner(): ?object
    {
        if ($this->simulationRunner !== null) {
            return $this->simulationRunner;
        }
        $class = 'CNA\\AI\\SimulationRunner';
        if (!class_exists($class)) {
            return null;
        }

        $ref = new \ReflectionClass($class);
        $ctor = $ref->getConstructor();
        if ($ctor === null || $ctor->getNumberOfRequiredParameters() === 0) {
            return $ref->newInstance();
        }

        $args = [];
        foreach ($ctor->getParameters() as $param) {
            $type = $param->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : null;
            $pName = strtolower($param->getName());

            if ($typeName === DataLoader::class || $pName === 'data' || $pName === 'dataloader') {
                $args[] = $this->data;
            } elseif ($typeName === CampaignStore::class || $pName === 'store' || $pName === 'campaignstore') {
                $args[] = $this->store;
            } elseif ($typeName === 'array' || $pName === 'config') {
                $args[] = $this->config;
            } elseif ($typeName === TurnDriver::class) {
                $args[] = $this->turnDriver;
            } elseif ($typeName === FogOfWar::class) {
                $args[] = $this->fow;
            } elseif ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } elseif ($param->allowsNull()) {
                $args[] = null;
            } else {
                return null;
            }
        }

        return $ref->newInstanceArgs($args);
    }

    /**
     * Invokes SimulationRunner cleanly across expected method signatures (`stepPhases`, `stepCampaign`, `step`).
     *
     * @return array<string, mixed>
     */
    private function invokeSimulationRunner(object $runner, string $campaignId, int $steps): array
    {
        if (method_exists($runner, 'stepPhases')) {
            $campaign = $this->store->getCampaign($campaignId, true);
            if ($campaign === null) {
                throw new OutOfBoundsException("Campaign not found: {$campaignId}");
            }
            $state = GameState::fromArray($campaign['state']);
            $res = $runner->stepPhases($state, $steps, $campaignId, [
                'ai_config' => is_array($campaign['ai_config'] ?? null) ? $campaign['ai_config'] : [],
            ]);
            if (is_array($res)) {
                return [
                    'steps_executed' => (int) ($res['steps_completed'] ?? $res['steps_executed'] ?? 0),
                    'paused_for_human' => (bool) ($res['paused_for_human'] ?? false),
                    'waiting_role' => $res['waiting_role'] ?? null,
                    'waiting_side' => $res['waiting_side'] ?? null,
                    'events' => is_array($res['events'] ?? null) ? $res['events'] : [],
                    'ai_messages' => is_array($res['messages'] ?? null) ? $res['messages'] : [],
                ];
            }
        }

        if (method_exists($runner, 'stepCampaign')) {
            $res = $runner->stepCampaign($campaignId, $steps);
            return is_array($res) ? $res : ['steps_executed' => $steps];
        }

        if (method_exists($runner, 'step')) {
            $ref = new \ReflectionMethod($runner, 'step');
            $firstParam = $ref->getParameters()[0] ?? null;
            $firstType = $firstParam?->getType();
            $firstTypeName = $firstType instanceof \ReflectionNamedType ? $firstType->getName() : null;

            if ($firstTypeName === 'string' || ($firstParam !== null && str_contains(strtolower($firstParam->getName()), 'campaign'))) {
                $res = $runner->step($campaignId, $steps);
                return is_array($res) ? $res : ['steps_executed' => $steps];
            }

            // State-based step(GameState $state, ...) signature
            $campaign = $this->store->getCampaign($campaignId, true);
            if ($campaign === null) {
                throw new OutOfBoundsException("Campaign not found: {$campaignId}");
            }
            $state = GameState::fromArray($campaign['state']);
            $allEvents = [];
            $allMsgs = [];
            $executed = 0;

            for ($i = 0; $i < $steps; $i++) {
                if (($state->victory()['status'] ?? 'ongoing') !== 'ongoing') {
                    break;
                }
                $prevTurn = $state->turn();
                $prevOpstage = $state->opstage();

                $res = $runner->step($state);
                $stepEvents = is_array($res['events'] ?? null) ? $res['events'] : $state->drainEvents();
                $stepMsgs = is_array($res['ai_messages'] ?? null) ? $res['ai_messages'] : (is_array($res['messages'] ?? null) ? $res['messages'] : []);

                $checkpoint = null;
                if ($state->turn() !== $prevTurn) {
                    $cal = SequenceOfPlay::calendarForTurn($this->data->table('calendar'), $state->turn());
                    $checkpoint = ['kind' => 'auto_turn', 'label' => sprintf('GT %d (%s) Start', $state->turn(), $cal['label'])];
                } elseif ($state->opstage() !== $prevOpstage) {
                    $checkpoint = ['kind' => 'auto_opstage', 'label' => sprintf('GT %d OpStage %d Start', $state->turn(), $state->opstage())];
                }

                $saved = $this->store->saveCampaignState($campaignId, $state->toArray(), $stepEvents, $checkpoint);
                foreach ($stepMsgs as $m) {
                    if (is_array($m)) {
                        $m['seq'] = $m['seq'] ?? $saved['seq'];
                        $m['turn'] = $m['turn'] ?? $state->turn();
                        $m['opstage'] = $m['opstage'] ?? $state->opstage();
                        $m['phase'] = $m['phase'] ?? $state->phase();
                        $allMsgs[] = $this->store->addAiMessage($campaignId, $m);
                    }
                }
                if (isset($res['directives']) && is_array($res['directives'])) {
                    foreach ($res['directives'] as $d) {
                        if (is_array($d)) {
                            $this->store->addDirective($campaignId, $d);
                        }
                    }
                }
                $allEvents = array_merge($allEvents, $stepEvents);
                $executed++;
            }

            return [
                'steps_executed' => $executed,
                'events' => $allEvents,
                'ai_messages' => $allMsgs,
            ];
        }

        return ['steps_executed' => 0, 'events' => [], 'ai_messages' => []];
    }

    /**
     * @param array<string, mixed> $campaign
     */
    private static function resolvePerspective(array $campaign, string $requested): string
    {
        $req = strtolower(trim($requested));
        if (!in_array($req, ['auto', 'spectator', 'axis', 'cw'], true)) {
            throw new InvalidArgumentException("Invalid perspective: '{$requested}'.");
        }

        $mode = (string) ($campaign['mode'] ?? 'spectator');
        $humanSide = isset($campaign['human_side']) && is_string($campaign['human_side']) ? $campaign['human_side'] : null;

        // Strict Fog of War enforcement in player mode
        if ($mode === 'player' && $humanSide !== null) {
            return $humanSide;
        }
        if ($req === 'auto') {
            return ($mode === 'spectator' || $humanSide === null) ? 'spectator' : $humanSide;
        }
        return $req;
    }

    /**
     * @param array<int, mixed>|null $roles
     * @return string[]
     */
    private static function validateRoles(?array $roles, bool $hasHuman): array
    {
        if (!$hasHuman) {
            return [];
        }
        if ($roles === null || $roles === []) {
            return Config::STAFF_ROLES;
        }
        $clean = [];
        foreach ($roles as $r) {
            $role = strtolower(trim((string) $r));
            if (!in_array($role, Config::STAFF_ROLES, true)) {
                throw new InvalidArgumentException("Invalid staff role: '{$role}'. Allowed: " . implode(', ', Config::STAFF_ROLES));
            }
            $clean[$role] = true;
        }
        return array_keys($clean);
    }
}
