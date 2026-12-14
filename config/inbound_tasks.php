<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 入库任务队列重试配置
    |--------------------------------------------------------------------------
    |
    | 瞬时故障按 backoff 秒数退避重试，达到 tries 后进入人工处理队列。
    | 永久业务错误在任务内直接失败，不进行重试。
    |
    */
    'queue' => [
        'aggregate' => [
            'tries' => (int) env('INBOUND_TASK_AGGREGATE_TRIES', 3),
            'backoff' => array_map(
                static fn (string $seconds): int => (int) $seconds,
                explode(',', (string) env('INBOUND_TASK_AGGREGATE_BACKOFF', '10,60')),
            ),
        ],
        'assign' => [
            'tries' => (int) env('INBOUND_TASK_ASSIGN_TRIES', 3),
            'backoff' => array_map(
                static fn (string $seconds): int => (int) $seconds,
                explode(',', (string) env('INBOUND_TASK_ASSIGN_BACKOFF', '10,60')),
            ),
        ],
    ],

];
