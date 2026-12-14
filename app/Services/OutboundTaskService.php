<?php

namespace App\Services;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Enums\OutboundTaskStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\OutboundTask;
use App\Models\OutboundTaskEvent;
use App\Models\StockReservation;
use App\Models\User;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * 出库任务：把有效预占的出库单明细转成可波次的作业单元。
 */
class OutboundTaskService
{
    public function __construct(private readonly OutboundNumberService $numbers) {}

    public function createFromDocumentLine(
        User $actor,
        int $documentLineId,
        int $priority = 0,
        ?string $idempotencyKey = null,
    ): OutboundTask {
        $this->assertPermission($actor, 'outbound.task.create');
        $this->assertPriority($priority);
        $key = $idempotencyKey === null ? null : trim($idempotencyKey);
        $key = $key === '' ? null : $key;

        try {
            return DB::transaction(function () use ($actor, $documentLineId, $priority, $key): OutboundTask {
                if ($key !== null) {
                    $existing = OutboundTask::query()
                        ->where('idempotency_key', $key)
                        ->lockForUpdate()
                        ->first();

                    if ($existing !== null) {
                        $this->assertSameTaskRequest($existing, $actor, $documentLineId, $priority);

                        return $existing;
                    }
                }

                $documentId = DocumentLine::query()->whereKey($documentLineId)->value('document_id');

                if ($documentId === null) {
                    throw new BusinessRuleException('来源明细不存在');
                }

                $document = Document::query()->whereKey((int) $documentId)->lockForUpdate()->first();
                $line = DocumentLine::query()->whereKey($documentLineId)->lockForUpdate()->first();

                if (! $document instanceof Document || ! $line instanceof DocumentLine) {
                    throw new BusinessRuleException('来源单据或明细不存在');
                }

                if ($document->doc_type !== DocumentType::Outbound
                    || $document->status !== DocumentStatus::Draft
                    || $line->document_id !== $document->getKey()) {
                    throw new BusinessRuleException('只能从草稿出库单明细创建出库任务');
                }

                WarehouseAccess::assert($actor, $document->warehouse_id);

                $existingTasks = OutboundTask::query()
                    ->where('document_line_id', $line->getKey())
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                $reservation = StockReservation::query()
                    ->where('document_line_id', $line->getKey())
                    ->where('document_id', $document->getKey())
                    ->where('warehouse_id', $document->warehouse_id)
                    ->where('location_id', $line->location_id)
                    ->where('item_id', $line->item_id)
                    ->where('lot_id', $line->lot_id)
                    ->where('status', 'active')
                    ->where('expires_at', '>', now())
                    ->lockForUpdate()
                    ->first();

                if ($reservation === null || ! Quantity::isPositive((string) $reservation->quantity)) {
                    throw new BusinessRuleException('来源明细没有有效预占，不能创建出库任务');
                }

                $existingActive = $existingTasks->first(
                    static fn (OutboundTask $task): bool => $task->stock_reservation_id === $reservation->getKey()
                        && ! $task->status->isTerminal(),
                );

                if ($existingActive !== null) {
                    return $existingActive;
                }

                return $this->persistTask($actor, $document, $line, $reservation, $priority, $key);
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            if ($key === null) {
                throw $exception;
            }

            $existing = OutboundTask::query()->where('idempotency_key', $key)->first();

            if ($existing === null) {
                throw $exception;
            }

            $this->assertSameTaskRequest($existing, $actor, $documentLineId, $priority);

            return $existing;
        }
    }

    /**
     * @return array{tasks: Collection<int, OutboundTask>, skipped: int}
     */
    public function generateFromReservations(User $actor, int $warehouseId): array
    {
        $this->assertPermission($actor, 'outbound.task.create');
        WarehouseAccess::assert($actor, $warehouseId);

        return DB::transaction(function () use ($actor, $warehouseId): array {
            $reservations = StockReservation::query()
                ->where('warehouse_id', $warehouseId)
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            /** @var Collection<int, OutboundTask> $tasks */
            $tasks = new Collection;
            $skipped = 0;

            foreach ($reservations as $reservation) {
                $existing = OutboundTask::query()
                    ->where('stock_reservation_id', $reservation->getKey())
                    ->whereNotIn('status', [
                        OutboundTaskStatus::Completed->value,
                        OutboundTaskStatus::Cancelled->value,
                    ])
                    ->first();

                if ($existing !== null) {
                    continue;
                }

                $line = DocumentLine::query()->with(['document'])->find($reservation->document_line_id);

                if (! $line instanceof DocumentLine
                    || ! $line->document instanceof Document
                    || $line->document->doc_type !== DocumentType::Outbound
                    || $line->document->status !== DocumentStatus::Draft
                    || $line->document->warehouse_id !== $warehouseId
                    || $line->document_id !== $reservation->document_id
                    || ! Quantity::isPositive((string) $reservation->quantity)) {
                    $skipped++;

                    continue;
                }

                $tasks->push($this->persistTask($actor, $line->document, $line, $reservation, 0, null));
            }

            return ['tasks' => $tasks, 'skipped' => $skipped];
        }, attempts: 3);
    }

    /**
     * 来源出库单更新/审核/作废后，使现有出库任务失效并释放其波次占用。
     */
    public function cancelForDocument(int $documentId, User $actor, string $reason): int
    {
        return DB::transaction(function () use ($documentId, $actor, $reason): int {
            $tasks = OutboundTask::query()
                ->where('document_id', $documentId)
                ->whereNotIn('status', [
                    OutboundTaskStatus::Completed->value,
                    OutboundTaskStatus::Cancelled->value,
                ])
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($tasks as $task) {
                $statusBefore = $task->status;
                $remainingBefore = (string) $task->remaining_quantity;
                $cancelledAfter = Quantity::add((string) $task->cancelled_quantity, $remainingBefore);
                $task->update([
                    'status' => OutboundTaskStatus::Cancelled,
                    'current_wave_id' => null,
                    'cancelled_quantity' => $cancelledAfter,
                    'remaining_quantity' => '0.000',
                    'cancelled_by' => $actor->getKey(),
                    'cancelled_at' => now(),
                    'cancel_reason' => $reason,
                ]);

                OutboundTaskEvent::query()->create([
                    'outbound_task_id' => $task->getKey(),
                    'event_type' => 'cancelled',
                    'quantity' => $remainingBefore,
                    'actor_id' => $actor->getKey(),
                    'actor_type' => 'user',
                    'idempotency_key' => null,
                    'payload' => [
                        'scope' => 'source_document',
                        'source_document_id' => $documentId,
                        'reason' => $reason,
                        'status_before' => $statusBefore->value,
                        'status_after' => OutboundTaskStatus::Cancelled->value,
                        'picked_quantity' => (string) $task->picked_quantity,
                        'short_quantity' => (string) $task->short_quantity,
                        'cancelled_quantity_after' => $cancelledAfter,
                    ],
                    'created_at' => now(),
                ]);
            }

            return $tasks->count();
        }, attempts: 3);
    }

    public function hasOpenTasksForDocument(int $documentId): bool
    {
        return OutboundTask::query()
            ->where('document_id', $documentId)
            ->whereNotIn('status', [
                OutboundTaskStatus::Completed->value,
                OutboundTaskStatus::Cancelled->value,
            ])
            ->exists();
    }

    private function persistTask(
        User $actor,
        Document $document,
        DocumentLine $line,
        StockReservation $reservation,
        int $priority,
        ?string $idempotencyKey,
    ): OutboundTask {
        return OutboundTask::query()->create([
            'task_no' => $this->numbers->nextTask(),
            'warehouse_id' => $document->warehouse_id,
            'document_id' => $document->getKey(),
            'document_line_id' => $line->getKey(),
            'stock_reservation_id' => $reservation->getKey(),
            'item_id' => $line->item_id,
            'lot_id' => $line->lot_id,
            'location_id' => $line->location_id,
            'priority' => $priority,
            'planned_quantity' => (string) $reservation->quantity,
            'picked_quantity' => '0.000',
            'short_quantity' => '0.000',
            'cancelled_quantity' => '0.000',
            'remaining_quantity' => (string) $reservation->quantity,
            'status' => OutboundTaskStatus::Pending,
            'current_wave_id' => null,
            'idempotency_key' => $idempotencyKey,
            'created_by' => $actor->getKey(),
        ]);
    }

    private function assertSameTaskRequest(
        OutboundTask $existing,
        User $actor,
        int $documentLineId,
        int $priority,
    ): void {
        if ($existing->created_by !== $actor->getKey()
            || $existing->document_line_id !== $documentLineId
            || $existing->priority !== $priority) {
            throw new BusinessRuleException('幂等键已用于不同的出库任务创建请求');
        }
    }

    private function assertPriority(int $priority): void
    {
        if ($priority < 0 || $priority > 100) {
            throw new BusinessRuleException('任务优先级允许范围 0 ~ 100');
        }
    }

    private function assertPermission(User $actor, string $permission): void
    {
        if (! $actor->hasPermission($permission)) {
            throw new AuthorizationException('没有权限执行该操作');
        }
    }
}
