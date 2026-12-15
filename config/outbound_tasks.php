<?php

return [

    /*
    |--------------------------------------------------------------------------
    | 出库发货队列重试配置
    |--------------------------------------------------------------------------
    |
    | 瞬时故障按 backoff 秒数退避；达到 tries 后记录人工处理条目。
    | 永久业务错误直接失败，不重试。
    |
    */
    'queue' => [
        'ship' => [
            'tries' => (int) env('OUTBOUND_TASK_SHIP_TRIES', 3),
            'backoff' => array_map(
                static fn (string $seconds): int => (int) $seconds,
                explode(',', (string) env('OUTBOUND_TASK_SHIP_BACKOFF', '10,60')),
            ),
        ],
    ],

];
