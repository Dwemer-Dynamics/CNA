<?php
declare(strict_types=1);

// Campaign for North Africa (1940-43) — DwemerDistro Custom Mod configuration template.
// The launcher copies this file to config/config.php on install and substitutes the
// bearer token and database name placeholders. Never commit config/config.php.

return [
    // Shared API secret sent as "Authorization: Bearer <token>" by external/CLI clients.
    'token' => 'CHANGE_ME_TOKEN',

    // PostgreSQL connection settings.
    'database' => [
        'host' => 'localhost',
        'port' => 5432,
        'name' => 'cna_ai_mod',
        'user' => 'dwemer',
        'password' => 'dwemer',
    ],

    // LLM configuration for AI Command Staffs (C-in-C, Logistics, Air, Frontline, Rear).
    // Supported modes:
    //   'mock'       — deterministic built-in command staff (no external LLM required)
    //   'dwemerllm'  — DwemerDistro LLM Studio at http://127.0.0.1:1234/v1/chat/completions
    //   'openrouter' — https://openrouter.ai/api/v1/chat/completions (inherits DwemerDistro's global
    //                  dwemer.core_api_badge 'OpenRouter' key when api_key is blank; default model
    //                  deepseek/deepseek-v4.1-flash)
    //   'openai'     — OpenAI or OpenAI-compatible API at base_url (+ /chat/completions)
    //   'local'      — Local OpenAI-compatible endpoint at base_url
    'llm' => [
        // Optional overrides by side and staff role. Empty inherits historical presets.
        'commanders' => [],
        'mode' => 'mock',
        'base_url' => '',
        'model' => '',
        'api_key' => '',
        'timeout_seconds' => 30,
        'max_tokens' => 800,
        'temperature' => 0.4,

        // Optional per-role overrides. Empty string values inherit the base llm setting above.
        'roles' => [
            'cinc' => [
                'mode' => '',
                'base_url' => '',
                'model' => '',
                'api_key' => '',
            ],
            'logistics' => [
                'mode' => '',
                'base_url' => '',
                'model' => '',
                'api_key' => '',
            ],
            'air' => [
                'mode' => '',
                'base_url' => '',
                'model' => '',
                'api_key' => '',
            ],
            'frontline' => [
                'mode' => '',
                'base_url' => '',
                'model' => '',
                'api_key' => '',
            ],
            'rear' => [
                'mode' => '',
                'base_url' => '',
                'model' => '',
                'api_key' => '',
            ],
        ],

        // Optional per-side role overrides ('axis' / 'cw'). Empty values fall back to 'roles' above.
        'sides' => [
            'axis' => [],
            'cw' => [],
        ],

        // Multi-round War Council debate settings (Parallel Briefs -> Rebuttals -> C-in-C Synthesis).
        'council' => [
            'enabled' => true,
            'mode' => 'council', // 'council' (3-round parallel debate) | 'single' (1-round)
            'max_rounds' => 3,
            'rebuttal_enabled' => true,
            'memory_limit' => 8,
            'digest_turns' => 3,
        ],

        // Stage-level fast Decision Model ('mock' | 'jev' [typesafe/jev-1.13] | 'llm').
        'decision' => [
            'enabled' => true,
            'provider' => 'mock',
            'url' => '',
            'model' => '',
            'api_key' => '',
            'timeout_ms' => 1500,
            'min_confidence' => 0.5,
        ],
    ],

    // Autonomous background campaign worker settings (scripts/worker.php & scripts/service.sh).
    'worker' => [
        'poll_interval_ms' => 500,
        'default_speed_ms' => 1500,
        'max_phases_per_tick' => 1,
        'pid_file' => '/tmp/cna_worker.pid',
        'log_file' => '/tmp/cna_worker.log',
    ],

    // Application limits and persistence defaults.
    'app' => [
        'event_log_limit' => 50000,
        'auto_checkpoint_every_turn' => true,
    ],
];
