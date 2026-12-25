<?php
declare(strict_types=1);

namespace CNA\App;

use CNA\AI\CommanderProfiles;
use RuntimeException;

final class Config
{
    public const ENV_PATH = 'CNA_CONFIG';
    public const STAFF_ROLES = ['cinc', 'logistics', 'air', 'frontline', 'rear'];
    public const LLM_MODES = ['mock', 'dwemerllm', 'openrouter', 'openai', 'local'];
    public const DECISION_PROVIDERS = ['mock', 'jev', 'llm'];
    public const COUNCIL_MODES = ['council', 'single'];
    public const SIDES = ['axis', 'cw'];

    /** @var array<string, string> */
    private static array $distroKeyCache = [];

    /**
     * Resolves a global API key from DwemerDistro's PostgreSQL `dwemer.core_api_badge` table.
     * Read-only, cached per process, fails silently to '' if unavailable.
     */
    public static function resolveDistroApiKey(string $badgeLabel = 'OpenRouter'): string
    {
        $key = strtolower(trim($badgeLabel));
        if (array_key_exists($key, self::$distroKeyCache)) {
            return self::$distroKeyCache[$key];
        }
        $resolved = '';
        if (class_exists(\PDO::class) && in_array('pgsql', \PDO::getAvailableDrivers(), true)) {
            try {
                $pdo = new \PDO(
                    'pgsql:host=localhost;port=5432;dbname=dwemer;connect_timeout=2',
                    'dwemer',
                    'dwemer',
                    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
                );
                $stmt = $pdo->prepare('SELECT api_key FROM core_api_badge WHERE LOWER(label) = LOWER(:label) LIMIT 1');
                $stmt->execute([':label' => $badgeLabel]);
                $val = $stmt->fetchColumn();
                if (is_string($val) && trim($val) !== '') {
                    $resolved = trim($val);
                }
            } catch (\Throwable) {
                $resolved = '';
            }
        }
        self::$distroKeyCache[$key] = $resolved;
        return $resolved;
    }

    public static function path(): string
    {
        $env = getenv(self::ENV_PATH);
        if (is_string($env) && $env !== '') {
            return $env;
        }
        return dirname(__DIR__, 2) . '/config/config.php';
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        $roleDefaults = [];
        foreach (self::STAFF_ROLES as $role) {
            $roleDefaults[$role] = [
                'mode' => '',
                'base_url' => '',
                'model' => '',
                'api_key' => '',
            ];
        }

        return [
            'token' => '',
            'database' => [
                'host' => 'localhost',
                'port' => 5432,
                'name' => '',
                'user' => 'dwemer',
                'password' => 'dwemer',
            ],
            'llm' => [
                'commanders' => CommanderProfiles::historicalDefaults(),
                'mode' => 'mock',
                'base_url' => '',
                'model' => '',
                'api_key' => '',
                'timeout_seconds' => 30,
                'max_tokens' => 800,
                'temperature' => 0.4,
                'roles' => $roleDefaults,
                'sides' => [
                    'axis' => $roleDefaults,
                    'cw' => $roleDefaults,
                ],
                'decision' => [
                    'enabled' => true,
                    'provider' => 'mock', // allowed: 'mock', 'jev', 'llm'
                    'url' => '',
                    'model' => '',
                    'api_key' => '',
                    'timeout_ms' => 1500,
                    'min_confidence' => 0.5,
                ],
                'council' => [
                    'enabled' => true,
                    'mode' => 'council', // 'council' (3-round parallel debate) | 'single' (1-round)
                    'max_rounds' => 3,
                    'rebuttal_enabled' => true,
                    'memory_limit' => 8,
                    'digest_turns' => 3,
                ],
            ],
            'worker' => [
                'poll_interval_ms' => 500,
                'default_speed_ms' => 1500,
                'max_phases_per_tick' => 1,
                'pid_file' => '/tmp/cna_worker.pid',
                'log_file' => '/tmp/cna_worker.log',
            ],
            'app' => [
                'event_log_limit' => 50000,
                'auto_checkpoint_every_turn' => true,
            ],
        ];
    }

