<?php

namespace App\Jobs;

use App\Enums\OutboundTaskStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\OutboundTask;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\OutboundPickingExecutionService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use RuntimeException;
use Throwable;

/**
 * 异步发货：重复投递不会重复审核单据或扣减库存；失败耗尽进入人工队列。
 */
class ShipOutboundTaskJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries;

    /** @var list<int> */
    public array $backoff;

    public function __construct(
        public readonly int $taskId,
        public readonly int $actorId,
    ) {
        $this->tries = max(1, (int) config('outbound_tasks.queue.ship.tries', 3));
        $this->backoff = array_values(array_map(
            'intval',
            (array) config('outbound_tasks.queue.ship.backoff', [10, 60]),
        ));
    }

    public function handle(OutboundPickingExecutionService $execution, AuditLogger $audit): void
    {
        $actor = User::query()->find($this->actorId);
        $task = OutboundTask::query()->find($this->taskId);

        if (! $actor instanceof User || ! $task instanceof OutboundTask) {
            $this->fail(new BusinessRuleException('发货队列任务或触发用户不存在'));

            return;
        }

        if ($task->status === OutboundTaskStatus::Completed) {
            return;
        }

        try {
            $shipped = $execution->ship($actor, $task);
        } catch (BusinessRuleException|AuthorizationException $exception) {
            $this->fail($exception);

            return;
        }

        $audit->record($actor, 'outbound.task.ship', $shipped, [
            'task_no' => $shipped->task_no,
            'document_id' => $shipped->document_id,
            'quantity' => $shipped->picked_quantity,
            'source' => 'queue',
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        $exception ??= new RuntimeException('出库任务发货队列任务失败');
        $actor = User::query()->find($this->actorId);

        app(OutboundPickingExecutionService::class)->markShipFailure(
            $this->taskId,
            $actor instanceof User ? $actor : null,
            $exception,
            max(1, $this->attempts()),
        );
    }
}
