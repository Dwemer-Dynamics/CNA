<?php
declare(strict_types=1);

namespace CNA\Api;

use CNA\App\CampaignStore;
use CNA\App\Database;
use CNA\Data\DataLoader;
use CNA\Engine\FogOfWar;
use CNA\Engine\GameState;
use CNA\Engine\SequenceOfPlay;
use InvalidArgumentException;
use OutOfBoundsException;

/**
 * Causal audit log, replay timeline scrubbing, historical snapshot retrieval,
 * manual checkpoints, and campaign branching API.
 */
final class ReplayApi
{
    public const VALID_CATEGORIES = ['all', 'combat', 'movement', 'logistics', 'air', 'ai', 'system'];

    /** Assemble the war diary without returning full checkpoints or private staff payloads. */
    public function aarBooklet(string $campaignId, string $perspective = 'auto'): array
    {
        $campaign = $this->store->getCampaign($campaignId)
            ?? throw new OutOfBoundsException("Campaign not found: $campaignId");
        $view = self::resolvePerspective($campaign, strtolower(trim($perspective)) === 'both' ? 'spectator' : $perspective);
        $side = $view === 'spectator' ? null : $view;
        $telemetry = (new AiApi($this->store, $this->data, []))->telemetry($campaignId, $side);
        $db = $this->store->connection();
        $params = [$campaignId, $side];
        $victory = $campaign['state']['victory'] ?? [];
        $status = $victory['status'] ?? 'ongoing';

        // Keep the last checkpoint in each stage, with live VP taking precedence.
        $points = Database::fetchAll($db, "SELECT DISTINCT ON (turn, opstage) turn, opstage,
            state_json #>> '{victory,axis_vp}' AS axis_vp, state_json #>> '{victory,cw_vp}' AS cw_vp
            FROM cna_checkpoints WHERE campaign_id = $1 ORDER BY turn, opstage, seq DESC, id DESC", [$campaignId]);
        $points[] = ['turn' => $campaign['turn'], 'opstage' => $campaign['opstage']] + $victory;
        $timeline = [];
        foreach ($points as $point) {
            $timeline[$point['turn'] . ':' . $point['opstage']] = [
                'turn' => (int) $point['turn'], 'opstage' => (int) $point['opstage'],
                'axis_vp' => (float) ($point['axis_vp'] ?? 0), 'cw_vp' => (float) ($point['cw_vp'] ?? 0),
            ];
        }

        // Resolve unit, squadron and convoy actors as in FogOfWar::inferEventSide.
        $stats = Database::fetchOne($db, <<<'SQL'
            SELECT count(*) FILTER (WHERE category = 'combat') AS combats,
                count(*) FILTER (WHERE cause = 'barrage' OR summary LIKE 'Barrage on %') AS barrages,
                count(*) FILTER (WHERE cause = 'anti_armour' OR summary LIKE 'Anti-armour exchange%') AS anti_armour,
                count(*) FILTER (WHERE cause = 'close_assault' OR summary LIKE 'Close Assault%') AS close_assaults,
                count(*) FILTER (WHERE cause IN ('air_to_air_combat','dogfight')) AS dogfights,
                count(*) FILTER (WHERE cause IN ('assign_air_mission','air_mission')) AS air_missions,
                count(*) FILTER (WHERE cause = 'unit_eliminated') AS eliminations,
                count(*) FILTER (WHERE cause IN ('surrender','unit_surrendered') OR next_value->>'status' = 'surrendered'
                    OR next_value->>'surrendered' = 'true' OR summary LIKE '%surrendered on morale check%') AS surrenders,
                count(*) FILTER (WHERE cause IN ('water_dehydration','dehydration')) AS dehydrated,
                count(*) FILTER (WHERE cause IN ('italian_pasta_shortage','pasta_short')) AS pasta_short,
                count(*) FILTER (WHERE cause IN ('port_flip','port_captured')) AS port_flips,
                count(*) FILTER (WHERE cause = 'convoy_move') AS convoy_moves,
                count(*) FILTER (WHERE cause IN ('rail_unit_transport','rail_supply_transport','rail_run')) AS rail_runs,
                count(*) FILTER (WHERE cause LIKE 'rommel%') AS rommel_events
            FROM cna_events WHERE campaign_id = $1 AND ($2::text IS NULL
                OR (category = 'system' AND cause LIKE 'rommel%')
                OR CASE
                    WHEN actor ~* '^(axis|cw)(:|$)' THEN lower(split_part(actor, ':', 1))
                    WHEN actor ~* '^(convoy|dump):(axis|cw):' THEN lower(split_part(actor, ':', 2))
                    WHEN actor ~* '^(unit|sq):(de|it):' THEN 'axis'
                    WHEN actor ~* '^(unit|sq):cw:' THEN 'cw'
                    ELSE payload->>'side'
                END = $2)
            SQL, $params);

        $leaders = Database::fetchAll($db, 'SELECT side, role, score, hits, misses, last_reason
            FROM cna_ai_credibility WHERE campaign_id = $1 AND ($2::text IS NULL OR side = $2)
            ORDER BY score DESC, side, role', $params);
        foreach ($leaders as &$leader) {
            $leader['score'] = (float) $leader['score'];
            $leader['hits'] = (int) $leader['hits'];
            $leader['misses'] = (int) $leader['misses'];
        }
        unset($leader);

        $quotes = Database::fetchAll($db, 'WITH messages AS (' . AiApi::CALLS_SQL . '), ' . <<<'SQL'
            dispatches AS (
                SELECT *, bool_or(real_call) OVER () AS has_real,
                    trim(regexp_replace(content, '[[:space:]]+', ' ', 'g')) AS dispatch
                FROM messages WHERE content ~ '[^[:space:]]'
                    AND (kind IN ('directive','disagreement','sitrep','rebuttal') OR structured_json ? 'council_round')
            )
            SELECT turn, side, role, council_round AS round,
                coalesce(structured_json->>'commander_archetype', structured_json->>'archetype') AS archetype,
                structured_json->>'operation_name' AS operation_name, model,
                CASE WHEN length(dispatch) > 280 THEN left(dispatch, 279) || '…' ELSE dispatch END AS quote
            FROM dispatches WHERE real_call OR NOT has_real
            ORDER BY CASE WHEN council_round = '3' AND role = 'cinc' THEN 0
                          WHEN council_round = '2' THEN 1 ELSE 2 END, id DESC LIMIT 8
            SQL, $params);
        foreach ($quotes as &$quote) {
            $quote['turn'] = (int) $quote['turn'];
            $quote['round'] = (int) $quote['round'];
        }
        unset($quote);

        return [
            'campaign_id' => $campaignId, 'campaign_name' => $campaign['name'],
            'scenario_id' => $campaign['scenario_id'], 'mode' => $campaign['mode'], 'perspective' => $side ?? 'both',
            'turn' => $campaign['turn'], 'opstage' => $campaign['opstage'], 'phase' => $campaign['phase'],
            'status' => $status, 'victory' => [
                'axis_vp' => (float) ($victory['axis_vp'] ?? 0), 'cw_vp' => (float) ($victory['cw_vp'] ?? 0),
                'level' => $victory['level'] ?? null, 'status' => $status,
            ],
            'vp_timeline' => array_values($timeline), 'turning_points' => $this->store->turningPoints($campaignId, $side),
            'stats' => array_map('intval', $stats), 'credibility_leaderboard' => $leaders, 'council_quotes' => $quotes,
            'ai_summary' => [
                'total_llm_calls' => $telemetry['total_calls'], 'real_llm_calls' => $telemetry['real_llm_calls'],
                'rebuttals' => $telemetry['rebuttals_count'], 'jev_provider' => $telemetry['jev']['provider'],
                'jev_overrides' => $telemetry['jev']['override_count'], 'avg_jev_confidence' => $telemetry['jev']['avg_confidence'],
            ],
        ];
    }


    private FogOfWar $fow;

    public function __construct(
        private readonly CampaignStore $store,
        private readonly DataLoader $data,
        ?FogOfWar $fow = null
    ) {
        $this->fow = $fow ?? new FogOfWar();
    }

    /**
     * Paginated causal audit log with optional category filtering.
     *
     * @return array<string, mixed>
     */
    public function events(
        string $campaignId,
        int $afterSeq = 0,
        int $limit = 100,
        ?string $category = null,
        string $perspective = 'auto'
    ): array {
        $campaign = $this->store->getCampaign($campaignId, true);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $cat = ($category === null || $category === '') ? 'all' : strtolower(trim($category));
        if (!in_array($cat, self::VALID_CATEGORIES, true)) {
            throw new InvalidArgumentException('Invalid event category. Allowed: ' . implode(', ', self::VALID_CATEGORIES));
        }

        $afterSeq = max(0, $afterSeq);
        $limit = max(1, min($limit, 500));
        $rawEvents = $this->store->listEvents($campaignId, $afterSeq, $limit, $cat === 'all' ? null : $cat);

        $lastSeq = $afterSeq;
        if ($rawEvents !== []) {
            $last = $rawEvents[count($rawEvents) - 1];
            $lastSeq = (int) ($last['seq'] ?? $afterSeq);
        }
        $totalSeq = (int) ($campaign['seq'] ?? 0);

        $effectivePerspective = self::resolvePerspective($campaign, $perspective);
        $events = $rawEvents;
        if ($effectivePerspective !== 'spectator' && isset($campaign['state']) && is_array($campaign['state'])) {
            $state = GameState::fromArray($campaign['state']);
            $events = $this->fow->filterEvents($rawEvents, $state, $effectivePerspective);
        }

        return [
            'campaign_id' => $campaignId,
            'perspective' => $effectivePerspective,
            'category' => $cat,
            'after_seq' => $afterSeq,
            'last_seq' => $lastSeq,
            'total_seq' => $totalSeq,
            'has_more' => $lastSeq < $totalSeq && count($rawEvents) >= $limit,
            'count' => count($events),
            'events' => $events,
        ];
    }

    /**
     * Lists all checkpoints / turn snapshots for replay timeline scrubbing.
     *
     * @return array<string, mixed>
     */
    public function timeline(string $campaignId): array
    {
        $campaign = $this->store->getCampaign($campaignId, false);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $calendar = $this->data->table('calendar');
        $checkpoints = $this->store->listCheckpoints($campaignId);
        foreach ($checkpoints as &$cp) {
            $cal = SequenceOfPlay::calendarForTurn($calendar, (int) ($cp['turn'] ?? 1));
            $cp['date'] = $cal['label'];
            $cp['phase_label'] = SequenceOfPlay::phaseLabel((string) ($cp['phase'] ?? ''));
        }
        unset($cp);

        return [
            'campaign_id' => $campaignId,
            'turning_points' => $this->store->turningPoints($campaignId, $campaign['mode'] === 'player' ? $campaign['human_side'] : null),
            'current_seq' => (int) ($campaign['seq'] ?? 0),
            'count' => count($checkpoints),
            'checkpoints' => $checkpoints,
        ];
    }

    /**
     * Returns historical GameState at or immediately preceding checkpoint seq,
     * filtered for Fog of War according to campaign mode and requested perspective.
     *
     * @return array<string, mixed>
     */
    public function snapshot(string $campaignId, int $seq, string $perspective = 'auto'): array
    {
        $campaign = $this->store->getCampaign($campaignId, false);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $seq = max(0, $seq);
        $cp = $this->store->getCheckpointBySeq($campaignId, $seq);
        if ($cp === null || !isset($cp['state']) || !is_array($cp['state'])) {
            throw new OutOfBoundsException("No checkpoint found for campaign {$campaignId} at seq <= {$seq}.");
        }

        $effectivePerspective = self::resolvePerspective($campaign, $perspective);
        $state = GameState::fromArray($cp['state']);
        $filtered = $this->fow->filter($state, $effectivePerspective, $this->data->mapGraph());
        $cal = SequenceOfPlay::calendarForTurn($this->data->table('calendar'), $state->turn());

        $cpSeq = (int) ($cp['seq'] ?? 0);
        $cpId = (int) ($cp['id'] ?? 0);

        // Locate previous checkpoint seq so we can return the exact causal events & staff dispatches for this stage
        $prevSeq = 0;
        foreach ($this->store->listCheckpoints($campaignId) as $item) {
            $iId = (int) ($item['id'] ?? 0);
            $iSeq = (int) ($item['seq'] ?? 0);
            if ($iId === $cpId) {
                break;
            }
            if ($iSeq <= $cpSeq) {
                $prevSeq = $iSeq;
            }
        }

        $rawStageEvents = $this->collectEventsInRange($campaignId, $prevSeq, $cpSeq);
        $stageEvents = ($effectivePerspective !== 'spectator')
            ? $this->fow->filterEvents($rawStageEvents, $state, $effectivePerspective)
            : $rawStageEvents;

        $msgSideFilter = ($effectivePerspective === 'spectator') ? null : $effectivePerspective;
        $allMsgs = $this->store->listAiMessages($campaignId, $msgSideFilter, 500, null);
        $stageMessages = [];
        foreach ($allMsgs as $m) {
            $mSeq = (int) ($m['seq'] ?? 0);
            if ($prevSeq === 0) {
                if ($mSeq <= $cpSeq) {
                    $stageMessages[] = $m;
                }
            } elseif ($mSeq > $prevSeq && $mSeq <= $cpSeq) {
                $stageMessages[] = $m;
            }
        }

        $cpMeta = $cp;
        unset($cpMeta['state']);
        $cpMeta['date'] = $cal['label'];
        $cpMeta['phase_label'] = SequenceOfPlay::phaseLabel($state->phase());

        return [
            'campaign_id' => $campaignId,
            'requested_seq' => $seq,
            'prev_seq' => $prevSeq,
            'checkpoint' => $cpMeta,
            'perspective' => $effectivePerspective,
            'calendar' => $cal,
            'war_room_overlays' => $this->overlays($campaignId, $cpSeq, $state, $effectivePerspective, $filtered),
            'state' => $filtered,
            'stage_events' => $stageEvents,
            'stage_messages' => $stageMessages,
        ];
    }

    /**
     * Exports the full replay log for a campaign (timeline, causal events, AI staff messages,
     * and directives), strictly Fog-of-War filtered in player / side perspective modes.
     *
     * @return array<string, mixed>
     */
    public function exportFullLog(string $campaignId, string $perspective = 'auto'): array
    {
        $campaign = $this->store->getCampaign($campaignId, true);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $effectivePerspective = self::resolvePerspective($campaign, $perspective);
        $totalSeq = (int) ($campaign['seq'] ?? 0);

        $timelineData = $this->timeline($campaignId);
        $rawEvents = $this->collectEventsInRange($campaignId, 0, $totalSeq);
        $events = $rawEvents;
        if ($effectivePerspective !== 'spectator' && isset($campaign['state']) && is_array($campaign['state'])) {
            $state = GameState::fromArray($campaign['state']);
            $events = $this->fow->filterEvents($rawEvents, $state, $effectivePerspective);
        }

        $sideFilter = ($effectivePerspective === 'spectator') ? null : $effectivePerspective;
        $staffMessages = $this->store->listAiMessages($campaignId, $sideFilter, 500, null);
        $directives = $this->store->listDirectives($campaignId, $sideFilter, false);

        $campaignSummary = $campaign;
        unset($campaignSummary['state']);
        self::filterMetadata($campaignSummary, $effectivePerspective);

        return [
            'campaign' => $campaignSummary,
            'seed' => (int) ($campaign['seed'] ?? 0),
            'perspective' => $effectivePerspective,
            'exported_at' => gmdate('c'),
            'timeline' => $timelineData['checkpoints'],
            'events' => $events,
            'staff_messages' => $staffMessages,
            'directives' => $directives,
        ];
    }

    /**
     * Paginates CampaignStore::listEvents() to collect all events with `afterSeq < seq <= maxSeq`.
     *
     * @return list<array<string, mixed>>
     */
    private function collectEventsInRange(string $campaignId, int $afterSeq, int $maxSeq): array
    {
        if ($maxSeq <= $afterSeq) {
            return [];
        }
        $collected = [];
        $cursor = max(0, $afterSeq);
        while ($cursor < $maxSeq) {
            $batch = $this->store->listEvents($campaignId, $cursor, 1000, null);
            if ($batch === []) {
                break;
            }
            $reachedEnd = false;
            foreach ($batch as $ev) {
                $evSeq = (int) ($ev['seq'] ?? 0);
                if ($evSeq > $maxSeq) {
                    $reachedEnd = true;
                    break;
                }
                if ($evSeq > $afterSeq) {
                    $collected[] = $ev;
                }
                if ($evSeq > $cursor) {
                    $cursor = $evSeq;
                }
            }
            if ($reachedEnd || count($batch) < 1000) {
                break;
            }
        }
        return $collected;
    }

    /**
     * Creates a manual named save/checkpoint at the campaign's current seq.
     *
     * @return array<string, mixed>
     */
    public function createCheckpoint(string $campaignId, ?string $label = null, string $kind = 'manual'): array
    {
        $campaign = $this->store->getCampaign($campaignId, false);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $cleanLabel = $label !== null ? trim($label) : null;
        if ($cleanLabel === '') {
            $cleanLabel = sprintf('GT %d OpStage %d (%s)', (int) $campaign['turn'], (int) $campaign['opstage'], (string) $campaign['phase']);
        }

        $cp = $this->store->createCheckpoint($campaignId, $kind, $cleanLabel);
        $cal = SequenceOfPlay::calendarForTurn($this->data->table('calendar'), (int) ($cp['turn'] ?? 1));
        $cp['date'] = $cal['label'];
        $cp['phase_label'] = SequenceOfPlay::phaseLabel((string) ($cp['phase'] ?? ''));

        return [
            'campaign_id' => $campaignId,
            'checkpoint' => $cp,
        ];
    }

    /**
     * Forks a new independent campaign branch from a historical checkpoint.
     *
     * @return array<string, mixed>
     */
    public function branchFromCheckpoint(string $campaignId, int $checkpointId, string $name): array
    {
        $campaign = $this->store->getCampaign($campaignId, false);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }
        $cp = $this->store->getCheckpointById($campaignId, $checkpointId);
        if ($cp === null) {
            throw new OutOfBoundsException("Checkpoint {$checkpointId} not found for campaign {$campaignId}.");
        }

        $cleanName = trim($name);
        if ($cleanName === '') {
            $cleanName = $campaign['name'] . ' (Branch @ seq ' . (int) $cp['seq'] . ')';
        }

        $branched = $this->store->branchFromCheckpoint($campaignId, $checkpointId, $cleanName);
        $summary = $branched;
        unset($summary['state']);
        self::filterMetadata($summary, self::resolvePerspective($summary, 'auto'));

        return [
            'campaign' => $summary,
            'parent_campaign_id' => $campaignId,
            'checkpoint_id' => $checkpointId,
            'branch_seq' => (int) ($branched['branch_seq'] ?? $cp['seq']),
        ];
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

        if ($mode === 'player' && $humanSide !== null) {
            return $humanSide;
        }
        if ($req === 'auto') {
            return ($mode === 'spectator' || $humanSide === null) ? 'spectator' : $humanSide;
        }
        return $req;
    }

    public static function filterMetadata(array &$campaign, string $view): void
    {
        if ($view !== 'spectator') {
            unset($campaign['commander_roster'][GameState::enemySide($view)]);
            if (($campaign['council_progress']['side'] ?? $view) !== $view) {
                $campaign['council_progress'] = ['active' => false];
            }
        }
    }

    // Use the checkpoint's sequence and facilities so replay never reads future orders or flights.
    public function overlays(string $cid, int $seq, GameState $state, string $view, array &$filtered): array
    {
        $events = $this->store->mapEvents($cid, $seq, 3 * $state->turn() + $state->opstage());
        if ($view !== 'spectator') {
            $events = $this->fow->filterEvents($events, $state, $view);
            $enemy = GameState::enemySide($view);
            unset($filtered['ai_directives'][$enemy], $filtered['staff_predictions'][$enemy]);
        }
        $out = ['combats' => [], 'air_arcs' => [], 'supply_arrows' => [], 'objectives' => []];
        foreach ($filtered['ai_directives'] ?? [] as $side => $order) {
            if (!empty($order['schwerpunkt_hex'])) {
                $out['objectives'][] = ['side' => $side, 'hex' => $order['schwerpunkt_hex'],
                    'operation_name' => $order['operation_name'] ?? '', 'campaign_phase' => $order['campaign_phase'] ?? '',
                    'posture' => $order['posture'] ?? 'consolidate'];
            }
        }
        $air = $state->air();
        $convoys = $state->logistics()['convoys'] ?? [];
        $map = $this->data->mapGraph();
        foreach ($events as $e) {
            $actor = $e['actor'];
            $next = $e['next'] ?? [];
            $side = $e['payload']['side'] ?? $next['side'] ?? $convoys[$actor]['side'] ?? $air['squadrons'][$actor]['side']
                ?? (str_starts_with($actor, 'convoy:') ? explode(':', $actor)[1] : $actor);
            if (!in_array($side, ['axis', 'cw'], true) || ($view !== 'spectator' && $side !== $view)) {
                continue;
            }
            if ($e['category'] === 'combat') {
                preg_match('/\b[A-E]\d{4}\b/', $e['summary'], $match);
                $hex = $e['payload']['target_hex'] ?? $e['payload']['hex'] ?? $e['prev']['hex'] ?? $match[0] ?? '';
                if ($map->hasHex($hex)) {
                    $kind = $e['cause'] ?: (isset($next['att_points_lost']) ? 'close_assault' : 'barrage');
                    $out['combats'][] = compact('hex', 'kind', 'side') + array_intersect_key($e, array_flip(['turn','opstage','summary']));
                }
                continue;
            }
            $flight = $e['cause'] === 'assign_air_mission';
            $facility = $air['squadrons'][$actor]['facility_id'] ?? '';
            $from = $e['payload']['from_hex'] ?? ($flight ? ($air['facilities'][$facility]['hex'] ?? '') : ($e['prev']['hex'] ?? ''));
            $to = $e['payload']['to_hex'] ?? $next['target_hex'] ?? $next['hex'] ?? '';
            if ($map->hasHex($from) && $map->hasHex($to)) {
                $out[$flight ? 'air_arcs' : 'supply_arrows'][] = ['side' => $side, 'from_hex' => $from, 'to_hex' => $to]
                    + ($flight ? ['mission' => $next['mission_id'] ?? ''] : []);
            }
        }
        return $out;
    }
}
