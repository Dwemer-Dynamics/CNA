<?php
declare(strict_types=1);

namespace CNA\App;

use RuntimeException;

/**
 * Full PostgreSQL persistence layer for campaigns, causal event audit logs,
 * timeline checkpoints, safe campaign branching, AI staff messages, and AI directives.
 */
final class CampaignStore
{
    public function __construct(private readonly \PgSql\Connection $db)
    {
    }

    public function connection(): \PgSql\Connection
    {
        return $this->db;
    }

    /**
     * Generates a compact, URL-safe unique campaign ID.
     */
    public static function generateId(): string
    {
        return 'cmp_' . bin2hex(random_bytes(8));
    }

    /**
     * Creates a new campaign row and its initial 'start' checkpoint at seq 0.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function createCampaign(array $params): array
    {
        $id = isset($params['id']) && is_string($params['id']) && $params['id'] !== ''
            ? $params['id']
            : self::generateId();

        $state = $params['state'] ?? [];
        if (!is_array($state)) {
            throw new RuntimeException('Campaign state must be an array.');
        }
        $state['campaign_id'] = $id;

        $name = (string) ($params['name'] ?? 'Untitled Campaign');
        $scenarioId = (string) ($params['scenario_id'] ?? ($state['scenario_id'] ?? 'scenario:grazianis-offensive'));
        $mode = (string) ($params['mode'] ?? ($state['mode'] ?? 'spectator'));
        $humanSide = $params['human_side'] ?? ($state['human_side'] ?? null);
        $humanRoles = $params['human_roles'] ?? ($state['human_roles'] ?? []);
        $fowTainted = (bool) ($params['fow_tainted'] ?? ($state['fow_tainted'] ?? false));
        $parentCampaignId = $params['parent_campaign_id'] ?? null;
        $branchSeq = isset($params['branch_seq']) ? (int) $params['branch_seq'] : null;
        $turn = (int) ($params['turn'] ?? ($state['turn'] ?? 1));
        $opstage = (int) ($params['opstage'] ?? ($state['opstage'] ?? 1));
        $phase = (string) ($params['phase'] ?? ($state['phase'] ?? 'gt_stores_and_production'));
        $status = (string) ($params['status'] ?? 'paused');
        $autoRun = (bool) ($params['auto_run'] ?? false);
        $speedMs = max(100, (int) ($params['speed_ms'] ?? 1500));
        $seed = (int) ($params['seed'] ?? random_int(1, 2147483647));
        $aiConfig = is_array($params['ai_config'] ?? null) ? $params['ai_config'] : [];

        $stateJson = self::encodeJson($state);
        $humanRolesJson = self::encodeJson(array_values($humanRoles));
        $rosterJson = self::encodeJson((object) ($params['commander_roster'] ?? []));
        $aiConfigJson = self::encodeJson($aiConfig);

        return Database::transaction($this->db, function (\PgSql\Connection $conn) use (
            $id, $name, $scenarioId, $mode, $humanSide, $humanRolesJson, $fowTainted,
            $parentCampaignId, $branchSeq, $turn, $opstage, $phase, $status,
            $autoRun, $speedMs, $seed, $stateJson, $aiConfigJson, $rosterJson
        ): array {
            Database::query(
                $conn,
                'INSERT INTO cna_campaigns (
                    id, name, scenario_id, mode, human_side, human_roles, fow_tainted,
                    parent_campaign_id, branch_seq, turn, opstage, phase, status,
                    auto_run, speed_ms, seed, state_json, ai_config, commander_roster, seq
                ) VALUES (
                    $1, $2, $3, $4, $5, $6::jsonb, $7,
                    $8, $9, $10, $11, $12, $13,
                    $14, $15, $16, $17::jsonb, $18::jsonb, $19::jsonb, 0
                )',
                [
                    $id, $name, $scenarioId, $mode, $humanSide, $humanRolesJson, $fowTainted,
                    $parentCampaignId, $branchSeq, $turn, $opstage, $phase, $status,
                    $autoRun, $speedMs, $seed, $stateJson, $aiConfigJson, $rosterJson,
                ]
            );

            Database::query(
                $conn,
                'INSERT INTO cna_checkpoints (campaign_id, seq, turn, opstage, phase, kind, label, state_json)
                 VALUES ($1, 0, $2, $3, $4, $5, $6, $7::jsonb)',
                [$id, $turn, $opstage, $phase, 'start', 'Initial Setup', $stateJson]
            );

            $row = Database::fetchOne($conn, 'SELECT * FROM cna_campaigns WHERE id = $1', [$id]);
            if ($row === null) {
                throw new RuntimeException('Failed to read newly created campaign.');
            }
            return self::hydrateCampaign($row, true);
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCampaign(string $id, bool $includeState = true): ?array
    {
        $cols = $includeState
            ? '*'
            : 'id, name, scenario_id, mode, human_side, human_roles, fow_tainted, parent_campaign_id, branch_seq, turn, opstage, phase, status, auto_run, speed_ms, seed, ai_config, commander_roster, council_progress, seq, created_at, updated_at';

        $row = Database::fetchOne($this->db, "SELECT {$cols} FROM cna_campaigns WHERE id = \$1", [$id]);
        return $row === null ? null : self::hydrateCampaign($row, $includeState);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCampaigns(int $limit = 100): array
    {
        $rows = Database::fetchAll(
            $this->db,
            'SELECT id, name, scenario_id, mode, human_side, human_roles, fow_tainted,
                    parent_campaign_id, branch_seq, turn, opstage, phase, status,
                    auto_run, speed_ms, seed, ai_config, seq, created_at, updated_at
             FROM cna_campaigns
             ORDER BY updated_at DESC
             LIMIT $1',
            [max(1, min($limit, 500))]
        );
        return array_map(static fn(array $r): array => self::hydrateCampaign($r, false), $rows);
    }

    /**
     * Returns campaigns currently scheduled for autonomous background execution.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAutoRunCampaigns(): array
    {
        $rows = Database::fetchAll(
            $this->db,
            "SELECT id, name, scenario_id, mode, human_side, human_roles, fow_tainted,
                    parent_campaign_id, branch_seq, turn, opstage, phase, status,
                    auto_run, speed_ms, seed, ai_config, seq, created_at, updated_at
             FROM cna_campaigns
             WHERE auto_run = TRUE AND status = 'running'
             ORDER BY updated_at ASC"
        );
        return array_map(static fn(array $r): array => self::hydrateCampaign($r, false), $rows);
    }

    /**
     * Atomically updates campaign state, appends causal events, and optionally records a checkpoint.
     *
     * @param array<string, mixed> $state
     * @param array<int, array<string, mixed>> $events
     * @param array{kind?: string, label?: ?string}|null $checkpoint
     * @return array{campaign: array<string, mixed>, seq: int, events_written: int, checkpoint_id: ?int}
     */
    public function saveCampaignState(
        string $id,
        array $state,
        array $events = [],
        ?array $checkpoint = null,
        ?callable $afterEvents = null
    ): array {
        $result = Database::transaction($this->db, function (\PgSql\Connection $conn) use ($id, $state, $events, $checkpoint, $afterEvents): array {
            Database::lockCampaign($conn, $id);

            $existing = Database::fetchOne(
                $conn,
                "SELECT id, seq, status, auto_run, state_json->'ai_directives' AS orders FROM cna_campaigns WHERE id = $1 FOR UPDATE",
                [$id]
            );
            if ($existing === null) {
                throw new RuntimeException("Campaign not found: {$id}");
            }

            foreach (self::decodeJson($existing['orders'] ?? '{}') as $side => $order) {
                if (($order['order_id'] ?? 0) > ($state['ai_directives'][$side]['order_id'] ?? 0)) {
                    $state['ai_directives'][$side] = $order;
                }
            }
            $seq = (int) $existing['seq'];
            $turn = (int) ($state['turn'] ?? 1);
            $opstage = (int) ($state['opstage'] ?? 1);
            $phase = (string) ($state['phase'] ?? 'gt_stores_and_production');
            $mode = (string) ($state['mode'] ?? 'spectator');
            $humanSide = $state['human_side'] ?? null;
            $humanRoles = is_array($state['human_roles'] ?? null) ? array_values($state['human_roles']) : [];
            $fowTainted = (bool) ($state['fow_tainted'] ?? false);

            $eventsWritten = 0;
            foreach ($events as $ev) {
                $seq++;
                $evTurn = (int) ($ev['turn'] ?? $turn);
                $evOpstage = (int) ($ev['opstage'] ?? $opstage);
                $evPhase = (string) ($ev['phase'] ?? $phase);
                $category = (string) ($ev['category'] ?? 'system');
                $actor = (string) ($ev['actor'] ?? 'engine');
                $ruleRef = isset($ev['rule_ref']) ? (string) $ev['rule_ref'] : null;
                $summary = (string) ($ev['summary'] ?? ($ev['type'] ?? 'state_update'));
                $cause = isset($ev['cause']) ? (string) $ev['cause'] : null;
                $prevVal = array_key_exists('prev', $ev) ? $ev['prev'] : ($ev['prev_value'] ?? null);
                $nextVal = array_key_exists('next', $ev) ? $ev['next'] : ($ev['next_value'] ?? null);
                $payload = is_array($ev['payload'] ?? null) ? $ev['payload'] : [];

                Database::query(
                    $conn,
                    'INSERT INTO cna_events (
                        campaign_id, seq, turn, opstage, phase, category, actor,
                        rule_ref, summary, cause, prev_value, next_value, payload
                    ) VALUES (
                        $1, $2, $3, $4, $5, $6, $7,
                        $8, $9, $10, $11::jsonb, $12::jsonb, $13::jsonb
                    )',
                    [
                        $id,
                        $seq,
                        $evTurn,
                        $evOpstage,
                        $evPhase,
                        $category,
                        $actor,
                        $ruleRef,
                        $summary,
                        $cause,
                        $prevVal === null ? null : self::encodeJson($prevVal),
                        $nextVal === null ? null : self::encodeJson($nextVal),
                        self::encodeJson($payload),
                    ]
                );
                $eventsWritten++;
            }

            if (isset($state['stats']) && is_array($state['stats'])) {
                $state['stats']['events_total'] = $seq;
            }
            $state['campaign_id'] = $id;

            $status = (string) $existing['status'];
            $autoRun = $existing['auto_run'] === 't' || $existing['auto_run'] === true;
            $victoryStatus = (string) ($state['victory']['status'] ?? 'ongoing');
            if ($victoryStatus !== 'ongoing') {
                $status = 'finished';
                $autoRun = false;
            }

            $stateJson = self::encodeJson($state);
            Database::query(
                $conn,
                'UPDATE cna_campaigns
                 SET turn = $2,
                     opstage = $3,
                     phase = $4,
                     mode = $5,
                     human_side = $6,
                     human_roles = $7::jsonb,
                     fow_tainted = $8,
                     status = $9,
                     auto_run = $10,
                     state_json = $11::jsonb,
                     seq = $12,
                     updated_at = now()
                 WHERE id = $1',
                [
                    $id,
                    $turn,
                    $opstage,
                    $phase,
                    $mode,
                    $humanSide,
                    self::encodeJson($humanRoles),
                    $fowTainted,
                    $status,
                    $autoRun,
                    $stateJson,
                    $seq,
                ]
            );

            if ($afterEvents !== null) {
                $afterEvents();
            }
            $checkpointId = null;
            if ($checkpoint !== null) {
                $cpRes = Database::fetchOne(
                    $conn,
                    'INSERT INTO cna_checkpoints (campaign_id, seq, turn, opstage, phase, kind, label, state_json)
                     VALUES ($1, $2, $3, $4, $5, $6, $7, $8::jsonb)
                     RETURNING id',
                    [
                        $id,
                        $seq,
                        $turn,
                        $opstage,
                        $phase,
                        (string) ($checkpoint['kind'] ?? 'auto'),
                        $checkpoint['label'] ?? null,
                        $stateJson,
                    ]
                );
                $checkpointId = $cpRes !== null ? (int) $cpRes['id'] : null;
            }

            $updated = Database::fetchOne($conn, 'SELECT * FROM cna_campaigns WHERE id = $1', [$id]);
            return [
                'campaign' => self::hydrateCampaign($updated ?? [], false),
                'seq' => $seq,
                'events_written' => $eventsWritten,
                'checkpoint_id' => $checkpointId,
            ];
        });

