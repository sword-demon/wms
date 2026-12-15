<?php

namespace App\Services;

use App\Models\InboundTaskManualItem;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 将耗尽的队列任务记录到人工处理队列；同一命令重复失败只保留一条。
 */
class InboundTaskManualService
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
    ): InboundTaskManualItem {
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
    ): InboundTaskManualItem {
        return DB::transaction(function () use (
            $command,
            $dedupeKey,
            $context,
            $exception,
            $taskId,
            $warehouseId,
            $actorId,
            $attempts,
        ): InboundTaskManualItem {
            $item = InboundTaskManualItem::query()
                ->where('dedupe_key', $dedupeKey)
                ->lockForUpdate()
                ->first();

            if ($item === null) {
                return InboundTaskManualItem::query()->create([
                    'command' => $command,
                    'dedupe_key' => $dedupeKey,
                    'inbound_task_id' => $taskId,
                    'warehouse_id' => $warehouseId,
                    'actor_id' => $actorId,
                    'status' => 'open',
                    'attempts' => max(1, $attempts),
                    'error' => mb_substr($exception->getMessage(), 0, 2000),
                    'context' => $context,
                    'resolved_by' => null,
                    'resolved_at' => null,
                ]);
            }

            $item->update([
                'command' => $command,
                'inbound_task_id' => $taskId ?? $item->inbound_task_id,
                'warehouse_id' => $warehouseId ?? $item->warehouse_id,
                'actor_id' => $actorId ?? $item->actor_id,
                'status' => 'open',
                'attempts' => $item->attempts + max(1, $attempts),
                'error' => mb_substr($exception->getMessage(), 0, 2000),
                'context' => $context,
                'resolved_by' => null,
                'resolved_at' => null,
            ]);

            return $item->refresh();
        }, attempts: 3);
    }
}
