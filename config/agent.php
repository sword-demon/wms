<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Laravel AI SDK provider / model
    |--------------------------------------------------------------------------
    |
    | 留空时使用 config/ai.php 中的默认 provider 与模型。模型提供方只能通过
    | Laravel AI SDK 配置替换，业务代码不直接依赖某个供应商。
    |
    */
    'provider' => env('WMS_AGENT_PROVIDER'),
    'model' => env('WMS_AGENT_MODEL'),
    'timeout_seconds' => (int) env('WMS_AGENT_TIMEOUT_SECONDS', 20),
    'max_attempts' => (int) env('WMS_AGENT_MAX_ATTEMPTS', 2),
    'retry_backoff_ms' => (int) env('WMS_AGENT_RETRY_BACKOFF_MS', 100),

    // rule: 失败时回退确定性规则基线；manual: 记录失败并转人工列表。
    'fallback_mode' => env('WMS_AGENT_FALLBACK_MODE', 'rule'),
    'prompt_version' => env('WMS_AGENT_PROMPT_VERSION', 'wms-agent-v1'),
    'max_candidates' => (int) env('WMS_AGENT_MAX_CANDIDATES', 50),
    'rate_limit_per_minute' => (int) env('WMS_AGENT_RATE_LIMIT_PER_MINUTE', 30),

    'execution' => [
        'queue' => [
            'tries' => (int) env('WMS_AGENT_COMMAND_TRIES', 3),
            'backoff' => array_map(
                static fn (string $seconds): int => (int) $seconds,
                explode(',', (string) env('WMS_AGENT_COMMAND_BACKOFF', '10,60')),
            ),
        ],
    ],
];
