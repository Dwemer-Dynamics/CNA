<?php

declare(strict_types=1);

namespace CNA\AI;

use CNA\App\Config;

/**
 * Pure PHP 8.4 cURL HTTP client for DwemerDistro LLM connectors.
 *
 * Supported connector modes:
 * - mock:       Deterministic, context-aware in-character WWII desert-war staff dispatches & JSON directives
 * - dwemerllm:  DwemerDistro LLM Studio at http://127.0.0.1:1234/v1/chat/completions
 * - openrouter: https://openrouter.ai/api/v1/chat/completions
 * - openai:     https://api.openai.com/v1/chat/completions (or custom base_url)
 * - local:      Custom OpenAI-compatible endpoint at base_url
 *
 * Enforces strict timeouts, response size caps, disabled HTTP redirects, JSON structured output
 * extraction, and graceful local fallback if an external provider is unreachable.
 */
final class LlmClient
{
    public const string DEFAULT_DWEMERLLM_URL = 'http://127.0.0.1:1234/v1/chat/completions';
    public const string DEFAULT_OPENROUTER_URL = 'https://openrouter.ai/api/v1/chat/completions';
    public const string DEFAULT_OPENAI_URL = 'https://api.openai.com/v1/chat/completions';

    public const int MAX_RESPONSE_BYTES = 262144; // 256 KiB hard response cap
    public const int MIN_TIMEOUT_SECONDS = 2;
    public const int MAX_TIMEOUT_SECONDS = 60;

    /** @var array<string, mixed> */
    private array $config;

    /**
     * @param array<string, mixed> $config Full app config (with 'llm' key) or direct llm sub-config
     */
    public function __construct(array $config = [])
    {
        if (isset($config['llm']) && is_array($config['llm'])) {
            $this->config = $config;
        } else {
            $defaults = Config::defaults();
            $defaults['llm'] = array_replace_recursive($defaults['llm'], $config);
            $defaults['llm']['commanders'] = $config['commanders'] ?? [];
            $this->config = $defaults;
        }
    }

    /**
     * Resolves the effective LLM configuration for a given staff role.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    public function effectiveConfig(?string $role = null, array $overrides = [], ?string $side = null): array
    {
        $cfg = Config::effectiveLlmConfig($this->config, $role, $side);
        if ($side !== null && $role !== null) {
            $sideTimeout = $this->config['llm']['sides'][strtolower(trim($side))][$role]['timeout_seconds'] ?? null;
            if (is_numeric($sideTimeout)) {
                $cfg['timeout_seconds'] = (int) $sideTimeout;
            }
        }
        foreach (['mode', 'base_url', 'model', 'api_key'] as $k) {
            if (isset($overrides[$k]) && is_string($overrides[$k]) && $overrides[$k] !== '') {
                $cfg[$k] = $overrides[$k];
            }
        }
        if (isset($overrides['timeout_seconds']) && is_numeric($overrides['timeout_seconds'])) {
            $cfg['timeout_seconds'] = (int) $overrides['timeout_seconds'];
        }
        if (isset($overrides['max_tokens']) && is_numeric($overrides['max_tokens'])) {
            $cfg['max_tokens'] = (int) $overrides['max_tokens'];
        }
        if (isset($overrides['temperature']) && is_numeric($overrides['temperature'])) {
            $cfg['temperature'] = (float) $overrides['temperature'];
        }
        return $cfg;
    }

    /**
     * Resolves the chat completions endpoint URL for a connector mode.
     */
    public static function resolveEndpoint(string $mode, string $baseUrl = ''): string
    {
        $mode = strtolower(trim($mode));
        $base = trim($baseUrl);

        if ($mode === 'mock') {
            return '';
        }

        if ($base === '') {
            return match ($mode) {
                'dwemerllm' => self::DEFAULT_DWEMERLLM_URL,
                'openrouter' => self::DEFAULT_OPENROUTER_URL,
                'openai' => self::DEFAULT_OPENAI_URL,
                'local' => self::DEFAULT_DWEMERLLM_URL,
                default => '',
            };
        }

        $trimmed = rtrim($base, '/');
        if (str_ends_with($trimmed, '/chat/completions')) {
            return $trimmed;
        }
        if (str_ends_with($trimmed, '/v1')) {
            return $trimmed . '/chat/completions';
        }
        return $trimmed . '/v1/chat/completions';
    }

    /**
     * Sends a chat completion request for a specific staff role with full context for mock/fallback.
     *
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $context
     * @param array<string, mixed> $overrideConfig
     * @return array{
     *   ok: bool,
     *   content: string,
     *   structured: array<string, mixed>,
     *   provider: string,
     *   model: string,
     *   latency_ms: int,
     *   fallback: bool,
     *   error: ?string
     * }
     */
    public function completeForRole(
        string $role,
        array $messages,
        array $context = [],
        array $overrideConfig = []
    ): array {
        $cfg = $this->effectiveConfig($role, $overrideConfig, $context['side'] ?? $context['sitrep']['side'] ?? null);
        return $this->complete($messages, [
            'role' => $role,
            'context' => $context,
            'config' => $cfg,
            'allow_fallback' => $overrideConfig['allow_fallback'] ?? true,
        ]);
    }

    /**
     * Executes a chat completion against the configured provider (or deterministic mock).
     *
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     * @return array{
     *   ok: bool,
     *   content: string,
     *   structured: array<string, mixed>,
     *   provider: string,
     *   model: string,
     *   latency_ms: int,
     *   fallback: bool,
     *   error: ?string
     * }
     */
    public function complete(array $messages, array $options = []): array
    {
        $request = $this->completionRequest($messages, $options);
        while ($request->valid()) {
            $request->send(curl_exec($request->current()) !== false);
        }
        return $request->getReturn();
    }

    /** Run independent staff calls concurrently while retaining caller keys and order. */
    public function completeBatch(array $requests): array
    {
        $results = [];
        $pending = [];
        $multi = null;
        try {
            foreach ($requests as $key => $entry) {
                $role = $entry['role'] ?? (string) $key;
                $context = $entry['context'] ?? [];
                $override = $entry['override'] ?? [];
                $side = $context['side'] ?? $context['sitrep']['side'] ?? null;
                $request = $this->completionRequest($entry['messages'] ?? [], [
                    'role' => $role, 'context' => $context,
                    'config' => $this->effectiveConfig($role, $override, $side),
                    'allow_fallback' => $override['allow_fallback'] ?? $entry['allow_fallback'] ?? true,
                ]);
                $handle = $request->current();
                if ($handle === null) {
                    $results[$key] = $request->getReturn();
                    continue;
                }
                $multi ??= curl_multi_init();
                if (curl_multi_add_handle($multi, $handle) !== CURLM_OK) {
                    $request->send(false);
                    $results[$key] = $request->getReturn();
                    continue;
                }
                $results[$key] = null;
                $pending[spl_object_id($handle)] = [$key, $request];
            }

            while ($pending && curl_multi_exec($multi, $running) === CURLM_OK) {
                while ($info = curl_multi_info_read($multi)) {
                    $handle = $info['handle'];
                    $id = spl_object_id($handle);
                    [$key, $request] = $pending[$id];
                    curl_multi_remove_handle($multi, $handle);
                    unset($pending[$id]);
                    $request->send($info['result'] === CURLE_OK);
                    if ($request->valid()) {
                        $retry = $request->current();
                        if (curl_multi_add_handle($multi, $retry) === CURLM_OK) {
                            $pending[spl_object_id($retry)] = [$key, $request];
                            continue;
                        }
                        $request->send(false);
                    }
                    $results[$key] = $request->getReturn();
                }
                if (!$running) {
                    continue;
                }
                if (curl_multi_select($multi, 0.25) === -1) {
                    usleep(1000);
                }
            }
        } finally {
            foreach ($pending as [$key, $request]) {
                curl_multi_remove_handle($multi, $request->current());
                $request->send(false);
                $results[$key] = $request->getReturn();
            }
            if ($multi !== null) {
                curl_multi_close($multi);
            }
        }
        return $results;
    }