        if (($result['campaign']['auto_run'] ?? false) === true) {
            $this->notifyCampaignWake($id, 'state_saved');
        }

        return $result;
    }

    /**
     * Updates control/metadata columns without replacing the full game state unless requested.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>|null
     */
    public function updateControl(string $id, array $fields): ?array
    {
        $updated = Database::transaction($this->db, function (\PgSql\Connection $conn) use ($id, $fields): ?array {
            Database::lockCampaign($conn, $id);
            $existing = Database::fetchOne($conn, 'SELECT * FROM cna_campaigns WHERE id = $1 FOR UPDATE', [$id]);
            if ($existing === null) {
                return null;
            }

            $sets = ['updated_at = now()'];
            $params = [$id];
            $idx = 2;

            $allowedScalar = ['name', 'mode', 'human_side', 'status'];
            foreach ($allowedScalar as $col) {
                if (array_key_exists($col, $fields)) {
                    $sets[] = "{$col} = \${$idx}";
                    $params[] = $fields[$col];
                    $idx++;
                }
            }
            if (array_key_exists('fow_tainted', $fields)) {
                $sets[] = "fow_tainted = \${$idx}";
                $params[] = (bool) $fields['fow_tainted'];
                $idx++;
            }
            if (array_key_exists('auto_run', $fields)) {
                $sets[] = "auto_run = \${$idx}";
                $params[] = (bool) $fields['auto_run'];
                $idx++;
            }
            if (array_key_exists('speed_ms', $fields)) {
                $sets[] = "speed_ms = \${$idx}";
                $params[] = max(100, min(60000, (int) $fields['speed_ms']));
                $idx++;
            }
            if (array_key_exists('human_roles', $fields) && is_array($fields['human_roles'])) {
                $sets[] = "human_roles = \${$idx}::jsonb";
                $params[] = self::encodeJson(array_values($fields['human_roles']));
                $idx++;
            }
            if (array_key_exists('ai_config', $fields) && is_array($fields['ai_config'])) {
                $sets[] = "ai_config = \${$idx}::jsonb";
                $params[] = self::encodeJson($fields['ai_config']);
                $idx++;
            }

            // Mirror mode/human_side/human_roles/fow_tainted into state_json if any changed
            $stateChanged = false;
            $state = self::decodeJson((string) $existing['state_json']);
            foreach (['mode', 'human_side', 'human_roles', 'fow_tainted'] as $k) {
                if (array_key_exists($k, $fields)) {
                    $state[$k] = $k === 'fow_tainted'
                        ? (bool) $fields[$k]
                        : ($k === 'human_roles' && is_array($fields[$k]) ? array_values($fields[$k]) : $fields[$k]);
                    $stateChanged = true;
                }
            }
            if ($stateChanged) {
                $sets[] = "state_json = \${$idx}::jsonb";
                $params[] = self::encodeJson($state);
                $idx++;
            }

            Database::query(
                $conn,
                'UPDATE cna_campaigns SET ' . implode(', ', $sets) . ' WHERE id = $1',
                $params
            );

            $row = Database::fetchOne($conn, 'SELECT * FROM cna_campaigns WHERE id = $1', [$id]);
            return $row === null ? null : self::hydrateCampaign($row, false);
        });

        if ($updated !== null && (($updated['auto_run'] ?? false) === true || !empty($fields['auto_run']))) {
            $this->notifyCampaignWake($id, 'control_update');
        }

        return $updated;
    }

    public function deleteCampaign(string $id): bool
    {
        $res = Database::query($this->db, 'DELETE FROM cna_campaigns WHERE id = $1', [$id]);
        return pg_affected_rows($res) > 0;
    }

    /**
     * Appends events without modifying game state JSON (e.g., AI/system events).
     *
     * @param array<int, array<string, mixed>> $events
     */
    public function appendEvents(string $campaignId, array $events): int
    {
        if ($events === []) {
            $seq = Database::fetchScalar($this->db, 'SELECT seq FROM cna_campaigns WHERE id = $1', [$campaignId]);
            return (int) ($seq ?? 0);
        }

        return Database::transaction($this->db, function (\PgSql\Connection $conn) use ($campaignId, $events): int {
            Database::lockCampaign($conn, $campaignId);
            $row = Database::fetchOne(
                $conn,
                'SELECT seq, turn, opstage, phase FROM cna_campaigns WHERE id = $1 FOR UPDATE',
                [$campaignId]
            );
            if ($row === null) {
                throw new RuntimeException("Campaign not found: {$campaignId}");
            }
            $seq = (int) $row['seq'];
            foreach ($events as $ev) {
                $seq++;
                $prevVal = array_key_exists('prev', $ev) ? $ev['prev'] : ($ev['prev_value'] ?? null);
                $nextVal = array_key_exists('next', $ev) ? $ev['next'] : ($ev['next_value'] ?? null);
                Database::query(
                    $conn,
                    'INSERT INTO cna_events (
                        campaign_id, seq, turn, opstage, phase, category, actor,
                        rule_ref, summary, cause, prev_value, next_value, payload
                    ) VALUES (
                        $1, $2, $3, $4, $5, $6, $7,
                        $8, $9, $10, $11::jsonb, $12::jsonb, $13::jsonb
                    )',
                    [
                        $campaignId,
                        $seq,
                        (int) ($ev['turn'] ?? $row['turn']),
                        (int) ($ev['opstage'] ?? $row['opstage']),
                        (string) ($ev['phase'] ?? $row['phase']),
                        (string) ($ev['category'] ?? 'system'),
                        (string) ($ev['actor'] ?? 'system'),
                        isset($ev['rule_ref']) ? (string) $ev['rule_ref'] : null,
                        (string) ($ev['summary'] ?? 'event'),
                        isset($ev['cause']) ? (string) $ev['cause'] : null,
                        $prevVal === null ? null : self::encodeJson($prevVal),
                        $nextVal === null ? null : self::encodeJson($nextVal),
                        self::encodeJson(is_array($ev['payload'] ?? null) ? $ev['payload'] : []),
                    ]
                );
            }
            Database::query(
                $conn,
                'UPDATE cna_campaigns SET seq = $2, updated_at = now() WHERE id = $1',
                [$campaignId, $seq]
            );
            return $seq;
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listEvents(
        string $campaignId,
        int $afterSeq = 0,
        int $limit = 100,
        ?string $category = null
    ): array {
        $limit = max(1, min($limit, 1000));
        if ($category !== null && $category !== '' && $category !== 'all') {
            $rows = Database::fetchAll(
                $this->db,
                'SELECT id, campaign_id, seq, turn, opstage, phase, category, actor,
                        rule_ref, summary, cause, prev_value, next_value, payload, created_at
                 FROM cna_events
                 WHERE campaign_id = $1 AND seq > $2 AND category = $3
                 ORDER BY seq ASC
                 LIMIT $4',
                [$campaignId, $afterSeq, $category, $limit]
            );
        } else {
            $rows = Database::fetchAll(
                $this->db,
                'SELECT id, campaign_id, seq, turn, opstage, phase, category, actor,
                        rule_ref, summary, cause, prev_value, next_value, payload, created_at
                 FROM cna_events
                 WHERE campaign_id = $1 AND seq > $2
                 ORDER BY seq ASC
                 LIMIT $3',
                [$campaignId, $afterSeq, $limit]
            );
        }

        return array_map([self::class, 'hydrateEvent'], $rows);
    }

    /**
     * Exports a campaign's causal event log as JSON Lines (JSONL).
     */
    public function exportEventsJsonl(string $campaignId, int $afterSeq = 0): string
    {
        $rows = Database::fetchAll(
            $this->db,
            'SELECT id, campaign_id, seq, turn, opstage, phase, category, actor,
                    rule_ref, summary, cause, prev_value, next_value, payload, created_at
             FROM cna_events
             WHERE campaign_id = $1 AND seq > $2
             ORDER BY seq ASC',
            [$campaignId, $afterSeq]
        );
        $lines = [];
        foreach ($rows as $row) {
            $lines[] = json_encode(
                self::hydrateEvent($row),
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            );
        }
        return $lines === [] ? '' : implode("\n", $lines) . "\n";
    }

    /**
     * @param array<string, mixed>|null $stateOverride
     * @return array<string, mixed>
     */
    public function createCheckpoint(
        string $campaignId,
        string $kind = 'manual',
        ?string $label = null,
        ?array $stateOverride = null
    ): array {
        return Database::transaction($this->db, function (\PgSql\Connection $conn) use ($campaignId, $kind, $label, $stateOverride): array {
            Database::lockCampaign($conn, $campaignId);
            $cmp = Database::fetchOne($conn, 'SELECT * FROM cna_campaigns WHERE id = $1', [$campaignId]);
            if ($cmp === null) {
                throw new RuntimeException("Campaign not found: {$campaignId}");
            }

            $stateJson = $stateOverride !== null ? self::encodeJson($stateOverride) : (string) $cmp['state_json'];
            $row = Database::fetchOne(
                $conn,
                'INSERT INTO cna_checkpoints (campaign_id, seq, turn, opstage, phase, kind, label, state_json)
                 VALUES ($1, $2, $3, $4, $5, $6, $7, $8::jsonb)
                 RETURNING id, campaign_id, seq, turn, opstage, phase, kind, label, created_at',
                [
                    $campaignId,
                    (int) $cmp['seq'],
                    (int) ($stateOverride['turn'] ?? $cmp['turn']),
                    (int) ($stateOverride['opstage'] ?? $cmp['opstage']),
                    (string) ($stateOverride['phase'] ?? $cmp['phase']),
                    $kind,
                    $label,
                    $stateJson,
                ]
            );
            if ($row === null) {
                throw new RuntimeException('Failed to create checkpoint.');
            }
            return self::hydrateCheckpoint($row, false);
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listCheckpoints(string $campaignId): array
    {
        $rows = Database::fetchAll(
            $this->db,
            'SELECT id, campaign_id, seq, turn, opstage, phase, kind, label, created_at
             FROM cna_checkpoints
             WHERE campaign_id = $1
             ORDER BY seq ASC, id ASC',
            [$campaignId]
        );
        return array_map(static fn(array $r): array => self::hydrateCheckpoint($r, false), $rows);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCheckpointById(string $campaignId, int $checkpointId): ?array
    {
        $row = Database::fetchOne(
            $this->db,
            'SELECT * FROM cna_checkpoints WHERE campaign_id = $1 AND id = $2',
            [$campaignId, $checkpointId]
        );
        return $row === null ? null : self::hydrateCheckpoint($row, true);
    }

    /**
     * Returns the checkpoint at or immediately preceding $seq.
     *
     * @return array<string, mixed>|null
     */
    public function getCheckpointBySeq(string $campaignId, int $seq): ?array
    {
        $row = Database::fetchOne(
            $this->db,
            'SELECT * FROM cna_checkpoints
             WHERE campaign_id = $1 AND seq <= $2
             ORDER BY seq DESC, id DESC
             LIMIT 1',
            [$campaignId, $seq]
        );
        return $row === null ? null : self::hydrateCheckpoint($row, true);
    }

    /**
     * Forks a new campaign branch from an existing checkpoint, preserving causal history up to branch_seq.
     *
     * @param array<string, mixed>|null $overrides
     * @return array<string, mixed>
     */
    public function branchFromCheckpoint(
        string $campaignId,
        int $checkpointId,
        string $newName,
        ?array $overrides = null
    ): array {
        return Database::transaction($this->db, function (\PgSql\Connection $conn) use ($campaignId, $checkpointId, $newName, $overrides): array {
            Database::lockCampaign($conn, $campaignId);

            $src = Database::fetchOne($conn, 'SELECT * FROM cna_campaigns WHERE id = $1', [$campaignId]);
            if ($src === null) {
                throw new RuntimeException("Source campaign not found: {$campaignId}");
            }
            $cp = Database::fetchOne(
                $conn,
                'SELECT * FROM cna_checkpoints WHERE campaign_id = $1 AND id = $2',
                [$campaignId, $checkpointId]
            );
            if ($cp === null) {
                throw new RuntimeException("Checkpoint {$checkpointId} not found for campaign {$campaignId}");
            }

            $newId = self::generateId();
            $branchSeq = (int) $cp['seq'];
            $state = self::decodeJson((string) $cp['state_json']);
            $state['campaign_id'] = $newId;

            $mode = (string) ($overrides['mode'] ?? $src['mode']);
            $humanSide = array_key_exists('human_side', $overrides ?? []) ? $overrides['human_side'] : $src['human_side'];
            $humanRoles = isset($overrides['human_roles']) && is_array($overrides['human_roles'])
                ? array_values($overrides['human_roles'])
                : self::decodeJson((string) $src['human_roles']);
            $fowTainted = array_key_exists('fow_tainted', $overrides ?? [])
                ? (bool) $overrides['fow_tainted']
                : ($src['fow_tainted'] === 't' || $src['fow_tainted'] === true);

            $state['mode'] = $mode;
            $state['human_side'] = $humanSide;
            $state['human_roles'] = $humanRoles;
            $state['fow_tainted'] = $fowTainted;
            $stateJson = self::encodeJson($state);

            Database::query(
                $conn,
                'INSERT INTO cna_campaigns (
                    id, name, scenario_id, mode, human_side, human_roles, fow_tainted,
                    parent_campaign_id, branch_seq, turn, opstage, phase, status,
                    auto_run, speed_ms, seed, state_json, ai_config, commander_roster, seq
                ) VALUES (
                    $1, $2, $3, $4, $5, $6::jsonb, $7,
                    $8, $9, $10, $11, $12, $13,
                    FALSE, $14, $15, $16::jsonb, $17::jsonb, $19::jsonb, $18
                )',
                [
                    $newId,
                    $newName,
                    (string) $src['scenario_id'],
                    $mode,
                    $humanSide,
                    self::encodeJson($humanRoles),
                    $fowTainted,
                    $campaignId,
                    $branchSeq,
                    (int) $cp['turn'],
                    (int) $cp['opstage'],
                    (string) $cp['phase'],
                    'paused',
                    (int) $src['speed_ms'],
                    (int) $src['seed'],
                    $stateJson,
                    (string) $src['ai_config'],
                    $branchSeq,
                    $src['commander_roster'],
                ]
            );

            Database::query(
                $conn,
                'INSERT INTO cna_events (
                    campaign_id, seq, turn, opstage, phase, category, actor,
                    rule_ref, summary, cause, prev_value, next_value, payload, created_at
                 )
                 SELECT $1, seq, turn, opstage, phase, category, actor,
                        rule_ref, summary, cause, prev_value, next_value, payload, created_at
                 FROM cna_events
                 WHERE campaign_id = $2 AND seq <= $3
                 ORDER BY seq ASC',
                [$newId, $campaignId, $branchSeq]
            );

            Database::query(
                $conn,
                'INSERT INTO cna_ai_messages (
                    campaign_id, seq, turn, opstage, phase, side, role, recipient,
                    kind, content, structured_json, provider, model, latency_ms, created_at
                 )
                 SELECT $1, seq, turn, opstage, phase, side, role, recipient,
                        kind, content, structured_json, provider, model, latency_ms, created_at
                 FROM cna_ai_messages
                 WHERE campaign_id = $2 AND seq <= $3
                 ORDER BY id ASC',
                [$newId, $campaignId, $branchSeq]
            );

            Database::query(
                $conn,
                'INSERT INTO cna_ai_councils (
                    campaign_id, seq, turn, opstage, phase, side, reason,
                    rounds_count, disputes_count, consensus_posture, summary,
                    transcript_json, latency_ms, created_at
                 )
                 SELECT $1, seq, turn, opstage, phase, side, reason,
                        rounds_count, disputes_count, consensus_posture, summary,
                        transcript_json, latency_ms, created_at
                 FROM cna_ai_councils
                 WHERE campaign_id = $2 AND seq <= $3
                 ORDER BY id ASC',
                [$newId, $campaignId, $branchSeq]
            );

            Database::query(
                $conn,
                'INSERT INTO cna_ai_decisions (
                    campaign_id, seq, turn, opstage, phase, side, role, decision_key,
                    baseline_id, chosen_id, source, confidence, reason, rationale,
                    candidates_json, provider, model, latency_ms, created_at
                 )
                 SELECT $1, seq, turn, opstage, phase, side, role, decision_key,
                        baseline_id, chosen_id, source, confidence, reason, rationale,
                        candidates_json, provider, model, latency_ms, created_at
                 FROM cna_ai_decisions
                 WHERE campaign_id = $2 AND seq <= $3
                 ORDER BY id ASC',
                [$newId, $campaignId, $branchSeq]
            );

            Database::query(
                $conn,
                'INSERT INTO cna_ai_memory (
                    campaign_id, seq, side, role, turn, opstage, kind, sector_hex,
                    importance, summary, tags, metadata_json, created_at
                 )
                 SELECT $1, seq, side, role, turn, opstage, kind, sector_hex,
                        importance, summary, tags, metadata_json, created_at
                 FROM cna_ai_memory
                 WHERE campaign_id = $2 AND seq <= $3
                 ORDER BY id ASC',
                [$newId, $campaignId, $branchSeq]
            );

            Database::query(
                $conn,
                'INSERT INTO cna_checkpoints (campaign_id, seq, turn, opstage, phase, kind, label, state_json)
                 VALUES ($1, $2, $3, $4, $5, $6, $7, $8::jsonb)',
                [
                    $newId,
                    $branchSeq,
                    (int) $cp['turn'],
                    (int) $cp['opstage'],
                    (string) $cp['phase'],
                    'branch',
                    'Branched from ' . $campaignId . ' @ seq ' . $branchSeq,
                    $stateJson,
                ]
            );

            foreach ([
                'cna_ai_credibility' => 'side, role, score, hits, misses, last_reason, updated_at',
                'cna_ai_sector_threats' => 'side, hex, threat_score, losses, enemy_kills, last_turn, note, updated_at',
            ] as $table => $columns) {
                Database::query($conn, "INSERT INTO $table (campaign_id, $columns)
                    SELECT $1, $columns FROM $table WHERE campaign_id = $2", [$newId, $campaignId]);
            }

            $row = Database::fetchOne($conn, 'SELECT * FROM cna_campaigns WHERE id = $1', [$newId]);
            return self::hydrateCampaign($row ?? [], true);
        });
    }

    /**
     * Safely branches from the current campaign state (e.g., on human takeover after spectating).
     *
     * @param array<string, mixed>|null $overrides
     * @return array<string, mixed>
     */
    public function branchCurrent(string $campaignId, string $newName, ?array $overrides = null): array
    {
        $cp = $this->createCheckpoint($campaignId, 'pre_branch', 'Pre-branch snapshot');
        return $this->branchFromCheckpoint($campaignId, (int) $cp['id'], $newName, $overrides);
    }

    /**
     * @param array<string, mixed> $msg
     * @return array<string, mixed>
     */
    public function addAiMessage(string $campaignId, array $msg): array
    {
        $row = Database::fetchOne(
            $this->db,
            'INSERT INTO cna_ai_messages (
                campaign_id, seq, turn, opstage, phase, side, role, recipient,
                kind, content, structured_json, provider, model, latency_ms
            ) VALUES (
                $1, $2, $3, $4, $5, $6, $7, $8,
                $9, $10, $11::jsonb, $12, $13, $14
            )
            RETURNING *',
            [
                $campaignId,
                (int) ($msg['seq'] ?? 0),
                (int) ($msg['turn'] ?? 1),
                (int) ($msg['opstage'] ?? 1),
                (string) ($msg['phase'] ?? ''),
                (string) ($msg['side'] ?? 'axis'),
                (string) ($msg['role'] ?? 'cinc'),
                $msg['recipient'] ?? null,
                (string) ($msg['kind'] ?? 'sitrep'),
                (string) ($msg['content'] ?? ''),
                self::encodeJson(is_array($msg['structured'] ?? null) ? $msg['structured'] : (is_array($msg['structured_json'] ?? null) ? $msg['structured_json'] : [])),
                $msg['provider'] ?? null,
                $msg['model'] ?? null,
                isset($msg['latency_ms']) ? (int) $msg['latency_ms'] : null,
            ]
        );
        if ($row === null) {
            throw new RuntimeException('Failed to insert AI message.');
        }
        $hydrated = self::hydrateAiMessage($row);
        if (($msg['provider'] ?? null) === 'human') {
            $this->notifyCampaignWake($campaignId, 'human_message');
        }
        return $hydrated;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listAiMessages(
        string $campaignId,
        ?string $side = null,
        int $limit = 60,
        ?int $afterId = null
    ): array {
        $limit = max(1, min($limit, 500));
        $where = ['campaign_id = $1'];
        $params = [$campaignId];
        $idx = 2;

        if ($side !== null && $side !== '' && $side !== 'all') {
            $where[] = "side = \${$idx}";
            $params[] = $side;
            $idx++;
        }
        if ($afterId !== null && $afterId > 0) {
            $where[] = "id > \${$idx}";
            $params[] = $afterId;
            $idx++;
        }
        $params[] = $limit;

        $sql = 'SELECT * FROM (
                    SELECT * FROM cna_ai_messages
                    WHERE ' . implode(' AND ', $where) . "
                    ORDER BY id DESC
                    LIMIT \${$idx}
                ) sub ORDER BY id ASC";

        return array_map([self::class, 'hydrateAiMessage'], Database::fetchAll($this->db, $sql, $params));
    }

    /**
     * @param array<string, mixed> $directive
     * @return array<string, mixed>
     */
    public function addDirective(
        string $campaignId,
        array $directive,
        bool $deactivatePreviousSameRole = true
    ): array {
        return Database::transaction($this->db, function (\PgSql\Connection $conn) use ($campaignId, $directive, $deactivatePreviousSameRole): array {
            $side = (string) ($directive['side'] ?? 'axis');
            $role = (string) ($directive['role'] ?? 'cinc');

            if ($deactivatePreviousSameRole) {
                Database::query(
                    $conn,
                    'UPDATE cna_ai_directives
                     SET active = FALSE
                     WHERE campaign_id = $1 AND side = $2 AND role = $3 AND active = TRUE',
                    [$campaignId, $side, $role]
                );
            }

            $targetHexes = is_array($directive['target_hexes'] ?? null) ? array_values($directive['target_hexes']) : [];
            $directiveJson = is_array($directive['directive'] ?? null)
                ? $directive['directive']
                : (is_array($directive['directive_json'] ?? null) ? $directive['directive_json'] : []);

            $row = Database::fetchOne(
                $conn,
                'INSERT INTO cna_ai_directives (
                    campaign_id, side, role, turn, opstage, priority,
                    objective, target_hexes, directive_json, active
                ) VALUES (
                    $1, $2, $3, $4, $5, $6,
                    $7, $8::jsonb, $9::jsonb, $10
                )
                RETURNING *',
                [
                    $campaignId,
                    $side,
                    $role,
                    (int) ($directive['turn'] ?? 1),
                    (int) ($directive['opstage'] ?? 1),
                    (int) ($directive['priority'] ?? 50),
                    (string) ($directive['objective'] ?? ''),
                    self::encodeJson($targetHexes),
                    self::encodeJson($directiveJson),
                    (bool) ($directive['active'] ?? true),
                ]
            );
            if ($row === null) {
                throw new RuntimeException('Failed to insert AI directive.');
            }
            return self::hydrateDirective($row);
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listDirectives(string $campaignId, ?string $side = null, bool $activeOnly = true): array
    {
        $where = ['campaign_id = $1'];
        $params = [$campaignId];
        $idx = 2;

        if ($side !== null && $side !== '' && $side !== 'all') {
            $where[] = "side = \${$idx}";
            $params[] = $side;
            $idx++;
        }
        if ($activeOnly) {
            $where[] = 'active = TRUE';
        }

        $rows = Database::fetchAll(
            $this->db,
            'SELECT * FROM cna_ai_directives
             WHERE ' . implode(' AND ', $where) . '
             ORDER BY priority DESC, id DESC',
            $params
        );
        return array_map([self::class, 'hydrateDirective'], $rows);
    }

    public function deactivateDirective(string $campaignId, int $directiveId): bool
    {
        $res = Database::query(
            $this->db,
            'UPDATE cna_ai_directives SET active = FALSE WHERE campaign_id = $1 AND id = $2',
            [$campaignId, $directiveId]
        );
        return pg_affected_rows($res) > 0;
    }

    /**
     * Records a multi-round AI command council deliberation session.
     *
     * @param array<string, mixed> $council
     * @return array<string, mixed>
     */
    public function recordCouncilSession(string $campaignId, array $council): array
    {
        $transcript = is_array($council['transcript'] ?? null)
            ? $council['transcript']
            : (is_array($council['transcript_json'] ?? null) ? $council['transcript_json'] : []);

        $row = Database::fetchOne(
            $this->db,
            'INSERT INTO cna_ai_councils (
                campaign_id, seq, turn, opstage, phase, side, reason,
                rounds_count, disputes_count, consensus_posture, summary,
                transcript_json, latency_ms
            ) VALUES (
                $1, $2, $3, $4, $5, $6, $7,
                $8, $9, $10, $11,
                $12::jsonb, $13
            )
            RETURNING *',
            [
                $campaignId,
                (int) ($council['seq'] ?? 0),
                (int) ($council['turn'] ?? 1),
                (int) ($council['opstage'] ?? 1),
                (string) ($council['phase'] ?? ''),
                (string) ($council['side'] ?? 'axis'),
                (string) ($council['reason'] ?? 'game_turn_start'),
                max(1, (int) ($council['rounds_count'] ?? 1)),
                max(0, (int) ($council['disputes_count'] ?? 0)),
                isset($council['consensus_posture']) ? (string) $council['consensus_posture'] : null,
                (string) ($council['summary'] ?? ''),
                self::encodeJson($transcript),
                max(0, (int) ($council['latency_ms'] ?? 0)),
            ]
        );
        if ($row === null) {
            throw new RuntimeException('Failed to insert AI council session.');
        }
        return self::hydrateCouncilSession($row);
    }

    /**
     * Lists recorded AI command council sessions newest-first.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listCouncilSessions(string $campaignId, ?string $side = null, int $limit = 30): array
    {
        $limit = max(1, min($limit, 200));
        $where = ['campaign_id = $1'];
        $params = [$campaignId];
        $idx = 2;

        if ($side !== null && $side !== '' && $side !== 'all') {
            $where[] = "side = \${$idx}";
            $params[] = strtolower(trim($side));
            $idx++;
        }
        $params[] = $limit;

        $rows = Database::fetchAll(
            $this->db,
            'SELECT * FROM cna_ai_councils
             WHERE ' . implode(' AND ', $where) . "
             ORDER BY turn DESC, id DESC
             LIMIT \${$idx}",
            $params
        );
        return array_map([self::class, 'hydrateCouncilSession'], $rows);
    }

    /**
     * Records a single AI decision point (baseline vs chosen candidate, confidence, rationale).
     *
     * @param array<string, mixed> $decision
     * @return array<string, mixed>
     */
    public function recordAiDecision(string $campaignId, array $decision): array
    {
        $candidates = is_array($decision['candidates'] ?? null)
            ? $decision['candidates']
            : (is_array($decision['candidates_json'] ?? null) ? $decision['candidates_json'] : []);
        $confidence = isset($decision['confidence']) && is_numeric($decision['confidence'])
            ? (float) $decision['confidence']
            : null;

        $row = Database::fetchOne(
            $this->db,
            'INSERT INTO cna_ai_decisions (
                campaign_id, seq, turn, opstage, phase, side, role, decision_key,
                baseline_id, chosen_id, source, confidence, reason, rationale,
                candidates_json, provider, model, latency_ms
            ) VALUES (
                $1, $2, $3, $4, $5, $6, $7, $8,
                $9, $10, $11, $12, $13, $14,
                $15::jsonb, $16, $17, $18
            )
            RETURNING *',
            [
                $campaignId,
                (int) ($decision['seq'] ?? 0),
                (int) ($decision['turn'] ?? 1),
                (int) ($decision['opstage'] ?? 1),
                (string) ($decision['phase'] ?? ''),
                (string) ($decision['side'] ?? 'axis'),
                (string) ($decision['role'] ?? 'cinc'),
                (string) ($decision['decision_key'] ?? ''),
                (string) ($decision['baseline_id'] ?? ''),
                (string) ($decision['chosen_id'] ?? ''),
                (string) ($decision['source'] ?? 'baseline'),
                $confidence,
                isset($decision['reason']) ? (string) $decision['reason'] : null,
                isset($decision['rationale']) ? (string) $decision['rationale'] : null,
                self::encodeJson($candidates),
                isset($decision['provider']) ? (string) $decision['provider'] : null,
                isset($decision['model']) ? (string) $decision['model'] : null,
                max(0, (int) ($decision['latency_ms'] ?? 0)),
            ]
        );
        if ($row === null) {
            throw new RuntimeException('Failed to insert AI decision.');
        }
        return self::hydrateAiDecision($row);
    }

    /**
     * Lists recorded AI decision points newest-first (optionally filtered by side and afterId).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listAiDecisions(
        string $campaignId,
        ?string $side = null,
        int $limit = 80,
        ?int $afterId = null
    ): array {
        $limit = max(1, min($limit, 500));
        $where = ['campaign_id = $1'];
        $params = [$campaignId];
        $idx = 2;

        if ($side !== null && $side !== '' && $side !== 'all') {
            $where[] = "side = \${$idx}";
            $params[] = strtolower(trim($side));
            $idx++;
        }
        if ($afterId !== null && $afterId > 0) {
            $where[] = "id > \${$idx}";
            $params[] = $afterId;
            $idx++;
        }
        $params[] = $limit;

        $rows = Database::fetchAll(
            $this->db,
            'SELECT * FROM cna_ai_decisions
             WHERE ' . implode(' AND ', $where) . "
             ORDER BY turn DESC, id DESC
             LIMIT \${$idx}",
            $params
        );
        return array_map([self::class, 'hydrateAiDecision'], $rows);
    }

    /**
     * Persists a side-scoped AI institutional memory entry (AAR lesson, sector note, etc.).
     *
     * @param array<string, mixed> $memory
     * @return array<string, mixed>
     */
    public function addAiMemory(string $campaignId, array $memory): array
    {
        $tags = is_array($memory['tags'] ?? null) ? array_values($memory['tags']) : [];
        $metadata = is_array($memory['metadata'] ?? null)
            ? $memory['metadata']
            : (is_array($memory['metadata_json'] ?? null) ? $memory['metadata_json'] : []);
        $importance = max(0, min(100, (int) ($memory['importance'] ?? 50)));

        $side = strtolower(trim((string) ($memory['side'] ?? 'axis')));
        $summary = (string) ($memory['summary'] ?? '');
        // Probe before calling similarity so a missing extension cannot abort a caller's transaction.
        $recent = 'SELECT id, summary FROM cna_ai_memory WHERE campaign_id = $1 AND side = $2
                   ORDER BY turn DESC, id DESC LIMIT 50';
        $match = null;
        $trgm = Database::fetchOne($this->db, "SELECT to_regprocedure('similarity(text,text)') IS NOT NULL AS available");
        if (($trgm['available'] ?? 'f') === 't') {
            $match = Database::fetchOne($this->db,
                'SELECT id FROM (' . $recent . ') AS recent WHERE similarity(summary, $3) >= 0.72
                 ORDER BY similarity(summary, $3) DESC, id DESC LIMIT 1', [$campaignId, $side, $summary]);
        } else {
            foreach (Database::fetchAll($this->db, $recent, [$campaignId, $side]) as $candidate) {
                similar_text($candidate['summary'], $summary, $percent);
                if ($percent >= 75) {
                    $match = $candidate;
                    break;
                }
            }
        }
        if ($match !== null) {
            $updated = Database::fetchOne($this->db,
                'UPDATE cna_ai_memory SET turn = $2, opstage = $3, importance = $4 WHERE id = $1 RETURNING *',
                [$match['id'], (int) ($memory['turn'] ?? 1), max(1, (int) ($memory['opstage'] ?? 1)), $importance]);
            if ($updated !== null) {
                return self::hydrateAiMemory($updated);
            }
        }

        $row = Database::fetchOne(
            $this->db,
            'INSERT INTO cna_ai_memory (
                campaign_id, seq, side, role, turn, opstage, kind, sector_hex,
                importance, summary, tags, metadata_json
            ) VALUES (
                $1, $2, $3, $4, $5, $6, $7, $8,
                $9, $10, $11::jsonb, $12::jsonb
            )
            RETURNING id, campaign_id, seq, side, role, turn, opstage, kind, sector_hex,
                      importance, summary, tags, metadata_json, created_at',
            [
                $campaignId,
                (int) ($memory['seq'] ?? 0),
                strtolower(trim((string) ($memory['side'] ?? 'axis'))),
                (string) ($memory['role'] ?? 'cinc'),
                (int) ($memory['turn'] ?? 1),
                max(1, (int) ($memory['opstage'] ?? 1)),
                (string) ($memory['kind'] ?? 'aar_lesson'),
                isset($memory['sector_hex']) && $memory['sector_hex'] !== '' ? (string) $memory['sector_hex'] : null,
                $importance,
                (string) ($memory['summary'] ?? ''),
                self::encodeJson($tags),
                self::encodeJson($metadata),
            ]
        );
        if ($row === null) {
            throw new RuntimeException('Failed to insert AI memory.');
        }
        return self::hydrateAiMemory($row);
    }

    /**
     * Queries side-scoped AI institutional memory using full-text search ranking, importance, and recency.
     * STRICT FoW: ALWAYS filters by campaign_id AND side.
     *
     * @return array<int, array<string, mixed>>
     */
    public function queryAiMemory(
        string $campaignId,
        string $side,
        ?string $query = null,
        int $limit = 8,
        ?string $role = null
    ): array {
        $cleanSide = strtolower(trim($side));
        if (!in_array($cleanSide, ['axis', 'cw'], true)) {
            throw new \InvalidArgumentException("Invalid side for AI memory query: '{$side}'. Must be 'axis' or 'cw'.");
        }

        $limit = max(1, min($limit, 100));
        $cleanQuery = trim((string) ($query ?? ''));
        $cleanRole = ($role !== null && $role !== '' && $role !== 'all') ? strtolower(trim($role)) : null;

        if ($cleanQuery === '') {
            $where = ['campaign_id = $1', 'side = $2'];
            $params = [$campaignId, $cleanSide];
            $idx = 3;
            if ($cleanRole !== null) {
                $where[] = "role = \${$idx}";
                $params[] = $cleanRole;
                $idx++;
            }
            $params[] = $limit;

            $rows = Database::fetchAll(
                $this->db,
                'SELECT id, campaign_id, seq, side, role, turn, opstage, kind, sector_hex,
                        importance, summary, tags, metadata_json, created_at
                 FROM cna_ai_memory
                 WHERE ' . implode(' AND ', $where) . "
                 ORDER BY (importance::double precision * 0.5 + turn::double precision * 1.0) DESC, turn DESC, id DESC
                 LIMIT \${$idx}",
                $params
            );
            return array_map([self::class, 'hydrateAiMemory'], $rows);
        }

        $runSearch = function (string $tsQueryExpr, string $likePattern) use ($campaignId, $cleanSide, $cleanRole, $limit): array {
            $where = ['campaign_id = $1', 'side = $2'];
            $params = [$campaignId, $cleanSide];
            $idx = 3;
            if ($cleanRole !== null) {
                $where[] = "role = \${$idx}";
                $params[] = $cleanRole;
                $idx++;
            }
            $qIdx = $idx++;
            $likeIdx = $idx++;
            $limIdx = $idx;
            $params[] = $tsQueryExpr;
            $params[] = $likePattern;
            $params[] = $limit;

            $where[] = "(tsv @@ websearch_to_tsquery('english', \${$qIdx}) OR summary ILIKE \${$likeIdx} OR coalesce(sector_hex, '') ILIKE \${$likeIdx})";

            return Database::fetchAll(
                $this->db,
                "SELECT id, campaign_id, seq, side, role, turn, opstage, kind, sector_hex,
                        importance, summary, tags, metadata_json, created_at
                 FROM cna_ai_memory
                 WHERE " . implode(' AND ', $where) . "
                 ORDER BY
                    (ts_rank(tsv, websearch_to_tsquery('english', \${$qIdx})) * 100.0)
                    + (importance::double precision * 0.5)
                    + (turn::double precision * 0.25) DESC,
                    turn DESC,
                    id DESC
                 LIMIT \${$limIdx}",
                $params
            );
        };

        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $cleanQuery) . '%';
        $rows = $runSearch($cleanQuery, $like);

        // If multi-word AND query returns no rows, retry with OR-joined keywords for broader recall
        if ($rows === []) {
            $tokens = preg_split('/[^\p{L}\p{N}_-]+/u', $cleanQuery, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $tokens = array_values(array_unique(array_filter($tokens, static fn(string $t): bool => mb_strlen($t) >= 2)));
            if (count($tokens) > 1) {
                $orQuery = implode(' OR ', array_slice($tokens, 0, 10));
                $rows = $runSearch($orQuery, $like);
            }
        }

        return array_map([self::class, 'hydrateAiMemory'], $rows);
    }

    /**
     * Builds a fast, strictly FoW-safe operational digest over recent cna_events for one side.
     * Includes ONLY own-side events, public combats, dogfights, and non-enemy system events;
     * NEVER leaks hidden enemy rear logistics, convoys, dumps, or AI deliberations.
     *
     * @return array<string, mixed>
     */
    public function buildOperationalDigest(
        string $campaignId,
        string $side,
        int $currentTurn,
        int $lookbackTurns = 3
    ): array {
        $cleanSide = strtolower(trim($side));
        if (!in_array($cleanSide, ['axis', 'cw'], true)) {
            throw new \InvalidArgumentException("Invalid side for operational digest: '{$side}'. Must be 'axis' or 'cw'.");
        }

        $toTurn = max(1, $currentTurn);
        $fromTurn = max(1, $toTurn - max(0, $lookbackTurns));

        $axisActorSql = "(lower(actor) = 'axis' OR lower(actor) LIKE 'axis:%' OR lower(actor) LIKE 'convoy:axis:%' OR lower(actor) LIKE 'dump:axis:%' OR lower(actor) LIKE 'unit:de:%' OR lower(actor) LIKE 'unit:it:%' OR lower(actor) LIKE 'sq:de:%' OR lower(actor) LIKE 'sq:it:%' OR lower(coalesce(payload->>'side', '')) = 'axis')";
        $cwActorSql = "(lower(actor) = 'cw' OR lower(actor) LIKE 'cw:%' OR lower(actor) LIKE 'convoy:cw:%' OR lower(actor) LIKE 'dump:cw:%' OR lower(actor) LIKE 'unit:cw:%' OR lower(actor) LIKE 'sq:cw:%' OR lower(coalesce(payload->>'side', '')) = 'cw')";

        $ownActorSql = $cleanSide === 'axis' ? $axisActorSql : $cwActorSql;
        $enemyActorSql = $cleanSide === 'axis' ? $cwActorSql : $axisActorSql;

        $visibleSql = "(({$ownActorSql} AND lower(category) <> 'ai') OR lower(category) = 'combat' OR (lower(category) = 'system' AND NOT {$enemyActorSql}) OR (lower(category) = 'air' AND (summary ILIKE '%dogfight%' OR summary ILIKE '%air-to-air%' OR coalesce(cause, '') ILIKE '%dogfight%')))";

        $agg = Database::fetchOne(
            $this->db,
            "SELECT
                COUNT(*) FILTER (WHERE lower(category) = 'combat') AS combats,
                COUNT(*) FILTER (
                    WHERE (lower(category) = 'combat' OR {$ownActorSql})
                      AND (summary ILIKE '%eliminat%' OR summary ILIKE '%destroy%' OR coalesce(cause, '') ILIKE '%eliminat%')
                ) AS eliminations,
                COUNT(*) FILTER (
                    WHERE (lower(category) = 'combat' OR {$ownActorSql})
                      AND (summary ILIKE '%surrender%' OR coalesce(cause, '') ILIKE '%surrender%')
                ) AS surrenders,
                COUNT(*) FILTER (
                    WHERE lower(category) IN ('combat', 'air')
                      AND (summary ILIKE '%dogfight%' OR summary ILIKE '%air-to-air%' OR coalesce(cause, '') ILIKE '%dogfight%')
                ) AS dogfights,
                COUNT(*) FILTER (
                    WHERE {$ownActorSql}
                      AND (summary ILIKE '%dehydrat%' OR summary ILIKE '%water shortage%' OR coalesce(cause, '') ILIKE '%dehydrat%' OR coalesce(cause, '') ILIKE '%water_shortage%')
                ) AS own_dehydrations,
                COUNT(*) FILTER (
                    WHERE {$ownActorSql}
                      AND (summary ILIKE '%pasta%' OR coalesce(cause, '') ILIKE '%pasta%')
                ) AS own_pasta_shortages,
                COUNT(*) FILTER (
                    WHERE {$ownActorSql}
                      AND lower(category) IN ('logistics', 'movement')
                      AND (summary ILIKE '%convoy%' OR coalesce(cause, '') ILIKE '%convoy%' OR lower(actor) LIKE 'convoy:%')
                ) AS own_convoy_moves,
                COUNT(*) FILTER (
                    WHERE (lower(category) IN ('combat', 'system') OR {$ownActorSql})
                      AND (
                          (summary ILIKE '%port%' AND (summary ILIKE '%captur%' OR summary ILIKE '%flip%' OR summary ILIKE '%control%' OR summary ILIKE '%fell%' OR summary ILIKE '%seiz%'))
                          OR coalesce(cause, '') ILIKE '%port_flip%'
                          OR coalesce(cause, '') ILIKE '%port_capture%'
                      )
                ) AS port_flips
             FROM cna_events
             WHERE campaign_id = $1
               AND turn >= $2
               AND turn <= $3
               AND {$visibleSql}",
            [$campaignId, $fromTurn, $toTurn]
        );

        $highlightRows = Database::fetchAll(
            $this->db,
            "SELECT turn, opstage, category, summary
             FROM cna_events
             WHERE campaign_id = $1
               AND turn >= $2
               AND turn <= $3
               AND {$visibleSql}
               AND coalesce(cause, '') NOT IN ('phase_advance', 'turn_advance', 'opstage_advance')
             ORDER BY
                CASE
                    WHEN summary ILIKE '%eliminat%' OR summary ILIKE '%surrender%' OR summary ILIKE '%port%' THEN 3
                    WHEN lower(category) = 'combat' OR summary ILIKE '%dehydrat%' OR summary ILIKE '%pasta%' OR summary ILIKE '%dogfight%' THEN 2
                    ELSE 1
                END DESC,
                turn DESC,
                seq DESC
             LIMIT 8",
            [$campaignId, $fromTurn, $toTurn]
        );

        $highlights = [];
        foreach ($highlightRows as $h) {
            $summary = trim((string) ($h['summary'] ?? ''));
            if ($summary === '') {
                continue;
            }
            $highlights[] = sprintf(
                'GT %d.%d [%s] %s',
                (int) $h['turn'],
                (int) $h['opstage'],
                (string) $h['category'],
                mb_substr($summary, 0, 180)
            );
        }

        return [
            'side' => $cleanSide,
            'from_turn' => $fromTurn,
            'to_turn' => $toTurn,
            'combats' => (int) ($agg['combats'] ?? 0),
            'eliminations' => (int) ($agg['eliminations'] ?? 0),
            'surrenders' => (int) ($agg['surrenders'] ?? 0),
            'dogfights' => (int) ($agg['dogfights'] ?? 0),
            'own_dehydrations' => (int) ($agg['own_dehydrations'] ?? 0),
            'own_pasta_shortages' => (int) ($agg['own_pasta_shortages'] ?? 0),
            'own_convoy_moves' => (int) ($agg['own_convoy_moves'] ?? 0),
            'port_flips' => (int) ($agg['port_flips'] ?? 0),
            'recent_highlights' => $highlights,
        ];
    }

    /**
     * Emits a PostgreSQL LISTEN/NOTIFY wakeup signal so scripts/worker.php responds immediately.
     * Non-fatal errors are safely swallowed so writes never fail due to notification issues.
     */
    public function notifyCampaignWake(string $campaignId, string $reason = 'update'): void
    {
        try {
            $payload = self::encodeJson([
                'campaign_id' => $campaignId,
                'reason' => $reason,
            ]);
            Database::query($this->db, "SELECT pg_notify('cna_campaign_wake', \$1)", [$payload]);
        } catch (\Throwable) {
            // Non-fatal wakeup signal; worker also polls on interval.
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrateCampaign(array $row, bool $includeState): array
    {
        $out = [
            'id' => (string) ($row['id'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'scenario_id' => (string) ($row['scenario_id'] ?? ''),
            'mode' => (string) ($row['mode'] ?? 'spectator'),
            'human_side' => $row['human_side'] ?? null,
            'human_roles' => self::decodeJson((string) ($row['human_roles'] ?? '[]')),
            'fow_tainted' => ($row['fow_tainted'] ?? false) === 't' || ($row['fow_tainted'] ?? false) === true,
            'parent_campaign_id' => $row['parent_campaign_id'] ?? null,
            'branch_seq' => isset($row['branch_seq']) ? (int) $row['branch_seq'] : null,
            'turn' => (int) ($row['turn'] ?? 1),
            'opstage' => (int) ($row['opstage'] ?? 1),
            'phase' => (string) ($row['phase'] ?? ''),
            'status' => (string) ($row['status'] ?? 'paused'),
            'auto_run' => ($row['auto_run'] ?? false) === 't' || ($row['auto_run'] ?? false) === true,
            'speed_ms' => (int) ($row['speed_ms'] ?? 1500),
            'seed' => (int) ($row['seed'] ?? 0),
            'commander_roster' => self::decodeJson($row['commander_roster'] ?? '{}'),
            'council_progress' => self::decodeJson($row['council_progress'] ?? '{}'),
            'ai_config' => self::decodeJson((string) ($row['ai_config'] ?? '{}')),
            'seq' => (int) ($row['seq'] ?? 0),
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
        if ($includeState && array_key_exists('state_json', $row)) {
            $out['state'] = self::decodeJson((string) $row['state_json']);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrateEvent(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'campaign_id' => (string) $row['campaign_id'],
            'seq' => (int) $row['seq'],
            'turn' => (int) $row['turn'],
            'opstage' => (int) $row['opstage'],
            'phase' => (string) $row['phase'],
            'category' => (string) $row['category'],
            'actor' => (string) $row['actor'],
            'rule_ref' => $row['rule_ref'] ?? null,
            'summary' => (string) $row['summary'],
            'cause' => $row['cause'] ?? null,
            'prev' => $row['prev_value'] !== null ? self::decodeJson((string) $row['prev_value']) : null,
            'next' => $row['next_value'] !== null ? self::decodeJson((string) $row['next_value']) : null,
            'payload' => self::decodeJson((string) ($row['payload'] ?? '{}')),
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrateCheckpoint(array $row, bool $includeState): array
    {
        $out = [
            'id' => (int) $row['id'],
            'campaign_id' => (string) $row['campaign_id'],
            'seq' => (int) $row['seq'],
            'turn' => (int) $row['turn'],
            'opstage' => (int) $row['opstage'],
            'phase' => (string) $row['phase'],
            'kind' => (string) $row['kind'],
            'label' => $row['label'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
        if ($includeState && array_key_exists('state_json', $row)) {
            $out['state'] = self::decodeJson((string) $row['state_json']);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrateAiMessage(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'campaign_id' => (string) $row['campaign_id'],
            'seq' => (int) $row['seq'],
            'turn' => (int) $row['turn'],
            'opstage' => (int) $row['opstage'],
            'phase' => (string) $row['phase'],
            'side' => (string) $row['side'],
            'role' => (string) $row['role'],
            'recipient' => $row['recipient'] ?? null,
            'kind' => (string) $row['kind'],
            'content' => (string) $row['content'],
            'structured' => self::decodeJson((string) ($row['structured_json'] ?? '{}')),
            'provider' => $row['provider'] ?? null,
            'model' => $row['model'] ?? null,
            'latency_ms' => isset($row['latency_ms']) ? (int) $row['latency_ms'] : null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrateDirective(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'campaign_id' => (string) $row['campaign_id'],
            'side' => (string) $row['side'],
            'role' => (string) $row['role'],
            'turn' => (int) $row['turn'],
            'opstage' => (int) $row['opstage'],
            'priority' => (int) $row['priority'],
            'objective' => (string) $row['objective'],
            'target_hexes' => self::decodeJson((string) ($row['target_hexes'] ?? '[]')),
            'directive' => self::decodeJson((string) ($row['directive_json'] ?? '{}')),
            'active' => ($row['active'] ?? false) === 't' || ($row['active'] ?? false) === true,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrateCouncilSession(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'campaign_id' => (string) $row['campaign_id'],
            'seq' => (int) ($row['seq'] ?? 0),
            'turn' => (int) $row['turn'],
            'opstage' => (int) $row['opstage'],
            'phase' => (string) ($row['phase'] ?? ''),
            'side' => (string) $row['side'],
            'reason' => (string) ($row['reason'] ?? 'game_turn_start'),
            'rounds_count' => (int) ($row['rounds_count'] ?? 1),
            'disputes_count' => (int) ($row['disputes_count'] ?? 0),
            'consensus_posture' => $row['consensus_posture'] ?? null,
            'summary' => (string) ($row['summary'] ?? ''),
            'transcript' => self::decodeJson((string) ($row['transcript_json'] ?? '[]')),
            'latency_ms' => (int) ($row['latency_ms'] ?? 0),
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrateAiDecision(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'campaign_id' => (string) $row['campaign_id'],
            'seq' => (int) ($row['seq'] ?? 0),
            'turn' => (int) $row['turn'],
            'opstage' => (int) $row['opstage'],
            'phase' => (string) $row['phase'],
            'side' => (string) $row['side'],
            'role' => (string) $row['role'],
            'decision_key' => (string) $row['decision_key'],
            'baseline_id' => (string) $row['baseline_id'],
            'chosen_id' => (string) $row['chosen_id'],
            'source' => (string) ($row['source'] ?? 'baseline'),
            'confidence' => $row['confidence'] !== null ? (float) $row['confidence'] : null,
            'reason' => $row['reason'] ?? null,
            'rationale' => $row['rationale'] ?? null,
            'candidates' => self::decodeJson((string) ($row['candidates_json'] ?? '[]')),
            'provider' => $row['provider'] ?? null,
            'model' => $row['model'] ?? null,
            'latency_ms' => (int) ($row['latency_ms'] ?? 0),
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrateAiMemory(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'campaign_id' => (string) $row['campaign_id'],
            'seq' => (int) ($row['seq'] ?? 0),
            'side' => (string) $row['side'],
            'role' => (string) ($row['role'] ?? 'cinc'),
            'turn' => (int) $row['turn'],
            'opstage' => (int) ($row['opstage'] ?? 1),
            'kind' => (string) ($row['kind'] ?? 'aar_lesson'),
            'sector_hex' => $row['sector_hex'] ?? null,
            'importance' => (int) ($row['importance'] ?? 50),
            'summary' => (string) $row['summary'],
            'tags' => self::decodeJson((string) ($row['tags'] ?? '[]')),
            'metadata' => self::decodeJson((string) ($row['metadata_json'] ?? '{}')),
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    private static function encodeJson(mixed $value): string
    {
        $clean = self::stripNullBytes($value);
        $json = json_encode(
            $clean,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE
        );
        if ($json === false) {
            throw new RuntimeException('JSON encoding failed: ' . json_last_error_msg());
        }
        return str_replace(['\\u0000', "\0"], '', $json);
    }

    private static function stripNullBytes(mixed $value): mixed
    {
        if (is_string($value)) {
            return str_replace("\0", '', $value);
        }
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $cleanKey = is_string($k) ? str_replace("\0", '', $k) : $k;
                $out[$cleanKey] = self::stripNullBytes($v);
            }
            return $out;
        }
        return $value;
    }

    /**
     * @return mixed
     */
    private static function decodeJson(string $json): mixed
    {
        if ($json === '') {
            return [];
        }
        $decoded = json_decode($json, true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new RuntimeException('JSON decoding failed: ' . json_last_error_msg());
        }
        return $decoded;
    }

    // Update just one army, even if a worker advanced the simulation during model inference.
    public function applyCommanderOrder(string $cid, string $side, array $order): void
    {
        Database::query($this->db, "UPDATE cna_campaigns SET state_json = jsonb_set(state_json, '{ai_directives}',
            COALESCE(state_json->'ai_directives', '{}'::jsonb) || jsonb_build_object($2::text, $3::jsonb))
            WHERE id = $1", [$cid, $side, self::encodeJson($order)]);
    }

    public function setCouncilProgress(string $cid, array $progress): void
    {
        Database::query($this->db, 'UPDATE cna_campaigns SET council_progress = $2::jsonb WHERE id = $1',
            [$cid, self::encodeJson($progress)]);
    }

    public function getAiCredibility(string $cid, ?string $side = null): array
    {
        $rows = Database::fetchAll($this->db, 'SELECT * FROM cna_ai_credibility
            WHERE campaign_id = $1 AND ($2::text IS NULL OR side = $2)', [$cid, $side]);
        $scores = [];
        foreach ($rows as $row) {
            $scores[$row['side']][$row['role']] = [
                'score' => (float) $row['score'], 'hits' => (int) $row['hits'], 'misses' => (int) $row['misses'],
            ] + $row;
        }
        $out = [];
        foreach ($side === null ? ['axis', 'cw'] : [$side] as $army) {
            foreach (Config::STAFF_ROLES as $role) {
                $out[] = $scores[$army][$role] ?? [
                    'campaign_id' => $cid, 'side' => $army, 'role' => $role, 'score' => 50.0,
                    'hits' => 0, 'misses' => 0, 'last_reason' => '', 'updated_at' => null,
                ];
            }
        }
        return $out;
    }

    public function updateAiCredibility(string $cid, string $side, string $role, float $delta, bool $isHit, string $reason): void
    {
        Database::query($this->db, 'INSERT INTO cna_ai_credibility AS c
            (campaign_id, side, role, score, hits, misses, last_reason)
            VALUES ($1,$2,$3,GREATEST(10, LEAST(95, 50 + $4::float8)), $5,$6,$7)
            ON CONFLICT (campaign_id, side, role) DO UPDATE SET
            score = GREATEST(10, LEAST(95, c.score + $4::float8)), hits = c.hits + excluded.hits,
            misses = c.misses + excluded.misses, last_reason = excluded.last_reason, updated_at = NOW()',
            [$cid, $side, $role, $delta, (int) $isHit, (int) !$isHit, $reason]);
    }

    public function getSectorThreats(string $cid, ?string $side = null, int $limit = 15): array
    {
        $rows = Database::fetchAll($this->db, 'SELECT t.*, threat_score * power(0.84::float8,
            GREATEST(0, c.turn - last_turn)) AS heat FROM cna_ai_sector_threats t
            JOIN cna_campaigns c ON c.id = t.campaign_id
            WHERE campaign_id = $1 AND ($2::text IS NULL OR side = $2)
            ORDER BY heat DESC, side, hex LIMIT $3', [$cid, $side, max(1, min(100, $limit))]);
        foreach ($rows as &$row) {
            $row['threat_score'] = (float) $row['heat'];
            unset($row['heat']);
            foreach (['losses', 'enemy_kills', 'last_turn'] as $key) {
                $row[$key] = (int) $row[$key];
            }
        }
        return $rows;
    }

    public function recordSectorThreat(string $cid, string $side, string $hex, float $threatDelta,
        int $lossesDelta, int $killsDelta, int $turn, string $note): void
    {
        Database::query($this->db, 'INSERT INTO cna_ai_sector_threats AS t
            (campaign_id, side, hex, threat_score, losses, enemy_kills, last_turn, note)
            VALUES ($1,$2,$3,$4,$5,$6,$7,$8)
            ON CONFLICT (campaign_id, side, hex) DO UPDATE SET
            threat_score = t.threat_score * power(0.84::float8, GREATEST(0, excluded.last_turn - t.last_turn))
                + excluded.threat_score, losses = t.losses + excluded.losses,
            enemy_kills = t.enemy_kills + excluded.enemy_kills, last_turn = excluded.last_turn,
            note = excluded.note, updated_at = NOW()',
            [$cid, $side, $hex, $threatDelta, $lossesDelta, $killsDelta, $turn, $note]);
    }

    public function turnOutcomes(string $cid, int $turn): array
    {
        return array_map(self::hydrateEvent(...), Database::fetchAll($this->db,
            "SELECT * FROM cna_events WHERE campaign_id = $1 AND turn = $2 AND
            (category = 'combat' OR cause IN ('port_captured','air_bombardment','air_to_air_combat','unit_eliminated','salt_marsh_abandonment') OR cause LIKE 'convoy%')",
            [$cid, $turn]));
    }

    public function mapEvents(string $cid, int $seq, int $stage): array
    {
        return array_map(self::hydrateEvent(...), Database::fetchAll($this->db,
            "SELECT * FROM cna_events WHERE campaign_id = $1 AND seq <= $2
             AND turn * 3 + opstage BETWEEN $3::int - 1 AND $3
             AND (category = 'combat' OR cause IN ('assign_air_mission','convoy_move'))
             ORDER BY seq DESC LIMIT 600", [$cid, $seq, $stage]));
    }

    public function turningPoints(string $cid, ?string $side): array
    {
        $rows = Database::fetchAll($this->db, "SELECT seq, turn, opstage, actor, summary, payload->>'hex' AS hex,
            CASE WHEN cause LIKE 'rommel%' THEN 'rommel'
                 WHEN cause IN ('port_flip','port_captured') THEN 'port_flip'
                 WHEN cause IN ('operation','staff_directive') THEN 'operation'
                 ELSE 'major_battle' END AS kind
            FROM cna_events WHERE campaign_id = $1
            AND ($2::text IS NULL OR split_part(actor, ':', 1) = $2 OR (category = 'system' AND cause LIKE 'rommel%'))
            AND (cause LIKE 'rommel%' OR cause IN ('port_flip','port_captured','operation','staff_directive')
                 OR (category = 'combat' AND (cause IN ('unit_eliminated','close_assault')
                     OR summary LIKE 'Close Assault%' OR next_value->>'status' = 'surrendered')))
            ORDER BY CASE WHEN cause LIKE 'rommel%' OR cause IN ('port_flip','port_captured') THEN 0
                 WHEN summary LIKE 'Close Assault%' THEN 1 WHEN category = 'combat' THEN 2 ELSE 3 END,
                 seq DESC LIMIT 35", [$cid, $side]);
        $pins = [];
        foreach ($rows as $row) {
            $army = explode(':', $row['actor'])[0];
            preg_match('/\b[A-E]\d{4}\b/', $row['summary'], $match);
            $pins[] = array_filter(['seq' => (int) $row['seq'], 'turn' => (int) $row['turn'],
                'opstage' => (int) $row['opstage'], 'kind' => $row['kind'], 'label' => mb_substr($row['summary'], 0, 140),
                'hex' => $row['hex'] ?? $match[0] ?? null, 'side' => in_array($army, ['cw','axis'], true) ? $army : null],
                static fn ($value) => $value !== null);
        }
        usort($pins, static fn ($a, $b) => $a['seq'] <=> $b['seq']);
        return $pins;
    }
}
