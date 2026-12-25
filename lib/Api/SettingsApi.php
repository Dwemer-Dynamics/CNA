<?php
declare(strict_types=1);

namespace CNA\Api;

use CNA\App\Config;
use CNA\App\ConfigWriter;
use CNA\AI\CommanderProfiles;
use InvalidArgumentException;

/**
 * Masked configuration reader and whitelisted settings writer.
 * Never returns API keys, bearer tokens, or database credentials.
 */
final class SettingsApi
{
    /**
     * Returns UI-safe settings with all secrets masked as booleans.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    public function get(array $config, ?string $configPath = null): array
    {
        $masked = Config::maskForUi($config);
        $problems = ConfigWriter::writeProblems($configPath);
        $masked['config_writable'] = $problems === [];
        $masked['config_write_problems'] = $problems;

        $llm = is_array($masked['llm'] ?? null) ? $masked['llm'] : [];
        $rolesOut = [];
        foreach (Config::STAFF_ROLES as $role) {
            $r = is_array($llm['roles'][$role] ?? null) ? $llm['roles'][$role] : [];
            $mode = (string) ($r['mode'] ?? '');
            $rolesOut[$role] = [
                'mode' => $mode,
                'provider' => $mode,
                'base_url' => (string) ($r['base_url'] ?? ''),
                'model' => (string) ($r['model'] ?? ''),
                'api_key_saved' => (bool) ($r['api_key_saved'] ?? false),
            ];
        }
        $masked['llm']['roles'] = $rolesOut;

        $sidesOut = [];
        foreach (Config::SIDES as $side) {
            $sidesOut[$side] = [];
            foreach (Config::STAFF_ROLES as $role) {
                $sr = is_array($llm['sides'][$side][$role] ?? null) ? $llm['sides'][$side][$role] : [];
                $smode = (string) ($sr['mode'] ?? '');
                $sidesOut[$side][$role] = [
                    'mode' => $smode,
                    'provider' => $smode,
                    'base_url' => (string) ($sr['base_url'] ?? ''),
                    'model' => (string) ($sr['model'] ?? ''),
                    'api_key_saved' => (bool) ($sr['api_key_saved'] ?? false),
                ];
            }
        }
        $masked['llm']['sides'] = $sidesOut;

        $decisionOut = is_array($llm['decision'] ?? null) ? $llm['decision'] : [
            'enabled' => true,
            'provider' => 'mock',
            'url' => '',
            'model' => '',
            'api_key_saved' => false,
            'timeout_ms' => 1500,
            'min_confidence' => 0.5,
        ];
        $councilOut = is_array($llm['council'] ?? null) ? $llm['council'] : [
            'enabled' => true,
            'mode' => 'council',
            'max_rounds' => 3,
            'rebuttal_enabled' => true,
            'memory_limit' => 8,
            'digest_turns' => 3,
        ];

        // Top-level aliases matching ui-src/src/types.ts AiSettings
        $masked['provider'] = (string) ($llm['mode'] ?? 'mock');
        $masked['model'] = (string) ($llm['model'] ?? '');
        $masked['base_url'] = (string) ($llm['base_url'] ?? '');
        $masked['api_key_saved'] = (bool) ($llm['api_key_saved'] ?? false);
        $masked['commanders'] = $llm['commanders'];
        $masked['commander_archetypes'] = CommanderProfiles::archetypes();
        $masked['roles'] = $rolesOut;
        $masked['sides'] = $sidesOut;
        $masked['decision'] = $decisionOut;
        $masked['council'] = $councilOut;
        $masked['timeout_seconds'] = (int) ($llm['timeout_seconds'] ?? 30);
        $masked['max_tokens'] = (int) ($llm['max_tokens'] ?? 800);
        $masked['temperature'] = (float) ($llm['temperature'] ?? 0.4);
        $masked['write_problems'] = $problems;

        return $masked;
    }

    /**
     * Validates and atomically persists whitelisted editable keys (llm, worker, app) via ConfigWriter.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function save(array $payload, ?string $configPath = null): array
    {
        // Reject attempts to touch immutable secret/infra sections
        foreach (['token', 'database'] as $forbidden) {
            if (array_key_exists($forbidden, $payload)) {
                throw new InvalidArgumentException("Config section '{$forbidden}' cannot be modified via settings API.");
            }
        }

        // Normalize flat UI payload into nested 'llm' block when top-level aliases are supplied
        $llmIn = is_array($payload['llm'] ?? null) ? $payload['llm'] : [];
        $flatMap = [
            'provider' => 'mode',
            'mode' => 'mode',
            'base_url' => 'base_url',
            'model' => 'model',
            'api_key' => 'api_key',
            'clear_api_key' => 'clear_api_key',
            'timeout_seconds' => 'timeout_seconds',
            'max_tokens' => 'max_tokens',
            'temperature' => 'temperature',
            'commanders' => 'commanders',
            'roles' => 'roles',
            'sides' => 'sides',
            'decision' => 'decision',
            'council' => 'council',
        ];
        foreach ($flatMap as $flatKey => $targetKey) {
            if (array_key_exists($flatKey, $payload) && !array_key_exists($targetKey, $llmIn)) {
                $llmIn[$targetKey] = $payload[$flatKey];
            }
        }

        $workerIn = is_array($payload['worker'] ?? null) ? $payload['worker'] : null;
        $appIn = is_array($payload['app'] ?? null) ? $payload['app'] : null;

        $updated = ConfigWriter::update(static function (array $old) use ($llmIn, $workerIn, $appIn): array {
            $new = $old;

            if ($llmIn !== []) {
                $curLlm = is_array($old['llm'] ?? null) ? $old['llm'] : Config::defaults()['llm'];
                $new['llm'] = self::mergeLlmSettings($curLlm, $llmIn);
            }

            if ($workerIn !== null) {
                $curWorker = is_array($old['worker'] ?? null) ? $old['worker'] : Config::defaults()['worker'];
                $new['worker'] = self::mergeWorkerSettings($curWorker, $workerIn);
            }

            if ($appIn !== null) {
                $curApp = is_array($old['app'] ?? null) ? $old['app'] : Config::defaults()['app'];
                $new['app'] = self::mergeAppSettings($curApp, $appIn);
            }

            return $new;
        }, $configPath);

        return $this->get($updated, $configPath);
    }

    /**
     * @param array<string, mixed> $cur
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function mergeLlmSettings(array $cur, array $in): array
    {
        $out = $cur;

        if (array_key_exists('mode', $in) || array_key_exists('provider', $in)) {
            $mode = strtolower(trim((string) ($in['mode'] ?? $in['provider'] ?? '')));
            if (!in_array($mode, Config::LLM_MODES, true)) {
                throw new InvalidArgumentException('Invalid LLM mode. Allowed: ' . implode(', ', Config::LLM_MODES));
            }
            $out['mode'] = $mode;
        }

        if (array_key_exists('base_url', $in)) {
            $url = ConfigWriter::validateUrl($in['base_url']);
            if ($url === null) {
                throw new InvalidArgumentException('Invalid llm.base_url (must be empty or http(s) URL without credentials).');
            }
            $out['base_url'] = $url;
        }

        if (array_key_exists('model', $in)) {
            $model = ConfigWriter::validateModel($in['model'], true);
            if ($model === null) {
                throw new InvalidArgumentException('Invalid llm.model identifier.');
            }
            $out['model'] = $model;
        }

        if (!empty($in['clear_api_key'])) {
            $out['api_key'] = '';
        } elseif (array_key_exists('api_key', $in) && is_string($in['api_key']) && trim($in['api_key']) !== '') {
            $secret = ConfigWriter::validateSecret($in['api_key']);
            if ($secret === null) {
                throw new InvalidArgumentException('Invalid llm.api_key format.');
            }
            $out['api_key'] = $secret;
        }

        if (array_key_exists('timeout_seconds', $in)) {
            $t = ConfigWriter::validateInt($in['timeout_seconds'], 2, 300);
            if ($t === null) {
                throw new InvalidArgumentException('llm.timeout_seconds must be an integer between 2 and 300.');
            }
            $out['timeout_seconds'] = $t;
        }

        if (array_key_exists('max_tokens', $in)) {
            $mt = ConfigWriter::validateInt($in['max_tokens'], 64, 16384);
            if ($mt === null) {
                throw new InvalidArgumentException('llm.max_tokens must be an integer between 64 and 16384.');
            }
            $out['max_tokens'] = $mt;
        }

        if (array_key_exists('temperature', $in)) {
            if (!is_numeric($in['temperature'])) {
                throw new InvalidArgumentException('llm.temperature must be numeric.');
            }
            $temp = (float) $in['temperature'];
            if (!is_finite($temp) || $temp < 0.0 || $temp > 2.0) {
                throw new InvalidArgumentException('llm.temperature must be between 0.0 and 2.0.');
            }
            $out['temperature'] = round($temp, 3);
        }

        if (isset($in['roles']) && is_array($in['roles'])) {
            $curRoles = is_array($cur['roles'] ?? null) ? $cur['roles'] : [];
            $outRoles = $curRoles;

            foreach ($in['roles'] as $role => $rIn) {
                if (!in_array((string) $role, Config::STAFF_ROLES, true)) {
                    throw new InvalidArgumentException("Unknown staff role: '{$role}'.");
                }
                if (!is_array($rIn)) {
                    throw new InvalidArgumentException("Role override '{$role}' must be an object.");
                }
                $rCur = is_array($curRoles[$role] ?? null)
                    ? $curRoles[$role]
                    : ['mode' => '', 'base_url' => '', 'model' => '', 'api_key' => ''];

                if (array_key_exists('mode', $rIn) || array_key_exists('provider', $rIn)) {
                    $rm = strtolower(trim((string) ($rIn['mode'] ?? $rIn['provider'] ?? '')));
                    if ($rm !== '' && !in_array($rm, Config::LLM_MODES, true)) {
                        throw new InvalidArgumentException("Invalid LLM mode for role '{$role}'.");
                    }
                    $rCur['mode'] = $rm;
                }
                if (array_key_exists('base_url', $rIn)) {
                    $ru = ConfigWriter::validateUrl($rIn['base_url']);
                    if ($ru === null) {
                        throw new InvalidArgumentException("Invalid base_url for role '{$role}'.");
                    }
                    $rCur['base_url'] = $ru;
                }
                if (array_key_exists('model', $rIn)) {
                    $rmod = ConfigWriter::validateModel($rIn['model'], true);
                    if ($rmod === null) {
                        throw new InvalidArgumentException("Invalid model for role '{$role}'.");
                    }
                    $rCur['model'] = $rmod;
                }
                if (!empty($rIn['clear_api_key'])) {
                    $rCur['api_key'] = '';
                } elseif (array_key_exists('api_key', $rIn) && is_string($rIn['api_key']) && trim($rIn['api_key']) !== '') {
                    $rs = ConfigWriter::validateSecret($rIn['api_key']);
                    if ($rs === null) {
                        throw new InvalidArgumentException("Invalid api_key for role '{$role}'.");
                    }
                    $rCur['api_key'] = $rs;
                }

                $outRoles[$role] = $rCur;
            }
            $out['roles'] = $outRoles;
        }

        if (isset($in['sides']) && is_array($in['sides'])) {
            $curSides = is_array($cur['sides'] ?? null) ? $cur['sides'] : [];
            $outSides = $curSides;

            foreach ($in['sides'] as $side => $sideRolesIn) {
                $cleanSide = strtolower(trim((string) $side));
                if (!in_array($cleanSide, Config::SIDES, true)) {
                    throw new InvalidArgumentException("Unknown side override: '{$side}'.");
                }
                if (!is_array($sideRolesIn)) {
                    throw new InvalidArgumentException("Side override '{$cleanSide}' must be an object.");
                }
                $sCur = is_array($curSides[$cleanSide] ?? null) ? $curSides[$cleanSide] : [];
                foreach ($sideRolesIn as $role => $rIn) {
                    if (!in_array((string) $role, Config::STAFF_ROLES, true)) {
                        throw new InvalidArgumentException("Unknown staff role for side '{$cleanSide}': '{$role}'.");
                    }
                    if (!is_array($rIn)) {
                        throw new InvalidArgumentException("Role override '{$cleanSide}.{$role}' must be an object.");
                    }
                    $rCur = is_array($sCur[$role] ?? null)
                        ? $sCur[$role]
                        : ['mode' => '', 'base_url' => '', 'model' => '', 'api_key' => ''];

                    if (array_key_exists('mode', $rIn) || array_key_exists('provider', $rIn)) {
                        $rm = strtolower(trim((string) ($rIn['mode'] ?? $rIn['provider'] ?? '')));
                        if ($rm !== '' && !in_array($rm, Config::LLM_MODES, true)) {
                            throw new InvalidArgumentException("Invalid LLM mode for '{$cleanSide}.{$role}'.");
                        }
                        $rCur['mode'] = $rm;
                    }
                    if (array_key_exists('base_url', $rIn)) {
                        $ru = ConfigWriter::validateUrl($rIn['base_url']);
                        if ($ru === null) {
                            throw new InvalidArgumentException("Invalid base_url for '{$cleanSide}.{$role}'.");
                        }
                        $rCur['base_url'] = $ru;
                    }
                    if (array_key_exists('model', $rIn)) {
                        $rmod = ConfigWriter::validateModel($rIn['model'], true);
                        if ($rmod === null) {
                            throw new InvalidArgumentException("Invalid model for '{$cleanSide}.{$role}'.");
                        }
                        $rCur['model'] = $rmod;
                    }
                    if (!empty($rIn['clear_api_key'])) {
                        $rCur['api_key'] = '';
                    } elseif (array_key_exists('api_key', $rIn) && is_string($rIn['api_key']) && trim($rIn['api_key']) !== '') {
                        $rs = ConfigWriter::validateSecret($rIn['api_key']);
                        if ($rs === null) {
                            throw new InvalidArgumentException("Invalid api_key for '{$cleanSide}.{$role}'.");
                        }
                        $rCur['api_key'] = $rs;
                    }

                    $sCur[$role] = $rCur;
                }
                $outSides[$cleanSide] = $sCur;
            }
            $out['sides'] = $outSides;
        }

        if (array_key_exists('commanders', $in)) {
            if (!is_array($in['commanders'])) {
                throw new InvalidArgumentException('llm.commanders must be an object.');
            }
            foreach ($in['commanders'] as $side => $profiles) {
                if (!in_array($side, Config::SIDES, true) || !is_array($profiles)) {
                    throw new InvalidArgumentException('Invalid commander side.');
                }
                foreach ($profiles as $role => $raw) {
                    if (!in_array($role, Config::STAFF_ROLES, true) || !is_array($raw)) {
                        throw new InvalidArgumentException('Invalid commander role or profile.');
                    }
                    $out['commanders'][$side][$role] = CommanderProfiles::sanitizeProfile(
                        $raw, CommanderProfiles::profileFor($cur, $side, $role)
                    );
                }
            }
        }

        if (array_key_exists('decision', $in)) {
            if (!is_array($in['decision'])) {
                throw new InvalidArgumentException('llm.decision must be an object.');
            }
            $dCur = is_array($cur['decision'] ?? null)
                ? $cur['decision']
                : Config::defaults()['llm']['decision'];
            $dIn = $in['decision'];

            if (array_key_exists('enabled', $dIn)) {
                $dCur['enabled'] = (bool) $dIn['enabled'];
            }
            if (array_key_exists('provider', $dIn)) {
                $dp = strtolower(trim((string) $dIn['provider']));
                if (!in_array($dp, Config::DECISION_PROVIDERS, true)) {
                    throw new InvalidArgumentException('Invalid llm.decision.provider. Allowed: ' . implode(', ', Config::DECISION_PROVIDERS));
                }
                $dCur['provider'] = $dp;
            }
            if (array_key_exists('url', $dIn)) {
                $du = ConfigWriter::validateUrl($dIn['url']);
                if ($du === null) {
                    throw new InvalidArgumentException('Invalid llm.decision.url (must be empty or http(s) URL without credentials).');
                }
                $dCur['url'] = $du;
            }
            if (array_key_exists('model', $dIn)) {
                $dm = ConfigWriter::validateModel($dIn['model'], true);
                if ($dm === null) {
                    throw new InvalidArgumentException('Invalid llm.decision.model identifier.');
                }
                $dCur['model'] = $dm;
            }
            if (!empty($dIn['clear_api_key'])) {
                $dCur['api_key'] = '';
            } elseif (array_key_exists('api_key', $dIn) && is_string($dIn['api_key']) && trim($dIn['api_key']) !== '') {
                $ds = ConfigWriter::validateSecret($dIn['api_key']);
                if ($ds === null) {
                    throw new InvalidArgumentException('Invalid llm.decision.api_key format.');
                }
                $dCur['api_key'] = $ds;
            }
            if (array_key_exists('timeout_ms', $dIn)) {
                $dt = ConfigWriter::validateInt($dIn['timeout_ms'], 100, 30000);
                if ($dt === null) {
                    throw new InvalidArgumentException('llm.decision.timeout_ms must be an integer between 100 and 30000.');
                }
                $dCur['timeout_ms'] = $dt;
            }
            if (array_key_exists('min_confidence', $dIn)) {
                if (!is_numeric($dIn['min_confidence'])) {
                    throw new InvalidArgumentException('llm.decision.min_confidence must be numeric.');
                }
                $mc = (float) $dIn['min_confidence'];
                if (!is_finite($mc) || $mc < 0.0 || $mc > 1.0) {
                    throw new InvalidArgumentException('llm.decision.min_confidence must be between 0.0 and 1.0.');
                }
                $dCur['min_confidence'] = round($mc, 3);
            }

            $out['decision'] = $dCur;
        }

        if (array_key_exists('council', $in)) {
            if (!is_array($in['council'])) {
                throw new InvalidArgumentException('llm.council must be an object.');
            }
            $cCur = is_array($cur['council'] ?? null)
                ? $cur['council']
                : Config::defaults()['llm']['council'];
            $cIn = $in['council'];

            if (array_key_exists('enabled', $cIn)) {
                $cCur['enabled'] = (bool) $cIn['enabled'];
            }
            if (array_key_exists('mode', $cIn)) {
                $cm = strtolower(trim((string) $cIn['mode']));
                if (!in_array($cm, Config::COUNCIL_MODES, true)) {
                    throw new InvalidArgumentException('Invalid llm.council.mode. Allowed: ' . implode(', ', Config::COUNCIL_MODES));
                }
                $cCur['mode'] = $cm;
            }
            if (array_key_exists('max_rounds', $cIn)) {
                $mr = ConfigWriter::validateInt($cIn['max_rounds'], 1, 6);
                if ($mr === null) {
                    throw new InvalidArgumentException('llm.council.max_rounds must be an integer between 1 and 6.');
                }
                $cCur['max_rounds'] = $mr;
            }
            if (array_key_exists('rebuttal_enabled', $cIn)) {
                $cCur['rebuttal_enabled'] = (bool) $cIn['rebuttal_enabled'];
            }
            if (array_key_exists('memory_limit', $cIn)) {
                $ml = ConfigWriter::validateInt($cIn['memory_limit'], 0, 50);
                if ($ml === null) {
                    throw new InvalidArgumentException('llm.council.memory_limit must be an integer between 0 and 50.');
                }
                $cCur['memory_limit'] = $ml;
            }
            if (array_key_exists('digest_turns', $cIn)) {
                $dt = ConfigWriter::validateInt($cIn['digest_turns'], 1, 20);
                if ($dt === null) {
                    throw new InvalidArgumentException('llm.council.digest_turns must be an integer between 1 and 20.');
                }
                $cCur['digest_turns'] = $dt;
            }

            $out['council'] = $cCur;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $cur
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function mergeWorkerSettings(array $cur, array $in): array
    {
        $out = $cur;
        if (array_key_exists('poll_interval_ms', $in)) {
            $v = ConfigWriter::validateInt($in['poll_interval_ms'], 100, 30000);
            if ($v === null) {
                throw new InvalidArgumentException('worker.poll_interval_ms must be between 100 and 30000.');
            }
            $out['poll_interval_ms'] = $v;
        }
        if (array_key_exists('default_speed_ms', $in)) {
            $v = ConfigWriter::validateInt($in['default_speed_ms'], 100, 60000);
            if ($v === null) {
                throw new InvalidArgumentException('worker.default_speed_ms must be between 100 and 60000.');
            }
            $out['default_speed_ms'] = $v;
        }
        if (array_key_exists('max_phases_per_tick', $in)) {
            $v = ConfigWriter::validateInt($in['max_phases_per_tick'], 1, 10);
            if ($v === null) {
                throw new InvalidArgumentException('worker.max_phases_per_tick must be between 1 and 10.');
            }
            $out['max_phases_per_tick'] = $v;
        }
        // pid_file and log_file are intentionally NOT editable from the web API.
        return $out;
    }

    /**
     * @param array<string, mixed> $cur
     * @param array<string, mixed> $in
     * @return array<string, mixed>
     */
    private static function mergeAppSettings(array $cur, array $in): array
    {
        $out = $cur;
        if (array_key_exists('event_log_limit', $in)) {
            $v = ConfigWriter::validateInt($in['event_log_limit'], 500, 500000);
            if ($v === null) {
                throw new InvalidArgumentException('app.event_log_limit must be between 500 and 500000.');
            }
            $out['event_log_limit'] = $v;
        }
        if (array_key_exists('auto_checkpoint_every_turn', $in)) {
            $out['auto_checkpoint_every_turn'] = (bool) $in['auto_checkpoint_every_turn'];
        }
        return $out;
    }
}
