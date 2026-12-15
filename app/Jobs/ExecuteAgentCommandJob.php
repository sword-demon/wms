<?php

namespace App\Jobs;

use App\Models\AgentCommand;
use App\Services\AgentExecutionService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Throwable;

/**
 * Agent 授权命令队列执行：业务/授权永久错误在服务内直接转人工不重试；
 * 瞬时异常按 tries/backoff 有限重试，耗尽后记录终态与最后错误并进入人工处理。
 */
class ExecuteAgentCommandJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries;

    /** @var list<int> */
    public array $backoff;

    public function __construct(
        public readonly int $commandId,
    ) {
        $this->tries = max(1, (int) config('agent.execution.queue.tries', 3));
        $this->backoff = array_values(array_map(
            'intval',
            (array) config('agent.execution.queue.backoff', [10, 60]),
        ));
    }

    public function handle(AgentExecutionService $execution): void
    {
        $command = AgentCommand::query()->find($this->commandId);

        if (! $command instanceof AgentCommand || $command->status->isTerminal()) {
            return;
        }

        $execution->execute($command);
    }

    public function failed(?Throwable $exception): void
    {
        app(AgentExecutionService::class)->markExhausted(
            $this->commandId,
            $exception,
            max(1, $this->attempts()),
        );
    }
}
