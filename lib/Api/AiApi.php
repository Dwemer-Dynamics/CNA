<?php
declare(strict_types=1);

namespace CNA\Api;

use CNA\App\CampaignStore;
use CNA\App\Database;
use CNA\AI\CommandStaff;
use CNA\AI\LlmClient;
use CNA\App\Config;
use CNA\App\ConfigWriter;
use CNA\Data\DataLoader;
use CNA\Engine\FogOfWar;
use CNA\Engine\GameState;
use InvalidArgumentException;
use OutOfBoundsException;

/**
 * AI Command Staff dispatches, human commander directive routing, and LLM connector testing API.
 * Cleanly decoupled from CNA\AI\LlmClient and CNA\AI\CommandStaff via class_exists / constructor injection.
 */
final class AiApi
{
    private FogOfWar $fow;
    private ?object $llmClient;
    private ?object $commandStaff;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(
        private readonly ?CampaignStore $store,
        private readonly DataLoader $data,
        private readonly array $config,
        ?object $llmClient = null,
        ?object $commandStaff = null,
        ?FogOfWar $fow = null
    ) {
        $this->llmClient = $llmClient;
        $this->commandStaff = $commandStaff;
        $this->fow = $fow ?? new FogOfWar();
    }

    /**
     * Lists in-character AI staff messages/sitreps/dispatches for a campaign.
     *
     * @return array<string, mixed>
     */
    public function staffMessages(
        string $campaignId,
        ?string $side = null,
        int $limit = 60,
        ?int $afterId = null
    ): array {
        if ($this->store === null) {
            throw new \RuntimeException('CampaignStore is not configured.');
        }

        $campaign = $this->store->getCampaign($campaignId, false);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $cleanSide = $side !== null && $side !== '' ? strtolower(trim($side)) : 'all';
        if (!in_array($cleanSide, ['all', 'axis', 'cw'], true)) {
            throw new InvalidArgumentException("Invalid side filter: '{$cleanSide}'.");
        }

        // Strict Fog of War: player mode may only read own staff dispatches
        if (($campaign['mode'] ?? '') === 'player' && is_string($campaign['human_side'] ?? null)) {
            $cleanSide = (string) $campaign['human_side'];
        }

        $messages = $this->store->listAiMessages(
            $campaignId,
            $cleanSide === 'all' ? null : $cleanSide,
            max(1, min($limit, 500)),
            $afterId
        );

        return [
            'campaign_id' => $campaignId,
            'side' => $cleanSide,
            'count' => count($messages),
            'messages' => $messages,
        ];
    }

    /**
     * Lists recorded AI decision points for a campaign (strictly FoW-filtered in player mode).
     *
     * @return array<string, mixed>
     */
    public function decisions(
        string $campaignId,
        ?string $side = null,
        int $limit = 80,
        ?int $afterId = null
    ): array {
        if ($this->store === null) {
            throw new \RuntimeException('CampaignStore is not configured.');
        }

        $campaign = $this->store->getCampaign($campaignId, false);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $cleanSide = $side !== null && $side !== '' ? strtolower(trim($side)) : 'all';
        if (!in_array($cleanSide, ['all', 'axis', 'cw'], true)) {
            throw new InvalidArgumentException("Invalid side filter: '{$cleanSide}'.");
        }

        // Strict Fog of War: player mode may only read own AI decisions
        if (($campaign['mode'] ?? '') === 'player' && is_string($campaign['human_side'] ?? null)) {
            $cleanSide = (string) $campaign['human_side'];
        }

        $decisions = $this->store->listAiDecisions(
            $campaignId,
            $cleanSide === 'all' ? null : $cleanSide,
            max(1, min($limit, 500)),
            $afterId
        );

        return [
            'campaign_id' => $campaignId,
            'side' => $cleanSide,
            'count' => count($decisions),
            'decisions' => $decisions,
        ];
    }

    /**
     * Queries persistent AI institutional memory for a campaign (strictly FoW-filtered in player mode).
     *
     * @return array<string, mixed>
     */
    public function memory(
        string $campaignId,
        ?string $side = null,
        ?string $query = null,
        int $limit = 20
    ): array {
        if ($this->store === null) {
            throw new \RuntimeException('CampaignStore is not configured.');
        }

        $campaign = $this->store->getCampaign($campaignId, false);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $cleanSide = $side !== null && $side !== '' ? strtolower(trim($side)) : 'all';
        if (!in_array($cleanSide, ['all', 'axis', 'cw'], true)) {
            throw new InvalidArgumentException("Invalid side filter: '{$cleanSide}'.");
        }

        // Strict Fog of War: player mode may only read own institutional memory
        if (($campaign['mode'] ?? '') === 'player' && is_string($campaign['human_side'] ?? null)) {
            $cleanSide = (string) $campaign['human_side'];
        }

        $cleanQuery = $query !== null && trim($query) !== '' ? trim($query) : null;
        $clampedLimit = max(1, min($limit, 100));

        if ($cleanSide === 'all') {
            $axisMem = $this->store->queryAiMemory($campaignId, 'axis', $cleanQuery, $clampedLimit);
            $cwMem = $this->store->queryAiMemory($campaignId, 'cw', $cleanQuery, $clampedLimit);
            $memories = array_merge($axisMem, $cwMem);
            usort($memories, static function (array $a, array $b): int {
                return [(int) ($b['turn'] ?? 0), (int) ($b['importance'] ?? 0), (int) ($b['id'] ?? 0)]
                    <=> [(int) ($a['turn'] ?? 0), (int) ($a['importance'] ?? 0), (int) ($a['id'] ?? 0)];
            });
            $memories = array_slice($memories, 0, $clampedLimit);
        } else {
            $memories = $this->store->queryAiMemory($campaignId, $cleanSide, $cleanQuery, $clampedLimit);
        }

        return [
            'campaign_id' => $campaignId,
            'side' => $cleanSide,
            'query' => $cleanQuery,
            'count' => count($memories),
            'memories' => $memories,
        ];
    }