    /**
     * Loads and validates config/config.php (or $path).
     *
     * @return array<string, mixed>
     */
    public static function load(?string $path = null): array
    {
        $file = $path ?? self::path();
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException("Config file not readable: {$file}");
        }

        $raw = require $file;
        if (!is_array($raw)) {
            throw new RuntimeException("Config file did not return an array: {$file}");
        }

        $token = $raw['token'] ?? null;
        if (!is_string($token) || strlen($token) < 16 || str_contains($token, 'CHANGE_ME')) {
            throw new RuntimeException('Config is missing a valid bearer token (must be >=16 chars and not a placeholder).');
        }

        // Resolve partial presets before merging can fill their sliders from a different archetype.
        $config = self::mergeDefaults(self::defaults(), $raw);
        foreach (self::SIDES as $side) {
            foreach (self::STAFF_ROLES as $role) {
                $config['llm']['commanders'][$side][$role] = CommanderProfiles::profileFor($raw, $side, $role);
            }
        }
        return $config;
    }

    /**
     * Returns null instead of throwing when config is absent/invalid.
     *
     * @return array<string, mixed>|null
     */
    public static function tryLoad(?string $path = null): ?array
    {
        try {
            return self::load($path);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Returns UI-safe settings with all secrets masked as booleans.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function maskForUi(array $config): array
    {
        $llm = $config['llm'] ?? [];
        $commanders = [];
        foreach (self::SIDES as $side) {
            foreach (self::STAFF_ROLES as $role) {
                $commanders[$side][$role] = CommanderProfiles::profileFor($config, $side, $role);
            }
        }
        $maskedRoles = [];
        foreach (self::STAFF_ROLES as $role) {
            $r = $llm['roles'][$role] ?? [];
            $maskedRoles[$role] = [
                'mode' => (string) ($r['mode'] ?? ''),
                'base_url' => (string) ($r['base_url'] ?? ''),
                'model' => (string) ($r['model'] ?? ''),
                'api_key_saved' => is_string($r['api_key'] ?? null) && $r['api_key'] !== '',
            ];
        }

        $maskedSides = [];
        foreach (self::SIDES as $side) {
            $maskedSides[$side] = [];
            foreach (self::STAFF_ROLES as $role) {
                $sr = $llm['sides'][$side][$role] ?? [];
                $maskedSides[$side][$role] = [
                    'mode' => (string) ($sr['mode'] ?? ''),
                    'base_url' => (string) ($sr['base_url'] ?? ''),
                    'model' => (string) ($sr['model'] ?? ''),
                    'api_key_saved' => is_string($sr['api_key'] ?? null) && $sr['api_key'] !== '',
                ];
            }
        }

        $dec = is_array($llm['decision'] ?? null) ? $llm['decision'] : [];
        $maskedDecision = [
            'enabled' => (bool) ($dec['enabled'] ?? true),
            'provider' => (string) ($dec['provider'] ?? 'mock'),
            'url' => (string) ($dec['url'] ?? ''),
            'model' => (string) ($dec['model'] ?? ''),
            'api_key_saved' => is_string($dec['api_key'] ?? null) && $dec['api_key'] !== '',
            'timeout_ms' => (int) ($dec['timeout_ms'] ?? 1500),
            'min_confidence' => (float) ($dec['min_confidence'] ?? 0.5),
        ];

        $ccl = is_array($llm['council'] ?? null) ? $llm['council'] : [];
        $maskedCouncil = [
            'enabled' => (bool) ($ccl['enabled'] ?? true),
            'mode' => (string) ($ccl['mode'] ?? 'council'),
            'max_rounds' => (int) ($ccl['max_rounds'] ?? 3),
            'rebuttal_enabled' => (bool) ($ccl['rebuttal_enabled'] ?? true),
            'memory_limit' => (int) ($ccl['memory_limit'] ?? 8),
            'digest_turns' => (int) ($ccl['digest_turns'] ?? 3),
        ];

        return [
            'llm' => [
                'commanders' => $commanders,
                'mode' => (string) ($llm['mode'] ?? 'mock'),
                'base_url' => (string) ($llm['base_url'] ?? ''),
                'model' => (string) ($llm['model'] ?? ''),
                'api_key_saved' => is_string($llm['api_key'] ?? null) && $llm['api_key'] !== '',
                'timeout_seconds' => (int) ($llm['timeout_seconds'] ?? 30),
                'max_tokens' => (int) ($llm['max_tokens'] ?? 800),
                'temperature' => (float) ($llm['temperature'] ?? 0.4),
                'roles' => $maskedRoles,
                'sides' => $maskedSides,
                'decision' => $maskedDecision,
                'council' => $maskedCouncil,
            ],
            'worker' => [
                'poll_interval_ms' => (int) ($config['worker']['poll_interval_ms'] ?? 500),
                'default_speed_ms' => (int) ($config['worker']['default_speed_ms'] ?? 1500),
                'max_phases_per_tick' => (int) ($config['worker']['max_phases_per_tick'] ?? 1),
            ],
            'app' => [
                'event_log_limit' => (int) ($config['app']['event_log_limit'] ?? 50000),
                'auto_checkpoint_every_turn' => (bool) ($config['app']['auto_checkpoint_every_turn'] ?? true),
            ],
            'supported_modes' => self::LLM_MODES,
            'supported_decision_providers' => self::DECISION_PROVIDERS,
            'supported_council_modes' => self::COUNCIL_MODES,
            'staff_roles' => self::STAFF_ROLES,
            'distro_openrouter_key_available' => self::resolveDistroApiKey('OpenRouter') !== '',
            'config_writable' => ConfigWriter::writeProblems() === [],
            'config_write_problems' => ConfigWriter::writeProblems(),
        ];
    }

    /**
     * Resolves the effective LLM settings for a specific command staff role and optional side.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public static function effectiveLlmConfig(array $config, ?string $role = null, ?string $side = null): array
    {
        $base = $config['llm'] ?? [];
        $effective = [
            'mode' => (string) ($base['mode'] ?? 'mock'),
            'base_url' => (string) ($base['base_url'] ?? ''),
            'model' => (string) ($base['model'] ?? ''),
            'api_key' => (string) ($base['api_key'] ?? ''),
            'timeout_seconds' => (int) ($base['timeout_seconds'] ?? 30),
            'max_tokens' => (int) ($base['max_tokens'] ?? 800),
            'temperature' => (float) ($base['temperature'] ?? 0.4),
        ];

        $applyOverride = static function (array &$target, array $override): void {
            foreach (['mode', 'base_url', 'model', 'api_key'] as $key) {
                if (isset($override[$key]) && is_string($override[$key]) && $override[$key] !== '') {
                    $target[$key] = $override[$key];
                }
            }
            if (isset($override['temperature']) && is_numeric($override['temperature'])) {
                $target['temperature'] = (float) $override['temperature'];
            }
            if (isset($override['max_tokens']) && is_numeric($override['max_tokens']) && (int) $override['max_tokens'] > 0) {
                $target['max_tokens'] = (int) $override['max_tokens'];
            }
        };

        if ($role !== null && isset($base['roles'][$role]) && is_array($base['roles'][$role])) {
            $applyOverride($effective, $base['roles'][$role]);
        }

        if ($side !== null && $side !== '') {
            $cleanSide = strtolower(trim($side));
            if (isset($base['sides'][$cleanSide]) && is_array($base['sides'][$cleanSide])) {
                $applyOverride($effective, $base['sides'][$cleanSide]);
                if ($role !== null && isset($base['sides'][$cleanSide][$role]) && is_array($base['sides'][$cleanSide][$role])) {
                    $applyOverride($effective, $base['sides'][$cleanSide][$role]);
                }
            }
        }

        return $effective;
    }

    /**
     * @param array<string, mixed> $defaults
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function mergeDefaults(array $defaults, array $values): array
    {
        $out = $defaults;
        foreach ($values as $key => $val) {
            if (is_array($val) && isset($out[$key]) && is_array($out[$key]) && !array_is_list($val) && !array_is_list($out[$key])) {
                $out[$key] = self::mergeDefaults($out[$key], $val);
            } else {
                $out[$key] = $val;
            }
        }
        return $out;
    }
}
