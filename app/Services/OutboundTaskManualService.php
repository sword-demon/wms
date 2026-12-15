<?php

namespace App\Services;

use App\Enums\OutboundTaskStatus;
use App\Models\OutboundTask;
use App\Models\OutboundTaskEvent;
use App\Models\OutboundTaskManualItem;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 出库任务异常/发货失败的人工队列记录与人工处理。
 */
class OutboundTaskManualService
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function record(
        string $command,
        string $dedupeKey,
        array $context,
        Throwable $exception,
        ?int $taskId = null,
        ?int $warehouseId = null,
        ?int $actorId = null,
        int $attempts = 1,
    ): OutboundTaskManualItem {
        try {
            return $this->upsert(
                $command,
                $dedupeKey,
                $context,
                $exception,
                $taskId,
                $warehouseId,
                $actorId,
                $attempts,
            );
        } catch (UniqueConstraintViolationException) {
            return $this->upsert(
                $command,
                $dedupeKey,
                $context,
                $exception,
                $taskId,
                $warehouseId,
                $actorId,
                $attempts,
            );
        }
    }

    /**
     * @param  list<int>  $taskIds
     */
    public function resolveForTasks(array $taskIds, User $actor, ?string $note = null): int
    {
        if ($taskIds === []) {
            return 0;
        }

        return OutboundTaskManualItem::query()
            ->whereIn('outbound_task_id', $taskIds)
            ->where('status', 'open')
            ->update([
                'status' => 'resolved',
                'resolution_note' => $note,
                'resolved_by' => $actor->getKey(),
                'resolved_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function resolveItem(User $actor, OutboundTaskManualItem $item, ?string $note = null): OutboundTaskManualItem
    {
        return DB::transaction(function () use ($actor, $item, $note): OutboundTaskManualItem {
            $taskId = $item->outbound_task_id;
            $task = $taskId === null
                ? null
                : OutboundTask::query()->whereKey($taskId)->lockForUpdate()->first();
            $locked = OutboundTaskManualItem::query()->whereKey($item->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === 'resolved') {
                return $locked;
            }

            if ($task instanceof OutboundTask
                && $task->status === OutboundTaskStatus::Exception
                && $task->reviewed_at !== null) {
                $task->update([
                    'status' => OutboundTaskStatus::Reviewed,
                    'exception_reason' => null,
                ]);
                OutboundTaskEvent::query()->create([
                    'outbound_task_id' => $task->getKey(),
                    'event_type' => 'exception_resolved',
                    'quantity' => null,
                    'actor_id' => $actor->getKey(),
                    'actor_type' => 'user',
                    'idempotency_key' => null,
                    'payload' => [
                        'status_before' => OutboundTaskStatus::Exception->value,
                        'status_after' => OutboundTaskStatus::Reviewed->value,
                        'resolution_note' => $note,
                    ],
                    'created_at' => now(),
                ]);
            }

            $locked->update([
                'status' => 'resolved',
                'resolution_note' => $note,
                'resolved_by' => $actor->getKey(),
                'resolved_at' => now(),
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function upsert(
        string $command,
        string $dedupeKey,
        array $context,
        Throwable $exception,
        ?int $taskId,
        ?int $warehouseId,
        ?int $actorId,
        int $attempts,
    ): OutboundTaskManualItem {
        return DB::transaction(function () use (
            $command,
            $dedupeKey,
            $context,
            $exception,
            $taskId,
            $warehouseId,
            $actorId,
            $attempts,
        ): OutboundTaskManualItem {
            $item = OutboundTaskManualItem::query()
                ->where('dedupe_key', $dedupeKey)
                ->lockForUpdate()
                ->first();

            if ($item === null) {
                return OutboundTaskManualItem::query()->create([
                    'command' => $command,
                    'dedupe_key' => $dedupeKey,
                    'outbound_task_id' => $taskId,
                    'warehouse_id' => $warehouseId,
                    'actor_id' => $actorId,
                    'status' => 'open',
                    'attempts' => max(1, $attempts),
                    'error' => mb_substr($exception->getMessage(), 0, 2000),
                    'context' => $context,
                ]);
            }

            $item->update([
                'command' => $command,
                'outbound_task_id' => $taskId ?? $item->outbound_task_id,
                'warehouse_id' => $warehouseId ?? $item->warehouse_id,
                'actor_id' => $actorId ?? $item->actor_id,
                'status' => 'open',
                'attempts' => max($item->attempts, max(1, $attempts)),
                'error' => mb_substr($exception->getMessage(), 0, 2000),
                'context' => $context,
                'resolution_note' => null,
                'resolved_by' => null,
                'resolved_at' => null,
            ]);

            return $item->refresh();
        }, attempts: 3);
    }
}