    /**
     * Lists recorded AI command council sessions for a campaign (strictly FoW-filtered in player mode).
     *
     * @return array<string, mixed>
     */
    public function councils(
        string $campaignId,
        ?string $side = null,
        int $limit = 30
    ): array {
        if ($this->store === null) {
            throw new \RuntimeException('CampaignStore is not configured.');
        }

        $campaign = $this->store->getCampaign($campaignId, false);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $cleanSide = $side !== null && $side !== '' ? strtolower(trim($side)) : 'all';
        if (!in_array($cleanSide, ['all', 'axis', 'cw'], true)) {
            throw new InvalidArgumentException("Invalid side filter: '{$cleanSide}'.");
        }

        // Strict Fog of War: player mode may only read own command council transcripts
        if (($campaign['mode'] ?? '') === 'player' && is_string($campaign['human_side'] ?? null)) {
            $cleanSide = (string) $campaign['human_side'];
        }

        $councils = $this->store->listCouncilSessions(
            $campaignId,
            $cleanSide === 'all' ? null : $cleanSide,
            max(1, min($limit, 200))
        );

        return [
            'campaign_id' => $campaignId,
            'side' => $cleanSide,
            'count' => count($councils),
            'councils' => $councils,
        ];
    }

    /**
     * Routes a human commander message/directive to AI CommandStaff and persists
     * both the human dispatch, the AI staff reply, and any resulting active directive.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function staffDirective(string $campaignId, array $payload): array
    {
        if ($this->store === null) {
            throw new \RuntimeException('CampaignStore is not configured.');
        }

        $campaign = $this->store->getCampaign($campaignId, true);
        if ($campaign === null) {
            throw new OutOfBoundsException("Campaign not found: {$campaignId}");
        }

        $side = strtolower(trim((string) ($payload['side'] ?? ($campaign['human_side'] ?? 'axis'))));
        if (!in_array($side, ['axis', 'cw'], true)) {
            throw new InvalidArgumentException("Invalid side: '{$side}'. Must be 'axis' or 'cw'.");
        }
        if (($campaign['mode'] ?? '') === 'player' && is_string($campaign['human_side'] ?? null) && $campaign['human_side'] !== $side) {
            throw new InvalidArgumentException("In player mode you may only message your own command staff ({$campaign['human_side']}).");
        }

        $role = strtolower(trim((string) ($payload['role'] ?? 'cinc')));
        if (!in_array($role, Config::STAFF_ROLES, true)) {
            throw new InvalidArgumentException('Invalid staff role. Allowed: ' . implode(', ', Config::STAFF_ROLES));
        }

        $message = trim((string) ($payload['message'] ?? ''));
        if ($message === '' || mb_strlen($message) > 4000) {
            throw new InvalidArgumentException('Directive message must be 1-4000 characters.');
        }

        $state = GameState::fromArray($campaign['state']);
        $seq = (int) ($campaign['seq'] ?? 0);

        // 1. Persist human commander's outgoing message
        $humanMsg = $this->store->addAiMessage($campaignId, [
            'seq' => $seq,
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
            'phase' => $state->phase(),
            'side' => $side,
            'role' => 'commander',
            'recipient' => $role,
            'kind' => 'human_directive',
            'content' => $message,
            'structured' => ['target_role' => $role],
            'provider' => 'human',
            'model' => null,
            'latency_ms' => 0,
        ]);

        // 2. Route to CNA\AI\CommandStaff (or built-in deterministic fallback)
        $startedAt = microtime(true);
        $issue = ($payload['issue_order'] ?? ($role === 'cinc')) === true
            && ($role === 'cinc' || in_array($campaign['mode'], ['player', 'takeover'], true));
        $cfg = $this->config;
        if ($campaign['commander_roster']) {
            $cfg['llm']['commanders'] = $campaign['commander_roster'];
        }
        $this->commandStaff ??= new CommandStaff($this->llmClient instanceof LlmClient ? $this->llmClient : new LlmClient($cfg));
        if ($this->commandStaff instanceof CommandStaff) {
            $this->commandStaff->llm()->useRoster($cfg['llm']['commanders'] ?? []);
        }
        $staffResponse = $this->consultCommandStaff($state, $side, $issue ? 'cinc' : $role, $message);
        $applied = null;
        $reactions = [];
        if ($issue) {
            $applied = CommandStaff::compileOrder($message, $staffResponse['directive'] ?? [], $this->data->mapGraph(), $side);
            $applied['phase_turn'] = $state->turn();
            $applied['recent_port_captures'] = $campaign['state']['ai_directives'][$side]['recent_port_captures'] ?? [];
            $applied['sector_threats'] = array_column($this->store->getSectorThreats($campaignId, $side, 6), 'threat_score', 'hex');
            $staffResponse['directive'] = $staffResponse['structured'] = $applied;
            $staffResponse['target_hexes'] = $applied['priority_hexes'];
            $staffResponse['objective'] = $applied['objective'];
            $staffResponse['priority'] = 100;
            $role = 'cinc';
            if (str_starts_with($staffResponse['provider'] ?? 'mock', 'mock')) {
                $staffResponse['content'] = sprintf('Orders received. %s posture at %s. First priority goes to %s.',
                    ucfirst($applied['posture']), $applied['schwerpunkt_hex'] ?? 'the front', $applied['supply_priority']);
            }
        } elseif (array_key_exists('issue_order', $payload)) {
            $staffResponse['directive']['advisory_only'] = true;
        }
        $latencyMs = isset($staffResponse['latency_ms'])
            ? (int) $staffResponse['latency_ms']
            : (int) round((microtime(true) - $startedAt) * 1000);

        // 3. Persist AI staff reply
        $replyMsg = $this->store->addAiMessage($campaignId, [
            'seq' => $seq,
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
            'phase' => $state->phase(),
            'side' => $side,
            'role' => $role,
            'recipient' => 'commander',
            'kind' => (string) ($staffResponse['kind'] ?? 'staff_reply'),
            'content' => (string) ($staffResponse['content'] ?? 'Acknowledged, sir. Orders logged.'),
            'structured' => is_array($staffResponse['structured'] ?? null) ? $staffResponse['structured'] : [],
            'provider' => (string) ($staffResponse['provider'] ?? Config::effectiveLlmConfig($this->config, $role)['mode']),
            'model' => isset($staffResponse['model']) ? (string) $staffResponse['model'] : null,
            'latency_ms' => $latencyMs,
        ]);

        // 4. Persist structured active directive
        $targetHexes = self::extractHexIds($message);
        if (isset($staffResponse['target_hexes']) && is_array($staffResponse['target_hexes'])) {
            $targetHexes = array_values(array_unique(array_merge($targetHexes, array_map('strval', $staffResponse['target_hexes']))));
        }

        $objective = (string) ($staffResponse['objective'] ?? mb_substr($message, 0, 240));
        $priority = max(1, min(100, (int) ($staffResponse['priority'] ?? 75)));

        $directive = $this->store->addDirective($campaignId, [
            'side' => $side,
            'role' => $role,
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
            'priority' => $priority,
            'objective' => $objective,
            'target_hexes' => $targetHexes,
            'directive' => is_array($staffResponse['directive'] ?? null)
                ? $staffResponse['directive']
                : [
                    'source' => 'human_commander',
                    'message' => $message,
                    'reply_summary' => $replyMsg['content'],
                    'target_hexes' => $targetHexes,
                ],
            'active' => empty($staffResponse['directive']['advisory_only']),
        ], empty($staffResponse['directive']['advisory_only']));

        if ($applied !== null) {
            $applied['order_id'] = $directive['id'];
            $this->store->applyCommanderOrder($campaignId, $side, $applied);
            $sector = $applied['schwerpunkt_hex'] ?? 'the front';
            $responses = [];
            if (preg_match('/\b(bomb|interdict|cap|malta|cas)\b/i', $message)) {
                $responses['air'] = "Air staff standing by for {$applied['air_priority']} missions, sir.";
            }
            if (preg_match('/\b(water|fuel|pasta|stockpile)\b/i', $message)) {
                $responses['logistics'] = "I'll give {$applied['supply_priority']} first call on the lorries to $sector.";
            }
            $responses['frontline'] = "Brigades briefed for a {$applied['posture']} posture at $sector.";
            foreach (array_slice($responses, 0, 2, true) as $officer => $content) {
                $reactions[] = $this->store->addAiMessage($campaignId, [
                    'seq' => $seq, 'turn' => $state->turn(), 'opstage' => $state->opstage(), 'phase' => $state->phase(),
                    'side' => $side, 'role' => $officer, 'recipient' => 'cinc', 'kind' => 'staff_reaction',
                    'content' => $content, 'provider' => 'deterministic',
                ]);
            }
            $this->store->notifyCampaignWake($campaignId, 'human_cinc_directive');
        }

        $this->store->appendEvents($campaignId, [[
            'turn' => $state->turn(),
            'opstage' => $state->opstage(),
            'phase' => $state->phase(),
            'category' => 'ai',
            'actor' => "{$side}:{$role}",
            'summary' => sprintf('Commander directive to %s %s logged: %s', strtoupper($side), strtoupper($role), mb_substr($objective, 0, 140)),
            'cause' => 'staff_directive',
            'payload' => ['directive_id' => $directive['id'], 'target_hexes' => $targetHexes, 'hex' => $applied['schwerpunkt_hex'] ?? null],
        ]]);

        return [
            'campaign_id' => $campaignId,
            'applied_directive' => $applied,
            'staff_reactions' => $reactions,
            'human_message' => $humanMsg,
            'reply' => $replyMsg,
            'directive' => $directive,
            'directives' => $this->store->listDirectives($campaignId, $side, true),
        ];
    }

    /**
     * Runs a lightweight LLM connectivity test against the effective (or previewed) connector.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function llmTest(array $payload = []): array
    {
        $role = isset($payload['role']) && is_string($payload['role']) && in_array($payload['role'], Config::STAFF_ROLES, true)
            ? $payload['role']
            : null;

        $eff = Config::effectiveLlmConfig($this->config, $role);

        // Allow testing unsaved non-secret overrides (mode/provider, base_url, model)
        if (isset($payload['mode']) || isset($payload['provider'])) {
            $m = strtolower(trim((string) ($payload['mode'] ?? $payload['provider'])));
            if (!in_array($m, Config::LLM_MODES, true)) {
                throw new InvalidArgumentException('Invalid LLM mode. Allowed: ' . implode(', ', Config::LLM_MODES));
            }
            $eff['mode'] = $m;
        }
        if (isset($payload['base_url']) && is_string($payload['base_url'])) {
            $u = ConfigWriter::validateUrl($payload['base_url']);
            if ($u === null) {
                throw new InvalidArgumentException('Invalid base_url.');
            }
            $eff['base_url'] = $u;
        }
        if (isset($payload['model']) && is_string($payload['model'])) {
            $mod = ConfigWriter::validateModel($payload['model'], true);
            if ($mod === null) {
                throw new InvalidArgumentException('Invalid model name.');
            }
            $eff['model'] = $mod;
        }
        if (isset($payload['api_key']) && is_string($payload['api_key']) && trim($payload['api_key']) !== '') {
            $k = ConfigWriter::validateSecret($payload['api_key']);
            if ($k === null) {
                throw new InvalidArgumentException('Invalid api_key format.');
            }
            $eff['api_key'] = $k;
        }

        $startedAt = microtime(true);
        $client = $this->resolveLlmClient($eff);
        if ($client !== null) {
            try {
                if (method_exists($client, 'testConnection')) {
                    $res = $client->testConnection($eff);
                    $latency = isset($res['latency_ms']) ? (int) $res['latency_ms'] : (int) round((microtime(true) - $startedAt) * 1000);
                    return [
                        'ok' => (bool) ($res['ok'] ?? true),
                        'provider' => (string) ($res['provider'] ?? $eff['mode']),
                        'model' => (string) ($res['model'] ?? $eff['model']),
                        'latency_ms' => $latency,
                        'message' => (string) ($res['message'] ?? $res['reply'] ?? $res['error'] ?? 'LLM connection test succeeded.'),
                    ];
                }
                if (method_exists($client, 'complete')) {
                    $res = $client->complete(
                        [
                            ['role' => 'system', 'content' => 'You are a WWII North Africa headquarters signals officer. Reply in one short sentence.'],
                            ['role' => 'user', 'content' => 'Signals check: confirm radio contact from Cairo/Tripoli HQ.'],
                        ],
                        ['role' => $role ?? 'cinc', 'config' => array_merge($eff, ['max_tokens' => 48, 'temperature' => 0.1]), 'allow_fallback' => false]
                    );
                    $latency = isset($res['latency_ms']) ? (int) $res['latency_ms'] : (int) round((microtime(true) - $startedAt) * 1000);
                    return [
                        'ok' => (bool) ($res['ok'] ?? true),
                        'provider' => (string) ($res['provider'] ?? $eff['mode']),
                        'model' => (string) ($res['model'] ?? $eff['model']),
                        'latency_ms' => $latency,
                        'message' => (string) ($res['content'] ?? $res['text'] ?? 'Signals check confirmed.'),
                    ];
                }
            } catch (\Throwable $e) {
                return [
                    'ok' => false,
                    'provider' => (string) $eff['mode'],
                    'model' => (string) $eff['model'],
                    'latency_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                    'message' => 'LLM test failed: ' . $e->getMessage(),
                ];
            }
        }

        // Built-in fallback when LlmClient class is not loaded yet
        if ($eff['mode'] === 'mock') {
            return [
                'ok' => true,
                'provider' => 'mock',
                'model' => 'deterministic-staff-v1',
                'latency_ms' => 0,
                'message' => 'Mock LLM active — deterministic WWII command staff ready.',
            ];
        }

        return $this->probeOpenAiEndpoint($eff, $startedAt);
    }

    /**
     * @return array<string, mixed>
     */
    private function consultCommandStaff(GameState $state, string $side, string $role, string $message): array
    {
        $staff = $this->resolveCommandStaff();
        $filteredState = $this->fow->filter($state, $side, $this->data->mapGraph());

        if ($staff !== null) {
            if (method_exists($staff, 'respondToHumanDirective')) {
                try {
                    $res = $staff->respondToHumanDirective($state, $this->data, $side, $role, $message);
                    if (is_array($res)) {
                        $msgRec = is_array($res['message'] ?? null) ? $res['message'] : [];
                        $dirRec = is_array($res['directive'] ?? null) ? $res['directive'] : [];
                        return [
                            'kind' => (string) ($msgRec['kind'] ?? 'directive_reply'),
                            'content' => (string) ($msgRec['content'] ?? ($dirRec['objective'] ?? 'Directive logged.')),
                            'structured' => is_array($msgRec['structured'] ?? null) ? $msgRec['structured'] : [],
                            'provider' => (string) ($msgRec['provider'] ?? Config::effectiveLlmConfig($this->config, $role)['mode']),
                            'model' => isset($msgRec['model']) ? (string) $msgRec['model'] : null,
                            'latency_ms' => isset($msgRec['latency_ms']) ? (int) $msgRec['latency_ms'] : null,
                            'objective' => (string) ($dirRec['objective'] ?? mb_substr($message, 0, 240)),
                            'priority' => (int) ($dirRec['priority'] ?? 95),
                            'target_hexes' => is_array($dirRec['target_hexes'] ?? null) ? $dirRec['target_hexes'] : [],
                            'directive' => is_array($dirRec['directive'] ?? null) ? $dirRec['directive'] : [],
                        ];
                    }
                } catch (\Throwable) {
                    // Fall through to deterministic staff response so the API never breaks
                }
            }
            foreach (['handleHumanDirective', 'respondToDirective', 'issueDirective', 'consult'] as $method) {
                if (method_exists($staff, $method)) {
                    try {
                        $res = $staff->{$method}($state, $side, $role, $message);
                        if (is_array($res)) {
                            return $res;
                        }
                    } catch (\Throwable) {
                        // Fall through to deterministic staff response so the API never breaks
                    }
                }
            }
        }

        // Deterministic in-character fallback using the FoW-filtered perspective
        $friendlyCount = 0;
        $enemySpotted = 0;
        foreach (($filteredState['units'] ?? []) as $u) {
            if (($u['side'] ?? '') === $side && !empty($u['hex'])) {
                $friendlyCount++;
            } elseif (($u['side'] ?? '') !== $side && !empty($u['hex'])) {
                $enemySpotted++;
            }
        }

        $roleTitles = [
            'cinc' => $side === 'axis' ? 'Oberbefehlshaber / C-in-C' : 'Commander-in-Chief Middle East',
            'logistics' => 'Quartermaster & Logistics Officer',
            'air' => $side === 'axis' ? 'Fliegerführer Afrika' : 'Air Officer Commanding Desert Air Force',
            'frontline' => 'Forward Corps Commander',
            'rear' => 'Rear Area & Garrisons Officer',
        ];
        $title = $roleTitles[$role] ?? ucfirst($role);
        $hexes = self::extractHexIds($message);
        $hexClause = $hexes !== [] ? ' Priority sector hexes noted: ' . implode(', ', $hexes) . '.' : '';

        $content = sprintf(
            '[%s — GT %d/%d] Understood, sir. Directive logged and disseminated to %s staff. Current picture: %d friendly on-map units, %d spotted enemy contacts, weather %s.%s',
            $title,
            $state->turn(),
            $state->opstage(),
            strtoupper($side),
            $friendlyCount,
            $enemySpotted,
            (string) ($filteredState['weather']['condition'] ?? 'normal'),
            $hexClause
        );

        return [
            'kind' => 'staff_reply',
            'content' => $content,
            'objective' => mb_substr($message, 0, 240),
            'target_hexes' => $hexes,
            'priority' => 80,
            'provider' => Config::effectiveLlmConfig($this->config, $role)['mode'],
            'model' => Config::effectiveLlmConfig($this->config, $role)['model'] ?: 'deterministic-staff-v1',
            'structured' => [
                'acknowledged' => true,
                'role' => $role,
                'side' => $side,
                'target_hexes' => $hexes,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $eff
     */
    private function resolveLlmClient(array $eff): ?object
    {
        if ($this->llmClient !== null) {
            return $this->llmClient;
        }
        $class = 'CNA\\AI\\LlmClient';
        if (!class_exists($class)) {
            return null;
        }

        $ref = new \ReflectionClass($class);
        $ctor = $ref->getConstructor();
        if ($ctor === null || $ctor->getNumberOfRequiredParameters() === 0) {
            return $ref->newInstance();
        }

        $cfg = $this->config;
        $cfg['llm'] = array_merge($cfg['llm'] ?? [], $eff);
        $first = $ctor->getParameters()[0] ?? null;
        if ($first !== null && ($first->getType() instanceof \ReflectionNamedType) && $first->getType()->getName() === 'array') {
            return $ref->newInstance($cfg);
        }
        return null;
    }

    private function resolveCommandStaff(): ?object
    {
        if ($this->commandStaff !== null) {
            return $this->commandStaff;
        }
        $class = 'CNA\\AI\\CommandStaff';
        if (!class_exists($class)) {
            return null;
        }

        $ref = new \ReflectionClass($class);
        $ctor = $ref->getConstructor();
        if ($ctor === null || $ctor->getNumberOfRequiredParameters() === 0) {
            return $ref->newInstance();
        }

        $llm = $this->resolveLlmClient(Config::effectiveLlmConfig($this->config));
        $args = [];
        foreach ($ctor->getParameters() as $param) {
            $type = $param->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : null;
            $pName = strtolower($param->getName());
            if ($typeName === 'CNA\\AI\\LlmClient' && $llm !== null) {
                $args[] = $llm;
            } elseif ($typeName === DataLoader::class || $pName === 'data') {
                $args[] = $this->data;
            } elseif ($typeName === 'array' || $pName === 'config') {
                $args[] = $this->config;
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
     * Lightweight OpenAI-compatible HTTP probe used only if CNA\AI\LlmClient is absent.
     *
     * @param array<string, mixed> $eff
     * @return array<string, mixed>
     */
    private function probeOpenAiEndpoint(array $eff, float $startedAt): array
    {
        $mode = (string) $eff['mode'];
        $endpoint = match ($mode) {
            'dwemerllm' => $eff['base_url'] !== '' ? rtrim((string) $eff['base_url'], '/') : 'http://127.0.0.1:1234/v1/chat/completions',
            'openrouter' => $eff['base_url'] !== '' ? rtrim((string) $eff['base_url'], '/') : 'https://openrouter.ai/api/v1/chat/completions',
            default => rtrim((string) $eff['base_url'], '/'),
        };
        if ($endpoint !== '' && !str_ends_with($endpoint, '/chat/completions')) {
            $endpoint .= '/chat/completions';
        }
        if ($endpoint === '') {
            return [
                'ok' => false,
                'provider' => $mode,
                'model' => (string) $eff['model'],
                'latency_ms' => 0,
                'message' => "No base_url configured for LLM mode '{$mode}'.",
            ];
        }
        if (!function_exists('curl_init')) {
            return [
                'ok' => false,
                'provider' => $mode,
                'model' => (string) $eff['model'],
                'latency_ms' => 0,
                'message' => 'PHP curl extension is not available.',
            ];
        }

        $body = json_encode([
            'model' => (string) ($eff['model'] !== '' ? $eff['model'] : 'default'),
            'messages' => [
                ['role' => 'system', 'content' => 'Reply with one short confirmation sentence.'],
                ['role' => 'user', 'content' => 'Radio check from CNA Operations Room.'],
            ],
            'max_tokens' => 32,
            'temperature' => 0.1,
        ], JSON_UNESCAPED_SLASHES);

        $headers = ['Content-Type: application/json'];
        if (($eff['api_key'] ?? '') !== '') {
            $headers[] = 'Authorization: Bearer ' . $eff['api_key'];
        }

        $ch = curl_init($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => min(15, max(2, (int) ($eff['timeout_seconds'] ?? 15))),
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);

        $latency = (int) round((microtime(true) - $startedAt) * 1000);
        if (!is_string($raw) || $err !== '') {
            return [
                'ok' => false,
                'provider' => $mode,
                'model' => (string) $eff['model'],
                'latency_ms' => $latency,
                'message' => 'Connection error: ' . ($err !== '' ? $err : 'empty response'),
            ];
        }

        $decoded = json_decode($raw, true);
        if ($httpCode < 200 || $httpCode >= 300 || !is_array($decoded)) {
            $errMsg = is_array($decoded) ? (string) ($decoded['error']['message'] ?? "HTTP {$httpCode}") : "HTTP {$httpCode}";
            return [
                'ok' => false,
                'provider' => $mode,
                'model' => (string) $eff['model'],
                'latency_ms' => $latency,
                'message' => "Endpoint returned error: {$errMsg}",
            ];
        }

        $reply = trim((string) ($decoded['choices'][0]['message']['content'] ?? 'Connection verified.'));
        return [
            'ok' => true,
            'provider' => $mode,
            'model' => (string) ($decoded['model'] ?? $eff['model']),
            'latency_ms' => $latency,
            'message' => $reply,
        ];
    }

    /**
     * Extracts valid CNA hex IDs (e.g. C4807, D3714, E3613) mentioned in a commander directive.
     *
     * @return string[]
     */
    private static function extractHexIds(string $text): array
    {
        if (preg_match_all('/\b([A-EM]\d{4})\b/', strtoupper($text), $m) !== false && $m[1] !== []) {
            return array_values(array_unique($m[1]));
        }
        return [];
    }

    // CommandStaff also publishes a separate copy of each first-round objection.
    public const CALLS_SQL = <<<'SQL'
        SELECT *, coalesce(structured_json->>'council_round', structured_json->>'round', '1') AS council_round,
            (coalesce(provider, '') NOT IN ('', 'fallback', 'none')
             AND provider NOT LIKE 'mock%' AND coalesce(model, '') NOT LIKE 'mock%'
             AND coalesce(structured_json->>'fallback', 'false') <> 'true') AS real_call
        FROM cna_ai_messages
        WHERE campaign_id = $1 AND ($2::text IS NULL OR side = $2)
          AND coalesce(provider, '') NOT IN ('human', 'deterministic')
          AND kind <> 'human_directive'
          AND NOT (kind = 'disagreement' AND structured_json->>'council_round' IS NOT DISTINCT FROM '1'
                   AND structured_json ? 'disagreement')
        SQL;

    public function telemetry(string $campaignId, ?string $side = 'all'): array
    {
        $store = $this->store ?? throw new \RuntimeException('CampaignStore is not configured.');
        $campaign = $store->getCampaign($campaignId, false)
            ?? throw new OutOfBoundsException("Campaign not found: $campaignId");
        $cleanSide = strtolower(trim($side ?? 'all'));
        if ($campaign['mode'] === 'player') {
            $cleanSide = $campaign['human_side'] ?? throw new InvalidArgumentException('Player side required');
        }
        if (!in_array($cleanSide, ['axis', 'cw', 'all'], true)) {
            throw new InvalidArgumentException('Invalid side');
        }
        $db = $store->connection();
        $params = [$campaignId, $cleanSide === 'all' ? null : $cleanSide];
        $where = 'WHERE campaign_id = $1 AND ($2::text IS NULL OR side = $2)';
        $councils = Database::fetchScalar($db, "SELECT count(*) FROM cna_ai_councils $where", $params);
        // The stored brief is a proxy for prompt size. No original request or billing data is retained.
        $calls = Database::fetchAll($db, 'WITH messages AS (' . self::CALLS_SQL . ') ' . <<<'SQL'
            SELECT side, coalesce(nullif(model, ''), provider, 'unknown') AS model_name, provider,
                count(*) AS calls, count(*) FILTER (WHERE real_call) AS real_calls,
                count(*) FILTER (WHERE council_round = '2') AS rebuttals,
                count(*) FILTER (WHERE real_call AND latency_ms > 0) AS timed,
                sum(latency_ms) FILTER (WHERE real_call AND latency_ms > 0) AS elapsed,
                sum((octet_length(structured_json::text)+3)/4) FILTER (WHERE real_call) AS prompts,
                sum((octet_length(content)+3)/4) FILTER (WHERE real_call) AS completions
            FROM messages GROUP BY side, model_name, provider ORDER BY model_name
            SQL, $params);

        $empty = $total = ['calls' => 0, 'real_calls' => 0, 'fallbacks' => 0, 'rebuttals' => 0,
            'timed' => 0, 'elapsed' => 0, 'est_cost_usd' => 0.0];
        $sides = array_fill_keys($params[1] ? [$cleanSide] : ['axis', 'cw'], $total + ['models' => []]);
        $models = [];
        $prompt = $completion = 0;
        foreach ($calls as $row) {
            $model = $row['model_name'];
            $name = strtolower($model);
            [$input, $output] = match (true) {
                $row['provider'] === 'local', str_starts_with($name, 'local') => [0, 0],
                str_contains($name, 'deepseek-v4.1-flash') => [0.05, 0.24],
                str_contains($name, 'claude-haiku-5.5') => [0.10, 0.50],
                str_contains($name, 'qwen3.7-flash') => [0.03, 0.13],
                str_contains($name, 'mistral-small-3.2') => [0.075, 0.20],
                str_contains($name, 'glm-5.3-flash') => [0.075, 0.25],
                str_contains($name, 'gpt-4.1-mini') => [0.40, 1.60],
                str_contains($name, 'gpt-4.1-nano') => [0.10, 0.40],
                str_contains($name, 'gemini-2.5-flash-lite') => [0.10, 0.40],
                str_contains($name, 'gemini-2.5-flash') => [0.30, 2.50],
                str_contains($name, 'deepseek-v3.2') => [0.27, 1.10],
                str_contains($name, 'claude-opus') => [15, 75],
                str_contains($name, 'jev-1.13') => [0.10, 0.10],
                default => [0, 0],
            };
            $prompt += (int) $row['prompts'];
            $completion += (int) $row['completions'];
            $cost = ($input * (int) $row['prompts'] + $output * (int) $row['completions']) / 1_000_000;
            $models[$model] ??= $empty;
            $sides[$row['side']]['models'][$model] = $model;
            foreach ([&$total, &$models[$model], &$sides[$row['side']]] as &$bucket) {
                foreach (['calls', 'real_calls', 'rebuttals', 'timed', 'elapsed'] as $key) {
                    $bucket[$key] += (int) $row[$key];
                }
                $bucket['fallbacks'] += $row['calls'] - $row['real_calls'];
                $bucket['est_cost_usd'] += $cost;
            }
            unset($bucket);
        }
        $finish = static function (array $bucket): array {
            $bucket['avg_latency_ms'] = round($bucket['elapsed'] / max(1, $bucket['timed']), 2);
            $bucket['est_cost_usd'] = round($bucket['est_cost_usd'], 9);
            unset($bucket['elapsed'], $bucket['timed']);
            return $bucket;
        };
        $total = $finish($total);
        foreach ($models as $name => $bucket) {
            unset($bucket['rebuttals']);
            $models[$name] = ['model' => (string) $name] + $finish($bucket);
        }
        usort($models, static fn ($a, $b) => $b['calls'] <=> $a['calls']);
        foreach ($sides as $army => $bucket) {
            $bucket['models'] = array_values($bucket['models']);
            $sides[$army] = $finish($bucket);
        }

        $decisions = Database::fetchAll($db, "SELECT decision_key, count(*) AS total,
            count(*) FILTER (WHERE source = 'provider') AS provider,
            count(*) FILTER (WHERE source = 'provider' AND chosen_id <> baseline_id) AS overrides,
            avg(confidence) FILTER (WHERE source = 'provider') AS confidence,
            avg(latency_ms) FILTER (WHERE source = 'provider' AND latency_ms > 0) AS latency
            FROM cna_ai_decisions $where GROUP BY GROUPING SETS ((), (decision_key))", $params);
        $byKey = [];
        foreach ($decisions as $row) {
            $counts = ['total' => (int) $row['total'], 'provider' => (int) $row['provider'],
                'overrides' => (int) $row['overrides'], 'avg_confidence' => round((float) $row['confidence'], 4)];
            if ($row['decision_key'] !== null) {
                $byKey[$row['decision_key']] = $counts;
                continue;
            }
            $jev = [
                'total' => $counts['total'], 'provider' => $counts['provider'],
                'baseline' => $counts['total'] - $counts['provider'], 'override_count' => $counts['overrides'],
                'override_rate' => $counts['overrides'] / max(1, $counts['provider']),
                'avg_confidence' => $counts['avg_confidence'], 'avg_latency_ms' => round((float) $row['latency'], 2),
            ];
        }
        return [
            'campaign_id' => $campaignId, 'side' => $cleanSide, 'estimated' => true,
            'total_calls' => $total['calls'], 'real_llm_calls' => $total['real_calls'],
            'fallback_calls' => $total['fallbacks'], 'fallback_rate' => $total['fallbacks'] / max(1, $total['calls']),
            'councils_count' => (int) $councils, 'rebuttals_count' => $total['rebuttals'],
            'avg_latency_ms' => $total['avg_latency_ms'], 'est_prompt_tokens' => $prompt,
            'est_completion_tokens' => $completion, 'est_cost_usd' => $total['est_cost_usd'],
            'by_model' => $models, 'by_side' => $sides, 'jev' => $jev + ['by_key' => $byKey ?: (object) []],
        ];
    }


    public function learning(string $cid, ?string $side = 'all'): array
    {
        $campaign = $this->store->getCampaign($cid) ?? throw new OutOfBoundsException("Campaign not found: $cid");
        if ($campaign['mode'] === 'player') {
            $side = $campaign['human_side'] ?? throw new InvalidArgumentException('Player side required');
        }
        $side ??= 'all';
        if (!in_array($side, ['all', 'axis', 'cw'], true)) {
            throw new InvalidArgumentException('Invalid side');
        }
        $filter = $side === 'all' ? null : $side;
        $phases = $roster = [];
        foreach ($filter ? [$filter] : ['axis', 'cw'] as $army) {
            $roster[$army] = $campaign['commander_roster'][$army] ?? [];
            $phases[$army] = array_intersect_key($campaign['state']['ai_directives'][$army] ?? [], array_flip([
                'campaign_phase', 'phase_target_hex', 'phase_turns_remaining', 'recent_port_captures',
            ]));
        }
        $progress = $campaign['council_progress'];
        return [
            'campaign_id' => $cid, 'side' => $side, 'credibility' => $this->store->getAiCredibility($cid, $filter),
            'sector_threats' => $this->store->getSectorThreats($cid, $filter),
            'council_progress' => $filter && ($progress['side'] ?? $filter) !== $filter ? ['active' => false] : ($progress ?: ['active' => false, 'round' => 0]),
            'commander_roster' => $roster, 'campaign_phases' => $phases,
        ];
    }
}