    // Yield only a live handle. Both drivers resume the same response and fallback logic.
    private function completionRequest(array $messages, array $options): \Generator
    {
        $role = (string) ($options['role'] ?? 'cinc');
        $context = is_array($options['context'] ?? null) ? $options['context'] : [];
        $cfg = is_array($options['config'] ?? null) ? $options['config'] : $this->effectiveConfig($role, [], $context['side'] ?? $context['sitrep']['side'] ?? null);
        $allowFallback = (bool) ($options['allow_fallback'] ?? true);

        $mode = strtolower(trim((string) ($cfg['mode'] ?? 'mock')));
        if (!in_array($mode, Config::LLM_MODES, true)) {
            $mode = 'mock';
        }

        if ($mode === 'mock') {
            return $this->generateMockResponse($role, $context, false, null);
        }

        $endpoint = self::resolveEndpoint($mode, (string) ($cfg['base_url'] ?? ''));
        if ($endpoint === '' || !self::isValidHttpUrl($endpoint)) {
            $err = "Invalid LLM endpoint URL for mode '{$mode}'.";
            if ($allowFallback) {
                return $this->generateMockResponse($role, $context, true, $err);
            }
            return $this->errorResult($mode, (string) ($cfg['model'] ?? ''), 0, $err);
        }

        $apiKey = trim((string) ($cfg['api_key'] ?? ''));
        if ($mode === 'openrouter' && $apiKey === '' && str_contains(strtolower($endpoint), 'openrouter.ai')) {
            $apiKey = Config::resolveDistroApiKey('OpenRouter');
        }
        if (in_array($mode, ['openrouter', 'openai'], true) && $apiKey === '') {
            $err = "Missing API key for provider '{$mode}'.";
            if ($allowFallback) {
                return $this->generateMockResponse($role, $context, true, $err);
            }
            return $this->errorResult($mode, (string) ($cfg['model'] ?? ''), 0, $err);
        }

        $model = trim((string) ($cfg['model'] ?? ''));
        if ($model === '') {
            $model = match ($mode) {
                'dwemerllm', 'local' => 'local-model',
                'openrouter' => 'deepseek/deepseek-v4.1-flash',
                'openai' => 'gpt-4o-mini',
                default => 'mock-staff-v1',
            };
        }

        $timeout = max($role === 'cinc' && isset($context['subordinate_briefs']) ? 45 : self::MIN_TIMEOUT_SECONDS, min(self::MAX_TIMEOUT_SECONDS, (int) ($cfg['timeout_seconds'] ?? 30)));
        $maxTokens = max(64, min(4096, (int) ($cfg['max_tokens'] ?? 800)));
        $temperature = max(0.0, min(1.5, (float) ($cfg['temperature'] ?? 0.4)));

        $payload = [
            'model' => $model,
            'messages' => $messages,
            'max_tokens' => $maxTokens,
            'temperature' => $temperature,
        ];

        foreach ($messages as $message) {
            if (($message['role'] ?? '') === 'system' && stripos($message['content'] ?? '', 'json') !== false) {
                $payload['max_tokens'] = max(900, $maxTokens);
                if (in_array($mode, ['openrouter', 'openai'], true)) {
                    $payload['response_format'] = ['type' => 'json_object'];
                }
                if ($mode === 'openrouter' && str_contains(strtolower($endpoint), 'openrouter.ai')) {
                    $payload['reasoning'] = ['enabled' => false];
                }
                break;
            }
        }

        if (isset($context['order_schema'])) {
            $payload['response_format'] = ['type' => 'json_schema', 'json_schema' => [
                'name' => 'commander_order', 'strict' => true, 'schema' => $context['order_schema'],
            ]];
        }

        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
        ];
        if ($apiKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $apiKey;
        }
        if ($mode === 'openrouter') {
            $headers[] = 'HTTP-Referer: http://localhost/cna';
            $headers[] = 'X-Title: Campaign for North Africa AI Command Staff';
        }

        $startNs = hrtime(true);
        $httpRes = yield from $this->httpPostJson($endpoint, $payload, $headers, $timeout);
        if ($httpRes['status'] === 400 && (
            (isset($payload['response_format']) && stripos($httpRes['body'], 'response_format') !== false)
            || (isset($payload['reasoning']) && stripos($httpRes['body'], 'reasoning') !== false)
        )) {
            if (isset($payload['response_format']) && stripos($httpRes['body'], 'response_format') !== false) {
                unset($payload['response_format']);
            }
            if (isset($payload['reasoning']) && stripos($httpRes['body'], 'reasoning') !== false) {
                unset($payload['reasoning']);
            }
            $httpRes = yield from $this->httpPostJson($endpoint, $payload, $headers, $timeout);
        }
        $latencyMs = (int) round((hrtime(true) - $startNs) / 1_000_000);

        if (!$httpRes['ok']) {
            if ($allowFallback) {
                return $this->generateMockResponse($role, $context, true, $httpRes['error'], $latencyMs);
            }
            return $this->errorResult($mode, $model, $latencyMs, $httpRes['error']);
        }

        $decoded = json_decode($httpRes['body'], true);
        if (!is_array($decoded)) {
            $err = 'Provider returned invalid JSON response.';
            if ($allowFallback) {
                return $this->generateMockResponse($role, $context, true, $err, $latencyMs);
            }
            return $this->errorResult($mode, $model, $latencyMs, $err);
        }

