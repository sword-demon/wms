<?php

namespace App\Jobs;

use App\Exceptions\BusinessRuleException;
use App\Models\InboundTask;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\InboundTaskManualService;
use App\Services\InboundTaskService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Throwable;

/**
 * 异步按工作负载分配任务；已分配任务重复消费保持幂等，不重新分配也不重复写事件。
 */
class AssignInboundTaskJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries;

    /** @var list<int> */
    public array $backoff;

    public function __construct(
        public readonly int $taskId,
        public readonly int $actorId,
    ) {
        $this->tries = max(1, (int) config('inbound_tasks.queue.assign.tries', 3));
        $this->backoff = array_values(array_map(
            'intval',
            (array) config('inbound_tasks.queue.assign.backoff', [10, 60]),
        ));
    }

    public function handle(InboundTaskService $tasks, AuditLogger $audit): void
    {
        $actor = User::query()->find($this->actorId);
        $task = InboundTask::query()->find($this->taskId);

        if (! $actor instanceof User || ! $task instanceof InboundTask) {
            $this->fail(new BusinessRuleException('队列任务或触发用户不存在'));

            return;
        }

        if ($task->assigned_to !== null || ! $task->status->isActive()) {
            return;
        }

        try {
            $assigned = $tasks->assign($actor, $task);
        } catch (BusinessRuleException|AuthorizationException $exception) {
            $this->fail($exception);

            return;
        }

        if ($assigned->assigned_to !== null && $assigned->assigned_by === $actor->getKey()) {
            $audit->record($actor, 'inbound.task.assign', $assigned, [
                'task_no' => $assigned->task_no,
                'assignee_id' => $assigned->assigned_to,
                'method' => 'load_balanced',
                'source' => 'queue',
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        $exception ??= new RuntimeException('入库任务分配队列任务失败');
        $task = InboundTask::query()->find($this->taskId);
        $context = [
            'task_id' => $this->taskId,
            'actor_id' => $this->actorId,
        ];

        app(InboundTaskManualService::class)->record(
            'assign_inbound_task',
            'assign:'.$this->taskId,
            $context,
            $exception,
            $this->taskId,
            $task?->warehouse_id,
            $this->actorId,
            max(1, $this->attempts()),
        );
    }
}
