<?php

namespace App\Jobs;

use App\Exceptions\BusinessRuleException;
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
 * 异步聚合入库任务；同一命令重复消费不会重复生成任务。
 *
 * 业务/授权错误属于永久错误，直接失败并进入人工处理队列；
 * 其他瞬时异常按 tries/backoff 有限重试，耗尽后由 failed() 进入人工处理队列。
 */
class PlanInboundTasksJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries;

    /** @var list<int> */
    public array $backoff;

    public function __construct(
        public readonly int $actorId,
        public readonly ?int $warehouseId = null,
        public readonly ?int $ruleVersionId = null,
        public readonly ?string $idempotencyKey = null,
    ) {
        $this->tries = max(1, (int) config('inbound_tasks.queue.aggregate.tries', 3));
        $this->backoff = array_values(array_map(
            'intval',
            (array) config('inbound_tasks.queue.aggregate.backoff', [10, 60]),
        ));
    }

    public function handle(InboundTaskService $tasks, AuditLogger $audit): void
    {
        $actor = User::query()->find($this->actorId);

        if (! $actor instanceof User) {
            $this->fail(new BusinessRuleException('触发入库任务规划的用户不存在'));

            return;
        }

        try {
            $result = $tasks->aggregate(
                $actor,
                $this->warehouseId,
                $this->ruleVersionId,
                $this->idempotencyKey,
            );
        } catch (BusinessRuleException|AuthorizationException $exception) {
            $this->fail($exception);

            return;
        }

        if ($result['tasks']->isEmpty() || $result['replayed']) {
            return;
        }

        $audit->record($actor, 'inbound.task.aggregate', null, [
            'warehouse_id' => $this->warehouseId,
            'rule_version_id' => $result['rule_version']->getKey(),
            'created_task_ids' => $result['tasks']->map(static fn ($task): int => (int) $task->getKey())->all(),
            'created_count' => $result['tasks']->count(),
            'source' => 'queue',
            'idempotency_key' => $this->idempotencyKey,
        ]);
    }

    public function failed(?Throwable $exception): void
    {
        $exception ??= new RuntimeException('入库任务规划队列任务失败');
        $context = [
            'actor_id' => $this->actorId,
            'warehouse_id' => $this->warehouseId,
            'rule_version_id' => $this->ruleVersionId,
            'idempotency_key' => $this->idempotencyKey,
        ];
        $dedupeKey = 'aggregate:'.$this->actorId.':'.sha1(json_encode($context, JSON_THROW_ON_ERROR));

        app(InboundTaskManualService::class)->record(
            'aggregate_inbound_tasks',
            $dedupeKey,
            $context,
            $exception,
            null,
            $this->warehouseId,
            $this->actorId,
            max(1, $this->attempts()),
        );
    }
}