        $rawContent = ($decoded['choices'][0]['message']['content'] ?? $decoded['choices'][0]['text'] ?? '');
        if (is_string($rawContent)) {
            $rawContent = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $rawContent);
        }
        if (!is_string($rawContent) || trim($rawContent) === '') {
            $err = 'Provider returned an empty completion.';
            if ($allowFallback) {
                return $this->generateMockResponse($role, $context, true, $err, $latencyMs);
            }
            return $this->errorResult($mode, $model, $latencyMs, $err);
        }

        $structured = self::extractJson($rawContent);
        $prose = self::withoutFences($rawContent);
        if ($structured === null && $prose !== '' && !preg_match('/[{\[]|"(dispatch|objective)"\s*:/i', $prose)) {
            $structured = ['dispatch' => $prose] + $this->generateMockResponse($role, $context, false, null, $latencyMs)['structured'];
        }
        $dispatchText = self::readableText($structured ?? []);
        if ($dispatchText === '' && !isset($structured['posture'])) {
            $err = 'Provider returned no readable dispatch.';
            if ($allowFallback) {
                return $this->generateMockResponse($role, $context, true, $err, $latencyMs);
            }
            return $this->errorResult($mode, $model, $latencyMs, $err);
        }
        $structured['dispatch'] = $dispatchText = $dispatchText ?: 'No readable dispatch received.';

        return [
            'ok' => true,
            'content' => $dispatchText,
            'structured' => $structured,
            'provider' => $mode,
            'model' => is_string($decoded['model'] ?? null) ? $decoded['model'] : $model,
            'latency_ms' => $latencyMs,
            'fallback' => false,
            'error' => null,
        ];
    }

    /**
     * Tests connectivity to the configured LLM connector with a tiny prompt (no fallback).
     *
     * @param array<string, mixed>|null $llmConfigOverride
     * @return array<string, mixed>
     */
    public function testConnection(?array $llmConfigOverride = null): array
    {
        $cfg = $this->effectiveConfig(null, $llmConfigOverride ?? []);
        $mode = strtolower((string) ($cfg['mode'] ?? 'mock'));

        if ($mode === 'mock') {
            return [
                'ok' => true,
                'provider' => 'mock',
                'model' => 'cna-deterministic-staff-v1',
                'latency_ms' => 0,
                'reply' => 'HQ Desert Command communications check acknowledged. Standing by for orders.',
                'error' => null,
            ];
        }

        $res = $this->complete(
            [
                ['role' => 'system', 'content' => 'Reply briefly with JSON {"status":"ok","dispatch":"Comms check acknowledged."}.'],
                ['role' => 'user', 'content' => 'Signal check for North Africa HQ.'],
            ],
            [
                'role' => 'cinc',
                'config' => array_merge($cfg, ['max_tokens' => 80, 'timeout_seconds' => min(10, (int) ($cfg['timeout_seconds'] ?? 10))]),
                'allow_fallback' => false,
            ]
        );

        return [
            'ok' => $res['ok'],
            'provider' => $res['provider'],
            'model' => $res['model'],
            'latency_ms' => $res['latency_ms'],
            'reply' => $res['content'],
            'error' => $res['error'],
        ];
    }

    /**
     * Extracts a JSON object from raw LLM output (pure JSON, fenced ```json block, or embedded object).
     *
     * @return array<string, mixed>|null
     */
    public static function extractJson(string $text): ?array
    {
        $trimmed = self::withoutFences($text);
        if ($trimmed === '') {
            return null;
        }

        $direct = json_decode($trimmed, true);
        if (is_array($direct)) {
            return $direct;
        }

        // Outermost JSON object braces
        $first = strpos($trimmed, '{');
        $last = strrpos($trimmed, '}');
        if ($first !== false && $last !== false && $last > $first) {
            $slice = substr($trimmed, $first, $last - $first + 1);
            $decoded = json_decode($slice, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        // A reply cut off by the token limit still holds complete fields. Keep those, never a half-written one.
        $complete = [];
        $cut = $first === false ? '' : substr($trimmed, $first);
        while (($comma = strrpos($cut, ',')) !== false) {
            $cut = substr($cut, 0, $comma);
            $decoded = json_decode($cut . '}', true);
            if (is_array($decoded)) {
                $complete = $decoded;
                break;
            }
        }

        // Unfinished prose is still worth reading.
        $partial = [];
        if (preg_match_all('/"(dispatch|objective)"\s*:\s*"((?:[^"\\\\]++|\\\\.)*)/s', $trimmed, $matches, PREG_SET_ORDER)) {
            foreach ($matches as [, $key, $value]) {
                $decoded = json_decode('"' . $value . '"', true);
                if (is_string($decoded) && trim($decoded) !== '') {
                    $partial[$key] = $decoded;
                }
            }
        }
        return $complete + $partial ?: null;
    }

    // Models rename or nest the dispatch, so fall back to the longest sentence in the reply.
    private static function readableText(array $structured): string
    {
        $found = [];
        array_walk_recursive($structured, static function ($value, $key) use (&$found): void {
            $text = is_string($value) ? self::withoutFences($value) : '';
            if ($text !== '' && !preg_match('/^\s*[\[{]/', $text)) {
                $found[$key] ??= $text;
            }
        });
        foreach (['dispatch', 'rebuttal', 'response', 'reply', 'answer', 'message', 'objective'] as $key) {
            if (isset($found[$key])) {
                return $found[$key];
            }
        }
        $found = array_filter($found, static fn (string $text): bool => str_contains($text, ' '));
        usort($found, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        return $found[0] ?? '';
    }

    private static function withoutFences(string $text): string
    {
        return trim(preg_replace('/\x60{3}(?:json)?/i', '', $text) ?? '');
    }

    public function useRoster(array $roster): void
    {
        $this->config['llm']['commanders'] = $roster;
    }

    public function commanderProfile(string $side, string $role): array
    {
        return CommanderProfiles::profileFor($this->config, $side, $role);
    }

    /**
     * Performs a strict cURL JSON POST with no redirects, hard timeouts, and byte size cap.
     *
     * @param array<string, mixed> $payload
     * @param string[] $headers
     * @return \Generator<int, \CurlHandle, bool, array{ok: bool, status: int, body: string, error: ?string}>
     */
    private function httpPostJson(string $url, array $payload, array $headers, int $timeoutSeconds): \Generator
    {
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'PHP cURL extension is not loaded.'];
        }

        $jsonBody = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($jsonBody === false) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Failed to encode JSON payload.'];
        }

        $ch = curl_init($url);
        if ($ch === false) {
            return ['ok' => false, 'status' => 0, 'body' => '', 'error' => 'Failed to initialize cURL handle.'];
        }

        $buffer = '';
        $overflow = false;
        $connectTimeout = min(5, $timeoutSeconds);

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $jsonBody,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_MAXREDIRS => 0,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$buffer, &$overflow): int {
                $len = strlen($chunk);
                if (strlen($buffer) + $len > self::MAX_RESPONSE_BYTES) {
                    $overflow = true;
                    return 0;
                }
                $buffer .= $chunk;
                return $len;
            },
        ]);

        $ok = yield $ch;
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($overflow) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'LLM response exceeded maximum allowed size (' . self::MAX_RESPONSE_BYTES . ' bytes).'];
        }
        if ($ok === false) {
            return ['ok' => false, 'status' => $status, 'body' => '', 'error' => 'HTTP request failed: ' . ($curlErr !== '' ? $curlErr : 'connection error')];
        }
        if ($status < 200 || $status >= 300) {
            return ['ok' => false, 'status' => $status, 'body' => $buffer, 'error' => "LLM provider returned HTTP {$status}."];
        }

        return ['ok' => true, 'status' => $status, 'body' => $buffer, 'error' => null];
    }

    private static function isValidHttpUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');
        return in_array($scheme, ['http', 'https'], true) && $host !== '';
    }

    // Keep the actual argument short enough to quote in the next round.
    private static function argument(mixed $brief): string
    {
        if (is_array($brief)) {
            $brief = $brief['structured'] ?? $brief;
            foreach (['rebuttal', 'disagreement', 'recommendation', 'dispatch', 'content', 'note', 'summary', 'objective'] as $field) {
                if (is_string($brief[$field] ?? null) && trim($brief[$field]) !== '') {
                    return self::argument($brief[$field]);
                }
            }
            return '';
        }
        return is_string($brief) ? mb_strimwidth(trim($brief), 0, 120, '…') : '';
    }

    public function generateMockRebuttal(string $side, string $responderRole, string $challengerRole, string $challengeText, array $sitrep, array $ownBrief): array
    {
        $challenge = self::argument($challengeText);
        $position = self::argument($ownBrief);
        $friendly = $sitrep['friendly'] ?? [];
        $order = match (true) {
            ($friendly['dehydrated_units'] ?? 0) > 0 || ($friendly['pasta_short_units'] ?? 0) > 0 => 'Hold the advance until water reaches the front.',
            ($friendly['low_fuel_units'] ?? 0) > 0 => 'Limit the advance to the forward fuel dumps.',
            $responderRole === 'air' => 'Keep fighter cover over the main effort.',
            $responderRole === 'rear' => 'Keep a reserve on the supply route.',
            default => 'Proceed in bounds and confirm supply at each halt.',
        };
        $text = ucfirst($responderRole) . " to $challengerRole — You report “{$challenge}”."
            . ($position !== '' ? " Our assessment stands. “{$position}”" : '') . " $order";
        return [
            'side' => $side, 'role' => $responderRole, 'responder_role' => $responderRole,
            'challenger_role' => $challengerRole, 'dispatch' => $text, 'rebuttal' => $text,
            'memory_notes' => ["$challengerRole raised “{$challenge}”. $order"],
        ];
    }

    public function generateMockCincSynthesis(string $side, array $sitrep, array $subordinateBriefs, array $rebuttals, array $memories = [], array $scores = [], array $plan = []): array
    {
        $directive = $this->generateMockResponse('cinc', ['side' => $side, 'sitrep' => $sitrep], false, null)['structured'];
        $crisis = in_array($directive['posture'], ['consolidate', 'withdraw'], true);
        $notes = [];
        $staff = [];
        foreach ([$subordinateBriefs, $rebuttals] as $round => $entries) {
            foreach (array_slice($entries, 0, 4, true) as $key => $entry) {
                $argument = self::argument($entry);
                if ($argument === '') {
                    continue;
                }
                $role = $entry['responder_role'] ?? $entry['role'] ?? $entry['structured']['role'] ?? $key;
                if (!$round && is_array($entry)) {
                    $staff[$role] = $entry['structured'] ?? $entry;
                }
                $notes[] = ucfirst((string) $role) . ($round ? ' replied' : ' reported') . " “{$argument}”.";
            }
        }
        // Break a genuine disagreement in favor of the more reliable officer.
        $front = $staff['frontline']['posture'] ?? null;
        $rear = $staff['logistics']['posture'] ?? null;
        $margin = ($scores['frontline'] ?? 50) - ($scores['logistics'] ?? 50);
        if ($front !== $rear && abs($margin) >= 5 && in_array($front, CommandStaff::VALID_POSTURES, true)
            && in_array($rear, CommandStaff::VALID_POSTURES, true)) {
            $directive['posture'] = $margin > 0 ? $front : $rear;
            $directive['min_attack_odds'] = $margin > 0 ? 1.8 : 2.6;
        }
        // Adopt specialist priorities unless the water situation forces a halt.
        $supply = $staff['logistics']['supply_priority'] ?? null;
        $air = $staff['air']['air_priority'] ?? null;
        if (in_array($supply, ['water', 'fuel', 'ammo', 'stores'], true)) {
            $directive['supply_priority'] = $supply;
        }
        if (in_array($air, ['recon', 'malta', 'tactical', 'interdiction'], true)) {
            $directive['air_priority'] = $air;
        }
        $friendly = $sitrep['friendly'] ?? [];
        if (($friendly['dehydrated_units'] ?? 0) > 0 || ($friendly['pasta_short_units'] ?? 0) > 0) {
            $directive['supply_priority'] = 'water';
            if ($directive['posture'] === 'offensive') {
                $directive['posture'] = 'consolidate';
            }
        }
        // Follow the campaign plan unless the army is in no state to.
        if (!$crisis && isset($plan['recommended_posture'])) {
            $directive['posture'] = $plan['recommended_posture'];
        }
        $order = "Adopt {$directive['posture']} posture. Give {$directive['supply_priority']} priority and assign air to {$directive['air_priority']}.";
        $prior = self::argument($memories ? end($memories) : '');
        $directive['dispatch'] = trim(implode(' ', $notes) . ($prior !== '' ? " Recall “{$prior}”." : '') . " $order");
        $directive['memory_notes'] = [...$notes, $order];
        return $directive;
    }

    /**
     * Generates deterministic, context-aware in-character WWII desert-war staff dispatches
     * and structured JSON strategic directives based strictly on the Fog-of-War sitrep.
     *
     * @param array<string, mixed> $context
     * @return array{
     *   ok: bool,
     *   content: string,
     *   structured: array<string, mixed>,
     *   provider: string,
     *   model: string,
     *   latency_ms: int,
     *   fallback: bool,
     *   error: ?string
     * }
     */
    private function generateMockResponse(
        string $role,
        array $context,
        bool $isFallback,
        ?string $fallbackReason,
        int $latencyMs = 0
    ): array {
        $sitrep = is_array($context['sitrep'] ?? null) ? $context['sitrep'] : [];
        $side = (string) ($context['side'] ?? ($sitrep['side'] ?? 'axis'));
        $humanMessage = is_string($context['human_message'] ?? null) ? trim($context['human_message']) : '';

        if (isset($context['challenge_text'])) {
            $round = $this->generateMockRebuttal($side, $role, $context['challenger_role'] ?? 'staff',
                $context['challenge_text'], $sitrep, $context['own_brief'] ?? []);
        } elseif ($role === 'cinc' && isset($context['subordinate_briefs'])) {
            $round = $this->generateMockCincSynthesis($side, $sitrep, $context['subordinate_briefs'],
                $context['rebuttals'] ?? [], $context['memories'] ?? [], array_column($context['credibility'] ?? [], 'score', 'role'),
                $context['campaign_plan'] ?? []);
        }
        if (isset($round)) {
            return [
                'ok' => true, 'content' => $round['dispatch'], 'structured' => $round,
                'provider' => $isFallback ? 'mock-fallback' : 'mock', 'model' => 'cna-deterministic-staff-v1',
                'latency_ms' => $latencyMs, 'fallback' => $isFallback, 'error' => $fallbackReason,
            ];
        }

        $scenarioId = (string) ($sitrep['scenario_id'] ?? '');
        $turn = (int) ($sitrep['turn'] ?? 1);
        $opstage = (int) ($sitrep['opstage'] ?? 1);
        $dateLabel = (string) ($sitrep['date_label'] ?? "GT {$turn}");
        $weather = (string) ($sitrep['weather']['condition'] ?? 'normal');
        $season = (string) ($sitrep['weather']['season'] ?? 'autumn');

        $friendly = is_array($sitrep['friendly'] ?? null) ? $sitrep['friendly'] : [];
        $activeUnits = (int) ($friendly['active_units'] ?? 0);
        $combatSp = (int) ($friendly['combat_sp'] ?? 0);
        $avgCohesion = (float) ($friendly['avg_cohesion'] ?? 0.0);
        $lowFuel = (int) ($friendly['low_fuel_units'] ?? 0);
        $dehydrated = (int) ($friendly['dehydrated_units'] ?? 0);
        $pastaShort = (int) ($friendly['pasta_short_units'] ?? 0);
        $fuelTotal = (int) round((float) ($friendly['supplies']['fuel'] ?? 0.0));
        $waterTotal = (int) round((float) ($friendly['supplies']['water'] ?? 0.0));
        $ammoTotal = (int) round((float) ($friendly['supplies']['ammo'] ?? 0.0));
        $readyAircraft = (int) ($friendly['air']['ready_aircraft'] ?? 0);
        $maltaStatus = (string) ($sitrep['malta']['status'] ?? 'active');
        $portTonnage = (int) round((float) ($friendly['ports']['total_effective_tons'] ?? 0.0));
        $evapPct = (int) ($friendly['evaporation_pct'] ?? (($side === 'cw' && $turn <= 46) ? 9 : 6));
        $railhead = is_string($friendly['railhead'] ?? null) ? (string) $friendly['railhead'] : '';
        $railheadLabel = is_string($friendly['railhead_label'] ?? null) && $friendly['railhead_label'] !== ''
            ? (string) $friendly['railhead_label']
            : ($railhead !== '' ? "railhead ({$railhead})" : 'forward supply hubs');
        $tobrukInfo = is_array($friendly['tobruk'] ?? null) ? $friendly['tobruk'] : [];
        $tobrukOwned = (($tobrukInfo['side'] ?? '') === $side);
        $tobrukBlockship = (int) ($tobrukInfo['blockship_penalty'] ?? 0);
        $tobrukEff = isset($tobrukInfo['efficiency']) ? (int) $tobrukInfo['efficiency'] : null;
        $hasSanGiorgioWreck = ($side === 'axis' && $tobrukOwned && $turn <= 50 && ($tobrukBlockship > 0 || ($tobrukEff !== null && $tobrukEff <= 2)));

        $namedFormations = [];
        if (is_array($friendly['named_formations'] ?? null)) {
            foreach ($friendly['named_formations'] as $nf) {
                if (is_string($nf) && trim($nf) !== '') {
                    $namedFormations[] = trim($nf);
                }
            }
        }
        if ($namedFormations === [] && is_array($friendly['units_sample'] ?? null)) {
            foreach (array_slice($friendly['units_sample'], 0, 3) as $us) {
                if (is_array($us) && !empty($us['name'])) {
                    $namedFormations[] = (string) $us['name'];
                }
            }
        }

        $enemies = is_array($sitrep['spotted_enemies'] ?? null) ? $sitrep['spotted_enemies'] : [];
        $enemyCount = count($enemies);
        $objectives = is_array($sitrep['objective_hexes'] ?? null) ? $sitrep['objective_hexes'] : [];
        $crises = is_array($sitrep['crises'] ?? null) ? $sitrep['crises'] : [];

        $profile = self::scenarioProfile($scenarioId, $side, $turn);

        // Determine supply & air priorities deterministically from actual FoW sitrep
        $supplyPriority = 'fuel';
        $airPriority = 'recon';

        if ($dehydrated > 0 || $pastaShort > 0 || $weather === 'hot') {
            $supplyPriority = 'water';
        } elseif ($lowFuel > 0 || $fuelTotal < max(30, $activeUnits * 4)) {
            $supplyPriority = 'fuel';
        } elseif ($ammoTotal < max(25, $activeUnits * 3)) {
            $supplyPriority = 'ammo';
        } else {
            $supplyPriority = 'stores';
        }

        $maltaAllowed = !str_contains($scenarioId, 'the-last-chance');
        if ($side === 'axis') {
            if ($maltaAllowed && $maltaStatus === 'active' && $turn >= 2 && $enemyCount === 0) {
                $airPriority = 'malta';
            } elseif ($enemyCount > 0) {
                $airPriority = 'tactical';
            } elseif ($maltaAllowed && $maltaStatus === 'active' && $turn >= 2) {
                $airPriority = 'malta';
            } else {
                $airPriority = 'recon';
            }
        } else {
            if ($enemyCount > 0 && $profile['default_posture'] === 'offensive') {
                $airPriority = 'tactical';
            } elseif ($maltaAllowed && $maltaStatus !== 'neutralized' && $readyAircraft > 0 && $turn >= 1 && $enemyCount === 0) {
                $airPriority = 'interdiction';
            } elseif ($enemyCount > 0) {
                $airPriority = 'tactical';
            } else {
                $airPriority = 'recon';
            }
        }

        // Proportional crisis thresholds based on combat-ready SP (never let a minority of stranded desert units lock fresh 1942 divisions into withdraw!)
        $dehydratedRatio = $activeUnits > 0 ? ($dehydrated / $activeUnits) : 0.0;
        $pastaShortRatio = $activeUnits > 0 ? ($pastaShort / max(1, $activeUnits)) : 0.0;
        $lowFuelRatio = $activeUnits > 0 ? ($lowFuel / $activeUnits) : 0.0;
        $readySpRatio = isset($friendly['ready_sp_ratio']) ? (float) $friendly['ready_sp_ratio'] : 1.0;
        $severeSupplyCrisis = ($activeUnits > 0 && ($dehydratedRatio >= 0.22 || $pastaShortRatio >= 0.25))
            || ($readySpRatio < 0.38)
            || ($avgCohesion <= -14.0 && $readySpRatio < 0.55);

        // Scenario- & era-aware posture logic (with live VP-aware adaptive momentum in Campaign Game!)
        $vpMargin = (float) ($sitrep['victory']['vp_margin'] ?? 0.0);
        if ($severeSupplyCrisis) {
            $posture = ($avgCohesion <= -16.0 && $readySpRatio < 0.35) ? 'withdraw' : 'consolidate';
            $risk = 'low';
        } else {
            $posture = $profile['default_posture'];
            $risk = $profile['default_risk'];

            if ($profile['key'] === 'campaign-game') {
                // Adaptive Strategic Momentum: a healthy army trailing heavily on VP mounts bold counter-offensives
                // instead of sitting passively in defense; a stretched leader conserves strength to guard its VP cities!
                if ($vpMargin <= -80.0 && $combatSp >= 100 && $readySpRatio >= 0.55 && $lowFuelRatio < 0.25) {
                    $posture = 'offensive';
                    $risk = 'high';
                } elseif ($vpMargin >= 250.0 && ($dehydratedRatio >= 0.14 || $lowFuelRatio >= 0.25)) {
                    $risk = 'medium';
                }
            }

            if ($posture === 'offensive') {
                if ($combatSp < 12) {
                    $posture = 'defensive';
                    $risk = 'low';
                } elseif ($lowFuelRatio >= 0.30 || $dehydratedRatio >= 0.14) {
                    $risk = 'medium';
                }
            } elseif ($posture === 'defensive') {
                if ($profile['key'] === 'the-long-retreat' && $side === 'axis' && $avgCohesion <= -5.5) {
                    $posture = 'withdraw';
                    $risk = 'low';
                } elseif ($combatSp >= 45 && $lowFuelRatio < 0.15 && $dehydratedRatio < 0.08 && !in_array($profile['key'], ['grazianis-offensive', 'the-last-chance', 'the-long-retreat'], true)) {
                    $posture = 'offensive';
                    $risk = 'medium';
                }
            }
        }

        // Honor explicit human commander intent if a human directive was sent
        if ($humanMessage !== '') {
            $lower = strtolower($humanMessage);
            if (preg_match('/\b(attack|advance|push|offensive|assault|seize|press)\b/', $lower) === 1) {
                $posture = 'offensive';
                $risk = 'high';
            } elseif (preg_match('/\b(retreat|withdraw|pull back|fall back)\b/', $lower) === 1) {
                $posture = 'withdraw';
                $risk = 'low';
            } elseif (preg_match('/\b(defend|hold|dig in|stand fast|screen)\b/', $lower) === 1) {
                $posture = 'defensive';
                $risk = 'low';
            } elseif (preg_match('/\b(consolidate|rest|refit|resupply|pause)\b/', $lower) === 1) {
                $posture = 'consolidate';
                $risk = 'low';
            }
            if (str_contains($lower, 'water') || str_contains($lower, 'pasta')) {
                $supplyPriority = 'water';
            } elseif (str_contains($lower, 'fuel') || str_contains($lower, 'petrol')) {
                $supplyPriority = 'fuel';
            } elseif (str_contains($lower, 'ammo') || str_contains($lower, 'shell')) {
                $supplyPriority = 'ammo';
            }
            if (str_contains($lower, 'malta')) {
                $airPriority = 'malta';
            } elseif (str_contains($lower, 'recon') || str_contains($lower, 'scout')) {
                $airPriority = 'recon';
            } elseif (str_contains($lower, 'convoy') || str_contains($lower, 'interdict')) {
                $airPriority = 'interdiction';
            } elseif (str_contains($lower, 'bomb') || str_contains($lower, 'air support') || str_contains($lower, 'tactical')) {
                $airPriority = 'tactical';
            }
        }

        $priorityHexes = [];
        foreach (array_slice($objectives, 0, 8) as $h) {
            if (is_string($h) && $h !== '') {
                $priorityHexes[] = $h;
            }
        }
        foreach (array_slice($enemies, 0, 3) as $e) {
            $eh = (string) ($e['hex'] ?? '');
            if ($eh !== '' && !in_array($eh, $priorityHexes, true)) {
                $priorityHexes[] = $eh;
            }
        }
        $priorityHexes = array_slice($priorityHexes, 0, 10);

        $primaryTarget = $priorityHexes[0] ?? ($side === 'axis' ? 'D1917' : 'C4120');
        $supplyAnchor = $side === 'axis'
            ? ($tobrukOwned ? 'Tobruk and coastal dumps' : 'coastal ports and forward dumps')
            : $railheadLabel;

        $objectiveText = $this->buildScenarioObjectiveText(
            $profile,
            $side,
            $posture,
            $primaryTarget,
            $supplyAnchor,
            $namedFormations
        );

        $persona = self::personaName($side, $role, $turn, $scenarioId);
        $disagreement = null;

        // Craft authentic in-character WWII desert-war dispatch per role using actual sitrep telemetry
        $dispatch = match ($role) {
            'logistics' => $this->buildLogisticsDispatch(
                $side, $persona, $dateLabel, $opstage, $weather,
                $fuelTotal, $waterTotal, $lowFuel, $dehydrated, $pastaShort, $portTonnage,
                $evapPct, $railheadLabel, $supplyPriority, $posture
            ),
            'frontline' => $this->buildFrontlineDispatch(
                $side, $persona, $dateLabel, $opstage, $activeUnits, $combatSp, $avgCohesion,
                $enemyCount, $primaryTarget, $posture, $namedFormations
            ),
            'air' => $this->buildAirDispatch(
                $side, $persona, $dateLabel, $opstage, $weather, $readyAircraft, $maltaStatus, $enemyCount, $airPriority
            ),
            'rear' => $this->buildRearDispatch(
                $side, $persona, $dateLabel, $opstage, $activeUnits, $avgCohesion, $portTonnage, $posture, $railheadLabel
            ),
            default => $this->buildCincDispatch(
                $side, $persona, $dateLabel, $opstage, $season, $weather, $combatSp, $enemyCount,
                $objectiveText, $posture, $supplyPriority, $airPriority, $crises,
                (float) ($sitrep['victory']['axis_vp'] ?? 0.0),
                (float) ($sitrep['victory']['cw_vp'] ?? 0.0)
            ),
        };

        if ($humanMessage !== '') {
            $dispatch = "[{$persona}] Orders received from Supreme HQ (\"{$humanMessage}\"). " . $dispatch;
        }

        // Authentic, era-accurate inter-staff friction when Logistics warns Frontline!
        if ($role === 'logistics' && ($posture === 'offensive' || $pastaShort > 0 || $lowFuel > 0 || $weather === 'hot')) {
            if ($side === 'axis') {
                if ($pastaShort > 0) {
                    $disagreement = "LOGISTICS OBJECTION to Frontline HQ: {$pastaShort} Italian battalion(s) missed their §52.6 pasta water ration! Pushing an advance before convoys restore water dumps invites cohesion collapse to -26.";
                } elseif ($hasSanGiorgioWreck) {
                    $disagreement = "LOGISTICS WARNING to Frontline HQ: Fuel evaporation ({$evapPct}%/turn) and Tobruk's San Giorgio wreck bottleneck ({$portTonnage}t effective) cannot sustain reckless armored dashes without forward dumps.";
                } else {
                    $portStatusNote = $portTonnage > 0 ? "{$portTonnage}t effective port lift" : 'stretched coastal supply lines';
                    $disagreement = "LOGISTICS WARNING to Frontline HQ: Fuel evaporation ({$evapPct}%/turn" . ($weather === 'hot' ? ' + 5% hot weather' : '') . ") and {$portStatusNote} require established forward dumps before extending armored spearheads.";
                }
            } else {
                $containerNote = $evapPct >= 9
                    ? "Leaky 4-gallon flimsy petrol tins lose {$evapPct}% per Game-Turn (§49.3"
                    : "Fuel evaporation consumes {$evapPct}% per Game-Turn (§49.3";
                $disagreement = "LOGISTICS WARNING to Frontline HQ: {$containerNote}" . ($weather === 'hot' ? ' + 5% hot weather' : '') . "). Keep armored brigades tied to {$railheadLabel} and forward supply dumps!";
            }
        }

        $recommendations = [];
        if ($supplyPriority === 'water') {
            $recommendations[] = 'Prioritize water convoys to forward dumps' . ($side === 'axis' ? ' and protect Italian pasta water rations (§52.6).' : ' and tap coastal wells/pipeline.');
        } elseif ($supplyPriority === 'fuel') {
            $recommendations[] = "Push fuel forward from {$supplyAnchor} before committing motorized columns.";
        }
        if ($enemyCount > 0) {
            $recommendations[] = "Maintain contact with {$enemyCount} spotted enemy formation(s) and employ artillery barrage before close assault.";
        } else {
            $recommendations[] = 'Dispatch recce patrols and air reconnaissance to locate unspotted enemy deployments.';
        }

        $structured = [
            'role' => $role,
            'side' => $side,
            'persona' => $persona,
            'objective' => $objectiveText,
            'posture' => $posture,
            'priority_hexes' => $priorityHexes,
            'supply_priority' => $supplyPriority,
            'air_priority' => $airPriority,
            'risk_tolerance' => $risk,
            'priority' => $role === 'cinc' ? 90 : 65,
            'dispatch' => $dispatch,
            'disagreement' => $disagreement,
            'recommendations' => $recommendations,
        ];

        return [
            'ok' => true,
            'content' => $dispatch,
            'structured' => $structured,
            'provider' => $isFallback ? 'mock-fallback' : 'mock',
            'model' => 'cna-deterministic-staff-v1',
            'latency_ms' => $latencyMs,
            'fallback' => $isFallback,
            'error' => $fallbackReason,
        ];
    }

    /**
     * @return array{
     *   ok: bool,
     *   content: string,
     *   structured: array<string, mixed>,
     *   provider: string,
     *   model: string,
     *   latency_ms: int,
     *   fallback: bool,
     *   error: ?string
     * }
     */
    private function errorResult(string $provider, string $model, int $latencyMs, ?string $error): array
    {
        return [
            'ok' => false,
            'content' => '',
            'structured' => [],
            'provider' => $provider,
            'model' => $model,
            'latency_ms' => $latencyMs,
            'fallback' => false,
            'error' => $error,
        ];
    }

    /**
     * Resolves historical scenario & era doctrine profile for prompts and deterministic fallback.
     *
     * @return array{key: string, era_label: string, doctrine: string, default_posture: string, default_risk: string}
     */
    public static function scenarioProfile(string $scenarioId, string $side, int $turn): array
    {
        $slug = strtolower(trim(str_replace('scenario:', '', $scenarioId)));

        if ($slug === 'grazianis-offensive') {
            return $side === 'axis'
                ? [
                    'key' => 'grazianis-offensive',
                    'era_label' => 'September 1940 — Graziani\'s Frontier Offensive',
                    'doctrine' => 'Drive Italian 10th Army aggressively along the Via Balbia to seize Sollum, Sidi Barrani, Fort Maddalena, and Giarabub while guarding water and pasta supply lines.',
                    'default_posture' => 'offensive',
                    'default_risk' => 'medium',
                ]
                : [
                    'key' => 'grazianis-offensive',
                    'era_label' => 'September 1940 — O\'Connor\'s Frontier Elastic Defense',
                    'doctrine' => 'Conduct an elastic defense with Western Desert Force, screen the frontier approaches around Sollum and Halfaya Pass, preserve 7th Armoured Division, and punish overextended Italian columns.',
                    'default_posture' => 'defensive',
                    'default_risk' => 'low',
                ];
        }

        if ($slug === 'italian-campaign') {
            $compassEra = ($turn >= 8);
            if ($side === 'axis') {
                return [
                    'key' => 'italian-campaign',
                    'era_label' => $compassEra ? 'Winter 1940–41 — Defense of Cyrenaica' : 'Autumn 1940 — Italian Advance into Egypt',
                    'doctrine' => $compassEra
                        ? 'Defend Tobruk, Derna, and Benghazi against Commonwealth counter-offensives and maintain supply lines back to Tripoli.'
                        : 'Push 10th Army into western Egypt toward Sidi Barrani and Mersa Matruh while securing fortified camps and water dumps.',
                    'default_posture' => $compassEra ? 'defensive' : 'offensive',
                    'default_risk' => $compassEra ? 'low' : 'medium',
                ];
            }
            return [
                'key' => 'italian-campaign',
                'era_label' => $compassEra ? 'Winter 1940–41 — Operation Compass' : 'Autumn 1940 — Frontier Covering Force',
                'doctrine' => $compassEra
                    ? 'Launch Operation Compass: strike through Italian fortified camps and drive west to capture Tobruk, Derna, Benghazi, and Agedabia.'
                    : 'Screen the frontier with 7th Armoured Division, conserve armor, and build strength for Operation Compass.',
                'default_posture' => $compassEra ? 'offensive' : 'defensive',
                'default_risk' => $compassEra ? 'high' : 'low',
            ];
        }

        if ($slug === 'rommels-arrival' || $slug === 'desert-fox-campaign') {
            return $side === 'axis'
                ? [
                    'key' => $slug,
                    'era_label' => 'Spring 1941 — Rommel\'s DAK Flanking Offensive & Tobruk Siege',
                    'doctrine' => 'Unleash bold Deutsches Afrikakorps armored flanking thrusts across Cyrenaica to isolate and besiege Tobruk while driving toward Bardia and the Egyptian frontier.',
                    'default_posture' => 'offensive',
                    'default_risk' => 'high',
                ]
                : [
                    'key' => $slug,
                    'era_label' => 'Spring 1941 — Defense of Cyrenaica & Fortress Tobruk',
                    'doctrine' => 'Hold Fortress Tobruk at all costs, delay DAK armored spearheads across the Jebel Akhdar, and preserve mobile Commonwealth reserves along the frontier.',
                    'default_posture' => 'defensive',
                    'default_risk' => 'low',
                ];
        }

        if ($slug === 'operation-crusader') {
            return $side === 'cw'
                ? [
                    'key' => 'operation-crusader',
                    'era_label' => 'November 1941 — Operation Crusader (Eighth Army Relief of Tobruk)',
                    'doctrine' => 'Launch Eighth Army\'s armored thrust around the frontier wire toward Sidi Rezegh to link up with the Tobruk garrison and destroy Panzer Group Afrika.',
                    'default_posture' => 'offensive',
                    'default_risk' => 'high',
                ]
                : [
                    'key' => 'operation-crusader',
                    'era_label' => 'November 1941 — Panzer Group Afrika Counter-Strokes',
                    'doctrine' => 'Maintain the siege of Tobruk, hold the Bardia-Halfaya frontier bastions, and concentrate 15th and 21st Panzer Divisions for concentrated armored counter-attacks.',
                    'default_posture' => 'defensive',
                    'default_risk' => 'medium',
                ];
        }

        if ($slug === 'the-last-chance' || $slug === 'the-long-retreat') {
            return $side === 'cw'
                ? [
                    'key' => $slug,
                    'era_label' => 'October–December 1942 — Montgomery\'s El Alamein Breakout & Pursuit West',
                    'doctrine' => 'Execute Eighth Army\'s set-piece El Alamein offensive breakout through the Axis minefields and pursue relentlessly westward to deny Mersa Matruh, Bardia, Tobruk, Derna, and Benghazi.',
                    'default_posture' => 'offensive',
                    'default_risk' => 'high',
                ]
                : [
                    'key' => $slug,
                    'era_label' => 'October–December 1942 — Panzerarmee Afrika Delaying Defense & Fighting Retreat',
                    'doctrine' => 'Conduct a disciplined delaying defense from the El Alamein minefields westward along the Via Balbia, preserving Panzerarmee Afrika and holding key coastal strongpoints as long as supply permits.',
                    'default_posture' => 'defensive',
                    'default_risk' => 'low',
                ];
        }

        // Campaign Game / Short Campaign Game — 6-phase 1940-1943 pendulum momentum driven by Game-Turn
        $cKey = $slug !== '' ? $slug : 'campaign-game';
        if ($turn >= 93) {
            return $side === 'cw'
                ? [
                    'key' => $cKey,
                    'era_label' => 'Late 1942–Jan 1943 — Second El Alamein Breakout & Long Pursuit',
                    'doctrine' => 'Mass Eighth Army artillery, infantry, and armor for a decisive breakout and relentless westward pursuit across Cyrenaica to Tobruk and Benghazi.',
                    'default_posture' => 'offensive',
                    'default_risk' => 'high',
                ]
                : [
                    'key' => $cKey,
                    'era_label' => 'Late 1942–Jan 1943 — Panzerarmee Afrika Fighting Retreat',
                    'doctrine' => 'Fight an economical delaying defense, protect fuel and water convoys, and hold Cyrenaican ports against Eighth Army.',
                    'default_posture' => 'defensive',
                    'default_risk' => 'low',
                ];
        }
        if ($turn >= 69) {
            return $side === 'axis'
                ? [
                    'key' => $cKey,
                    'era_label' => 'Spring–Summer 1942 — Gazala, Tobruk & Drive to El Alamein',
                    'doctrine' => 'Unleash Panzerarmee Afrika in a full mobile offensive to smash the Gazala line, seize Tobruk, and drive deep into Egypt toward Mersa Matruh and Alexandria.',
                    'default_posture' => 'offensive',
                    'default_risk' => 'high',
                ]
                : [
                    'key' => $cKey,
                    'era_label' => 'Spring–Summer 1942 — Eighth Army Frontier & Alamein Defense',
                    'doctrine' => 'Anchor the defensive boxes and Mersa Matruh–El Alamein bottlenecks, bleed Axis armor, and rebuild Eighth Army strength.',
                    'default_posture' => 'defensive',
                    'default_risk' => 'medium',
                ];
        }
        if ($turn >= 46) {
            return $side === 'cw'
                ? [
                    'key' => $cKey,
                    'era_label' => 'Late 1941–Early 1942 — Operation Crusader Counter-Offensive',
                    'doctrine' => 'Launch Eighth Army in a bold armored offensive across the frontier wire to relieve Tobruk and drive Axis forces out of Cyrenaica.',
                    'default_posture' => 'offensive',
                    'default_risk' => 'high',
                ]
                : [
                    'key' => $cKey,
                    'era_label' => 'Late 1941–Early 1942 — Panzer Group Afrika Counter-Strokes',
                    'doctrine' => 'Hold the Bardia–Tobruk bastions and strike exposed Eighth Army brigades with concentrated panzer counter-attacks.',
                    'default_posture' => 'defensive',
                    'default_risk' => 'medium',
                ];
        }
        if ($turn >= 23) {
            return $side === 'axis'
                ? [
                    'key' => $cKey,
                    'era_label' => 'Spring–Summer 1941 — Rommel & Deutsches Afrikakorps First Offensive',
                    'doctrine' => 'Drive DAK spearheads aggressively across Cyrenaica to capture Tobruk, Bardia, and push into western Egypt.',
                    'default_posture' => 'offensive',
                    'default_risk' => 'high',
                ]
                : [
                    'key' => $cKey,
                    'era_label' => 'Spring–Summer 1941 — Commonwealth Cyrenaica Defense & Brevity/Battleaxe',
                    'doctrine' => 'Anchor Fortress Tobruk and the frontier passes, screen against DAK flanks, and counter-attack overextended columns.',
                    'default_posture' => 'defensive',
                    'default_risk' => 'low',
                ];
        }
        if ($turn >= 13) {
            return $side === 'cw'
                ? [
                    'key' => $cKey,
                    'era_label' => 'Dec 1940–Feb 1941 — Operation Compass Counter-Offensive',
                    'doctrine' => 'Strike through Italian frontier positions with 7th Armoured and 4th Indian/6th Australian Divisions to seize Sidi Barrani, Bardia, Tobruk, and Benghazi.',
                    'default_posture' => 'offensive',
                    'default_risk' => 'high',
                ]
                : [
                    'key' => $cKey,
                    'era_label' => 'Dec 1940–Feb 1941 — Italian 10th Army Defense of Cyrenaica',
                    'doctrine' => 'Defend the frontier forts, Bardia, and Tobruk while holding until German reinforcements arrive in Tripoli.',
                    'default_posture' => 'defensive',
                    'default_risk' => 'low',
                ];
        }

        return $side === 'axis'
            ? [
                'key' => $cKey,
                'era_label' => 'Autumn 1940 — Italian 10th Army Frontier Offensive',
                'doctrine' => 'Advance from Libya into western Egypt toward Sidi Barrani and Mersa Matruh while keeping water and supply dumps close behind forward divisions.',
                'default_posture' => 'offensive',
                'default_risk' => 'medium',
            ]
            : [
                'key' => $cKey,
                'era_label' => '1940 — Western Desert Force Frontier Screen',
                'doctrine' => 'Conduct elastic defense in front of the railhead, conserve armor, and counter-attack exposed Italian columns.',
                'default_posture' => 'defensive',
                'default_risk' => 'low',
            ];
    }

    public static function personaName(string $side, string $role, int $turn, string $scenarioId = ''): string
    {
        $slug = strtolower(trim(str_replace('scenario:', '', $scenarioId)));
        $isElAlamein = in_array($slug, ['the-last-chance', 'the-long-retreat'], true) || $turn >= 90;
        $isCrusader = ($slug === 'operation-crusader') || ($turn >= 43 && !$isElAlamein);
        $isDak = in_array($slug, ['rommels-arrival', 'desert-fox-campaign'], true) || ($turn >= 23 && !$isCrusader && !$isElAlamein);

        if ($side === 'axis') {
            return match ($role) {
                'cinc' => $turn >= 90
                    ? 'GFM Erwin Rommel (Panzerarmee Afrika C-in-C)'
                    : ($turn >= 20 ? 'Gen. Erwin Rommel (DAK C-in-C)' : 'Maresciallo Rodolfo Graziani (10th Army C-in-C)'),
                'logistics' => ($isDak || $isCrusader || $isElAlamein)
                    ? 'Oberst Westphal / Intendenza (Axis Quartermaster)'
                    : 'Gen. Intendenza (10th Army Quartermaster)',
                'frontline' => $isElAlamein
                    ? 'Gen. Wilhelm von Thoma (DAK Frontline)'
                    : (($isDak || $isCrusader) ? 'Gen. Ludwig Cruewell (Panzer Frontline)' : 'Gen. Mario Berti (XXIII Corps Frontline)'),
                'air' => ($isDak || $isCrusader || $isElAlamein)
                    ? 'Fliegerfuehrer Afrika (Luftwaffe/Regia)'
                    : 'Gen. Felice Porro (5th Squadra Aerea)',
                'rear' => 'Comando Superiore Libia (Rear Area)',
                default => 'Axis Command Staff',
            };
        }

        return match ($role) {
            'cinc' => $turn >= 77
                ? 'Gen. Bernard Montgomery (Eighth Army C-in-C)'
                : ($turn >= 29 ? 'Gen. Claude Auchinleck (ME Command)' : 'Gen. Archibald Wavell (Middle East C-in-C)'),
            'logistics' => $isElAlamein
                ? 'Maj-Gen. Brian Robertson (Eighth Army Q-Staff)'
                : 'Maj-Gen. Riddell-Webster (CW Q-Staff)',
            'frontline' => $isElAlamein
                ? 'Lt-Gen. Oliver Leese (XXX Corps / Eighth Army)'
                : ($isCrusader ? 'Lt-Gen. Neil Ritchie (Eighth Army Frontline)' : 'Lt-Gen. Richard O\'Connor (Western Desert Force)'),
            'air' => $isElAlamein
                ? 'AVM Arthur Coningham (Western Desert Air Force)'
                : ($turn >= 35 || $isCrusader ? 'ACM Arthur Tedder (RAF Middle East)' : 'Air Cdre. Raymond Collishaw (No. 202 Group RAF)'),
            'rear' => 'BTE Rear Area & Nile Delta Command',
            default => 'Commonwealth Command Staff',
        };
    }

    /**
     * @param array{key: string, era_label: string, doctrine: string, default_posture: string, default_risk: string} $profile
     * @param string[] $namedFormations
     */
    private function buildScenarioObjectiveText(
        array $profile,
        string $side,
        string $posture,
        string $primaryTarget,
        string $supplyAnchor,
        array $namedFormations
    ): string {
        $leadUnit = $namedFormations !== [] ? (' with ' . implode(', ', array_slice($namedFormations, 0, 2))) : '';
        return match ($posture) {
            'offensive' => match (true) {
                $side === 'cw' && in_array($profile['key'], ['the-last-chance', 'the-long-retreat'], true)
                    => "Break through the El Alamein line{$leadUnit} and pursue Axis forces westward toward {$primaryTarget}, supplied via {$supplyAnchor}.",
                $side === 'cw' && $profile['key'] === 'operation-crusader'
                    => "Drive Eighth Army armor{$leadUnit} toward {$primaryTarget} to relieve Tobruk and shatter Panzer Group Afrika.",
                $side === 'axis' && in_array($profile['key'], ['rommels-arrival', 'desert-fox-campaign'], true)
                    => "Drive DAK flanking columns{$leadUnit} toward {$primaryTarget} and tighten the grip on Tobruk from {$supplyAnchor}.",
                $side === 'axis'
                    => "Advance along the Via Balbia{$leadUnit} toward {$primaryTarget} while maintaining convoy lift from {$supplyAnchor}.",
                default
                    => "Mount offensive operations{$leadUnit} toward {$primaryTarget}, supported from {$supplyAnchor}.",
            },
            'defensive' => ($side === 'axis'
                ? "Hold key defensive positions around {$primaryTarget}{$leadUnit}, conduct delaying actions, and conserve fuel/water from {$supplyAnchor}."
                : "Hold the approaches around {$primaryTarget}{$leadUnit}, preserve mobile armor, and anchor logistics on {$supplyAnchor}."),
            'withdraw' => "Execute an orderly fighting withdrawal{$leadUnit} toward {$supplyAnchor} and {$primaryTarget} to preserve combat power and recover cohesion.",
            default => "Consolidate forward positions near {$primaryTarget}{$leadUnit}, replenish water/fuel dumps from {$supplyAnchor}, and rest disorganized battalions.",
        };
    }

    private function buildCincDispatch(
        string $side,
        string $persona,
        string $dateLabel,
        int $opstage,
        string $season,
        string $weather,
        int $combatSp,
        int $enemyCount,
        string $objective,
        string $posture,
        string $supplyPriority,
        string $airPriority,
        array $crises,
        float $axisVp = 0.0,
        float $cwVp = 0.0
    ): string {
        $crisisNote = $crises !== [] ? ' Active alerts: ' . implode(', ', array_slice($crises, 0, 3)) . '.' : '';
        $vpNote = ($axisVp > 0.0 || $cwVp > 0.0) ? sprintf(' Theater VP: Axis %.0f vs CW %.0f.', $axisVp, $cwVp) : '';
        return sprintf(
            '[%s | %s OpStage %d (%s/%s)] Force strength %d SP, %d enemy contact(s) reported by forward intel.%s Directive: %s Posture=%s, Supply=%s, Air=%s.%s',
            $persona,
            $dateLabel,
            $opstage,
            $season,
            $weather,
            $combatSp,
            $enemyCount,
            $vpNote,
            $objective,
            strtoupper($posture),
            strtoupper($supplyPriority),
            strtoupper($airPriority),
            $crisisNote
        );
    }

    private function buildLogisticsDispatch(
        string $side,
        string $persona,
        string $dateLabel,
        int $opstage,
        string $weather,
        int $fuelTotal,
        int $waterTotal,
        int $lowFuel,
        int $dehydrated,
        int $pastaShort,
        int $portTonnage,
        int $evapPct,
        string $railheadLabel,
        string $supplyPriority,
        string $posture
    ): string {
        $evapNote = ($side === 'cw' && $evapPct >= 9)
            ? "{$evapPct}% early-war flimsy tin evaporation"
            : "{$evapPct}% standard drum evaporation";
        $railNote = ($side === 'cw') ? "; railhead: {$railheadLabel}" : '';
        $pastaNote = ($side === 'axis' && $pastaShort > 0) ? " CRITICAL: {$pastaShort} Italian battalion(s) short on pasta water (§52.6)!" : '';
        return sprintf(
            '[%s | %s OpStage %d] Stockpiles: %d fuel, %d water; ports at %dt capacity (%s; weather: %s%s). Units low fuel: %d, dehydrated: %d.%s Recommending %s priority while posture is %s.',
            $persona,
            $dateLabel,
            $opstage,
            $fuelTotal,
            $waterTotal,
            $portTonnage,
            $evapNote,
            $weather,
            $railNote,
            $lowFuel,
            $dehydrated,
            $pastaNote,
            strtoupper($supplyPriority),
            strtoupper($posture)
        );
    }

    /**
     * @param string[] $namedFormations
     */
    private function buildFrontlineDispatch(
        string $side,
        string $persona,
        string $dateLabel,
        int $opstage,
        int $activeUnits,
        int $combatSp,
        float $avgCohesion,
        int $enemyCount,
        string $primaryTarget,
        string $posture,
        array $namedFormations = []
    ): string {
        $formNote = $namedFormations !== []
            ? ' Key formations: ' . implode(', ', array_slice($namedFormations, 0, 3)) . '.'
            : '';
        return sprintf(
            '[%s | %s OpStage %d] %d active units (%d combat SP, avg cohesion %.1f).%s %d enemy unit(s) spotted on our front. Adopting %s posture focused on axis %s; artillery primed for preparatory barrages.',
            $persona,
            $dateLabel,
            $opstage,
            $activeUnits,
            $combatSp,
            $avgCohesion,
            $formNote,
            $enemyCount,
            strtoupper($posture),
            $primaryTarget
        );
    }

    private function buildAirDispatch(
        string $side,
        string $persona,
        string $dateLabel,
        int $opstage,
        string $weather,
        int $readyAircraft,
        string $maltaStatus,
        int $enemyCount,
        string $airPriority
    ): string {
        $stormWarning = in_array($weather, ['sandstorm', 'rainstorm'], true) ? " Weather ({$weather}) restricts sorties over storm sheets." : '';
        return sprintf(
            '[%s | %s OpStage %d] %d ready aircraft available; Malta status: %s; %d spotted enemy ground contact(s). Air priority set to %s.%s',
            $persona,
            $dateLabel,
            $opstage,
            $readyAircraft,
            strtoupper($maltaStatus),
            $enemyCount,
            strtoupper($airPriority),
            $stormWarning
        );
    }

    private function buildRearDispatch(
        string $side,
        string $persona,
        string $dateLabel,
        int $opstage,
        int $activeUnits,
        float $avgCohesion,
        int $portTonnage,
        string $posture,
        string $railheadLabel = 'forward supply hubs'
    ): string {
        $hubNote = ($side === 'cw') ? ", railhead {$railheadLabel}" : '';
        return sprintf(
            '[%s | %s OpStage %d] Rear security and garrison oversight active across %d units (avg cohesion %.1f, port lift %dt%s). Staging reserves and organizing resting battalions to support %s posture.',
            $persona,
            $dateLabel,
            $opstage,
            $activeUnits,
            $avgCohesion,
            $portTonnage,
            $hubNote,
            strtoupper($posture)
        );
    }
}
