<?php

namespace App\Services;

use App\Enums\OutboundTaskStatus;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\OutboundShipNotReadyException;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\OutboundTask;
use App\Models\OutboundTaskEvent;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\User;
use App\Support\AgentExecutionGrant;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * 出库任务的领取、拣货执行、短拣、复核、发货与取消。
 */
class OutboundPickingExecutionService
{
    public function __construct(
        private readonly DocumentService $documents,
        private readonly OutboundTaskManualService $manual,
    ) {}

    public function claim(User $actor, OutboundTask $task): OutboundTask
    {
        $this->assertPermission($actor, 'outbound.picking.claim');
        WarehouseAccess::assert($actor, $task->warehouse_id);

        return DB::transaction(function () use ($actor, $task): OutboundTask {
            $locked = OutboundTask::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === OutboundTaskStatus::InProgress) {
                if ($locked->claimed_by === $actor->getKey()) {
                    return $locked;
                }

                throw new BusinessRuleException('任务已被其他操作员领取');
            }

            if ($locked->status !== OutboundTaskStatus::Released) {
                throw new BusinessRuleException('只有已释放的任务可以领取');
            }

            $locked->update([
                'status' => OutboundTaskStatus::InProgress,
                'claimed_by' => $actor->getKey(),
                'claimed_at' => now(),
            ]);

            OutboundTaskEvent::query()->create([
                'outbound_task_id' => $locked->getKey(),
                'event_type' => 'claimed',
                'quantity' => null,
                'actor_id' => $actor->getKey(),
                'actor_type' => 'user',
                'idempotency_key' => null,
                'payload' => [
                    'status_before' => OutboundTaskStatus::Released->value,
                    'status_after' => OutboundTaskStatus::InProgress->value,
                ],
                'created_at' => now(),
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }

    public function recordPick(
        User $actor,
        OutboundTask $task,
        string $quantity,
        string $idempotencyKey,
    ): OutboundTask {
        $this->assertPermission($actor, 'outbound.picking.execute');
        WarehouseAccess::assert($actor, $task->warehouse_id);
        $key = trim($idempotencyKey);

        if ($key === '') {
            throw new BusinessRuleException('记录拣货必须提供幂等键');
        }

        $pickedNow = Quantity::normalize($quantity);

        if (! Quantity::isPositive($pickedNow)) {
            throw new BusinessRuleException('拣货数量必须大于 0');
        }

        try {
            return DB::transaction(function () use ($actor, $task, $pickedNow, $key): OutboundTask {
                $locked = OutboundTask::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();
                $existing = OutboundTaskEvent::query()->where('idempotency_key', $key)->lockForUpdate()->first();

                if ($existing !== null) {
                    if ($existing->outbound_task_id !== $locked->getKey()
                        || $existing->event_type !== 'pick_recorded'
                        || $existing->actor_id !== $actor->getKey()
                        || Quantity::compare((string) $existing->quantity, $pickedNow) !== 0) {
                        throw new BusinessRuleException('幂等键已用于不同的拣货请求');
                    }

                    return $locked;
                }

                if ($locked->claimed_by !== $actor->getKey()) {
                    throw new AuthorizationException('只有领取任务的操作员可以记录拣货');
                }

                if (! in_array($locked->status, [OutboundTaskStatus::InProgress, OutboundTaskStatus::PartiallyPicked], true)) {
                    throw new BusinessRuleException('当前任务状态不能记录拣货');
                }

                $pickedAfter = Quantity::add((string) $locked->picked_quantity, $pickedNow);

                if (Quantity::compare($pickedAfter, (string) $locked->planned_quantity) > 0) {
                    throw new BusinessRuleException('拣货数量不能超过分配量');
                }

                $remainingAfter = Quantity::sub(
                    Quantity::sub((string) $locked->planned_quantity, $pickedAfter),
                    (string) $locked->short_quantity,
                );
                $statusAfter = Quantity::isPositive($remainingAfter)
                    ? OutboundTaskStatus::PartiallyPicked
                    : OutboundTaskStatus::PendingReview;
                $locked->update([
                    'picked_quantity' => $pickedAfter,
                    'remaining_quantity' => $remainingAfter,
                    'status' => $statusAfter,
                ]);

                OutboundTaskEvent::query()->create([
                    'outbound_task_id' => $locked->getKey(),
                    'event_type' => 'pick_recorded',
                    'quantity' => $pickedNow,
                    'actor_id' => $actor->getKey(),
                    'actor_type' => 'user',
                    'idempotency_key' => $key,
                    'payload' => [
                        'picked_after' => $pickedAfter,
                        'remaining_after' => $remainingAfter,
                        'status_after' => $statusAfter->value,
                    ],
                    'created_at' => now(),
                ]);

                return $locked->refresh();
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = OutboundTaskEvent::query()->where('idempotency_key', $key)->first();

            if (! $existing instanceof OutboundTaskEvent) {
                throw $exception;
            }

            if ($existing->outbound_task_id !== $task->getKey()
                || $existing->event_type !== 'pick_recorded'
                || $existing->actor_id !== $actor->getKey()
                || Quantity::compare((string) $existing->quantity, $pickedNow) !== 0) {
                throw new BusinessRuleException('幂等键已用于不同的拣货请求');
            }

            return OutboundTask::query()->whereKey($task->getKey())->firstOrFail();
        }
    }

    public function reportShort(
        User $actor,
        OutboundTask $task,
        string $reason,
        string $idempotencyKey,
    ): OutboundTask {
        $this->assertPermission($actor, 'outbound.picking.execute');
        WarehouseAccess::assert($actor, $task->warehouse_id);
        $key = trim($idempotencyKey);
        $reason = trim($reason);

        if ($key === '') {
            throw new BusinessRuleException('登记短拣必须提供幂等键');
        }

        if ($reason === '') {
            throw new BusinessRuleException('短拣必须填写原因');
        }

        try {
            return DB::transaction(function () use ($actor, $task, $reason, $key): OutboundTask {
                $locked = OutboundTask::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();
                $existing = OutboundTaskEvent::query()->where('idempotency_key', $key)->lockForUpdate()->first();

                if ($existing !== null) {
                    $existingReason = $existing->payload['reason'] ?? null;

                    if ($existing->outbound_task_id !== $locked->getKey()
                        || $existing->event_type !== 'short_reported'
                        || $existing->actor_id !== $actor->getKey()
                        || $existingReason !== $reason) {
                        throw new BusinessRuleException('幂等键已用于不同的短拣请求');
                    }

                    return $locked;
                }

                if ($locked->claimed_by !== $actor->getKey()) {
                    throw new AuthorizationException('只有领取任务的操作员可以登记短拣');
                }

                if (! in_array($locked->status, [OutboundTaskStatus::InProgress, OutboundTaskStatus::PartiallyPicked], true)) {
                    throw new BusinessRuleException('当前任务状态不能登记短拣');
                }

                $remainingBefore = (string) $locked->remaining_quantity;

                if (! Quantity::isPositive($remainingBefore)) {
                    throw new BusinessRuleException('任务没有剩余拣货数量可登记短拣');
                }

                $picked = (string) $locked->picked_quantity;

                if ($locked->stock_reservation_id !== null) {
                    $reservation = StockReservation::query()
                        ->whereKey($locked->stock_reservation_id)
                        ->lockForUpdate()
                        ->first();

                    if ($reservation !== null && $reservation->status === 'active') {
                        if (Quantity::isPositive($picked)) {
                            $reservation->update(['quantity' => $picked]);
                        } else {
                            $reservation->update([
                                'quantity' => '0.000',
                                'status' => 'released',
                                'resolved_at' => now(),
                            ]);
                        }
                    }
                }

                $shortAfter = Quantity::add((string) $locked->short_quantity, $remainingBefore);
                $locked->update([
                    'short_quantity' => $shortAfter,
                    'remaining_quantity' => '0.000',
                    'short_reason' => $reason,
                    'status' => OutboundTaskStatus::PendingReview,
                ]);

                OutboundTaskEvent::query()->create([
                    'outbound_task_id' => $locked->getKey(),
                    'event_type' => 'short_reported',
                    'quantity' => $remainingBefore,
                    'actor_id' => $actor->getKey(),
                    'actor_type' => 'user',
                    'idempotency_key' => $key,
                    'payload' => [
                        'reason' => $reason,
                        'planned_quantity' => (string) $locked->planned_quantity,
                        'picked_quantity' => $picked,
                        'short_quantity_after' => $shortAfter,
                        'reservation_quantity_after' => $locked->stock_reservation_id === null
                            ? null
                            : StockReservation::query()->whereKey($locked->stock_reservation_id)->value('quantity'),
                    ],
                    'created_at' => now(),
                ]);

                $this->manual->record(
                    'short_pick_outbound_task',
                    'short:'.$locked->getKey(),
                    [
                        'task_id' => $locked->getKey(),
                        'task_no' => $locked->task_no,
                        'reason' => $reason,
                        'planned_quantity' => (string) $locked->planned_quantity,
                        'picked_quantity' => $picked,
                        'short_quantity' => $shortAfter,
                    ],
                    new BusinessRuleException('短拣：'.$reason),
                    $locked->getKey(),
                    $locked->warehouse_id,
                    $actor->getKey(),
                );

                return $locked->refresh();
            }, attempts: 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = OutboundTaskEvent::query()->where('idempotency_key', $key)->first();

            if (! $existing instanceof OutboundTaskEvent) {
                throw $exception;
            }

            if ($existing->outbound_task_id !== $task->getKey()
                || $existing->event_type !== 'short_reported'
                || $existing->actor_id !== $actor->getKey()
                || ($existing->payload['reason'] ?? null) !== $reason) {
                throw new BusinessRuleException('幂等键已用于不同的短拣请求');
            }

            return OutboundTask::query()->whereKey($task->getKey())->firstOrFail();
        }
    }

    public function review(
        User $actor,
        OutboundTask $task,
        ?AgentExecutionGrant $grant = null,
    ): OutboundTask {
        $this->assertPermission($actor, 'outbound.picking.review', $grant);
        WarehouseAccess::assert($actor, $task->warehouse_id);

        return DB::transaction(function () use ($actor, $task): OutboundTask {
            $locked = OutboundTask::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();

            if (in_array($locked->status, [OutboundTaskStatus::Reviewed, OutboundTaskStatus::Completed], true)) {
                return $locked;
            }

            if ($locked->status !== OutboundTaskStatus::PendingReview) {
                throw new BusinessRuleException('当前任务状态不能复核');
            }

            $this->assertReviewMatchesDocument($locked);

            $locked->update([
                'status' => OutboundTaskStatus::Reviewed,
                'reviewed_by' => $actor->getKey(),
                'reviewed_at' => now(),
            ]);

            OutboundTaskEvent::query()->create([
                'outbound_task_id' => $locked->getKey(),
                'event_type' => 'review_passed',
                'quantity' => (string) $locked->picked_quantity,
                'actor_id' => $actor->getKey(),
                'actor_type' => 'user',
                'idempotency_key' => null,
                'payload' => [
                    'status_before' => OutboundTaskStatus::PendingReview->value,
                    'status_after' => OutboundTaskStatus::Reviewed->value,
                    'picked_quantity' => (string) $locked->picked_quantity,
                    'planned_quantity' => (string) $locked->planned_quantity,
                ],
                'created_at' => now(),
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }

    public function resumePick(User $actor, OutboundTask $task): OutboundTask
    {
        $this->assertPermission($actor, 'outbound.picking.execute');
        WarehouseAccess::assert($actor, $task->warehouse_id);

        return DB::transaction(function () use ($actor, $task): OutboundTask {
            $locked = OutboundTask::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->claimed_by !== $actor->getKey()) {
                throw new AuthorizationException('只有领取任务的操作员可以恢复拣货');
            }

            if ($locked->status !== OutboundTaskStatus::PendingReview
                || ! Quantity::isPositive((string) $locked->short_quantity)) {
                throw new BusinessRuleException('当前任务没有可恢复的短拣');
            }

            if ($locked->stock_reservation_id === null) {
                throw new BusinessRuleException('任务缺少有效预占，无法恢复拣货');
            }

            $balance = StockBalance::query()
                ->where('warehouse_id', $locked->warehouse_id)
                ->where('location_id', $locked->location_id)
                ->where('item_id', $locked->item_id)
                ->where('lot_id', $locked->lot_id)
                ->lockForUpdate()
                ->first();
            $reservation = StockReservation::query()
                ->whereKey($locked->stock_reservation_id)
                ->lockForUpdate()
                ->first();

            if (! $reservation instanceof StockReservation
                || $reservation->status !== 'active'
                || $reservation->expires_at->lte(now())
                || $reservation->warehouse_id !== $locked->warehouse_id
                || $reservation->document_id !== $locked->document_id
                || $reservation->document_line_id !== $locked->document_line_id
                || $reservation->location_id !== $locked->location_id
                || $reservation->item_id !== $locked->item_id
                || $reservation->lot_id !== $locked->lot_id) {
                throw new BusinessRuleException('有效预占已失效，无法恢复拣货');
            }

            $planned = (string) $locked->planned_quantity;
            $onHand = $balance === null ? '0.000' : Quantity::normalize((string) $balance->quantity);
            $activeReservations = StockReservation::query()
                ->where('warehouse_id', $locked->warehouse_id)
                ->where('location_id', $locked->location_id)
                ->where('item_id', $locked->item_id)
                ->where('lot_id', $locked->lot_id)
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->get(['id', 'quantity']);
            $otherTotal = '0.000';

            foreach ($activeReservations as $activeReservation) {
                if ($activeReservation->getKey() !== $reservation->getKey()) {
                    $otherTotal = Quantity::add($otherTotal, (string) $activeReservation->quantity);
                }
            }

            if (Quantity::compare(Quantity::sub($onHand, $otherTotal), $planned) < 0) {
                throw new BusinessRuleException('当前可分配量不足，无法恢复剩余拣货');
            }

            $shortBefore = (string) $locked->short_quantity;
            $remainingAfter = Quantity::sub($planned, (string) $locked->picked_quantity);
            $statusAfter = Quantity::isPositive($remainingAfter)
                ? OutboundTaskStatus::PartiallyPicked
                : OutboundTaskStatus::InProgress;
            $reservation->update(['quantity' => $planned]);
            $locked->update([
                'short_quantity' => '0.000',
                'remaining_quantity' => $remainingAfter,
                'short_reason' => null,
                'status' => $statusAfter,
            ]);
            OutboundTaskEvent::query()->create([
                'outbound_task_id' => $locked->getKey(),
                'event_type' => 'pick_resumed',
                'quantity' => $shortBefore,
                'actor_id' => $actor->getKey(),
                'actor_type' => 'user',
                'idempotency_key' => null,
                'payload' => [
                    'short_quantity_before' => $shortBefore,
                    'remaining_after' => $remainingAfter,
                    'status_after' => $statusAfter->value,
                    'reservation_quantity_after' => $planned,
                ],
                'created_at' => now(),
            ]);
            $this->manual->resolveForTasks([$locked->getKey()], $actor, '恢复拣货');

            return $locked->refresh();
        }, attempts: 3);
    }

    public function cancel(User $actor, OutboundTask $task, ?string $reason = null): OutboundTask
    {
        $this->assertPermission($actor, 'outbound.picking.cancel');
        WarehouseAccess::assert($actor, $task->warehouse_id);

        return DB::transaction(function () use ($actor, $task, $reason): OutboundTask {
            $locked = OutboundTask::query()->whereKey($task->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === OutboundTaskStatus::Cancelled) {
                return $locked;
            }

            if ($locked->status === OutboundTaskStatus::Completed) {
                throw new BusinessRuleException('已完成任务不能取消');
            }

            $statusBefore = $locked->status;

            if (in_array($statusBefore, [OutboundTaskStatus::Pending, OutboundTaskStatus::Waved], true)) {
                $locked->load(['document', 'reservation']);
                $sourceInvalid = $this->sourceInvalidReason($locked) !== null;
                $stalePending = $statusBefore === OutboundTaskStatus::Pending && $locked->current_wave_id === null;

                if (! $stalePending && ! $sourceInvalid) {
                    throw new BusinessRuleException('任务尚未释放，请先取消波次');
                }
            }

            $remainingBefore = (string) $locked->remaining_quantity;
            $cancelledAfter = Quantity::add((string) $locked->cancelled_quantity, $remainingBefore);

            if ($locked->stock_reservation_id !== null) {
                $reservation = StockReservation::query()
                    ->whereKey($locked->stock_reservation_id)
                    ->lockForUpdate()
                    ->first();

                if ($reservation !== null && $reservation->status === 'active') {
                    $reservation->update([
                        'status' => 'released',
                        'resolved_at' => now(),
                    ]);
                }
            }

            $locked->update([
                'status' => OutboundTaskStatus::Cancelled,
                'cancelled_quantity' => $cancelledAfter,
                'remaining_quantity' => '0.000',
                'cancelled_by' => $actor->getKey(),
                'cancelled_at' => now(),
                'cancel_reason' => $reason,
                'current_wave_id' => null,
            ]);

            OutboundTaskEvent::query()->create([
                'outbound_task_id' => $locked->getKey(),
                'event_type' => 'cancelled',
                'quantity' => $remainingBefore,
                'actor_id' => $actor->getKey(),
                'actor_type' => 'user',
                'idempotency_key' => null,
                'payload' => [
                    'status_before' => $statusBefore->value,
                    'status_after' => OutboundTaskStatus::Cancelled->value,
                    'reason' => $reason,
                    'picked_quantity' => (string) $locked->picked_quantity,
                    'short_quantity' => (string) $locked->short_quantity,
                    'cancelled_quantity_after' => $cancelledAfter,
                ],
                'created_at' => now(),
            ]);
            $this->manual->resolveForTasks([$locked->getKey()], $actor, '任务已取消');

            return $locked->refresh();
        }, attempts: 3);
    }

    public function ship(
        User $actor,
        OutboundTask $task,
        ?AgentExecutionGrant $grant = null,
    ): OutboundTask {
        $this->assertPermission($actor, 'outbound.picking.ship', $grant);
        WarehouseAccess::assert($actor, $task->warehouse_id);
        $fresh = OutboundTask::query()->whereKey($task->getKey())->firstOrFail();

        if ($fresh->status === OutboundTaskStatus::Completed) {
            return $fresh;
        }

        if ($fresh->status === OutboundTaskStatus::Cancelled) {
            throw new BusinessRuleException('任务已取消，不能发货');
        }

        if (! in_array($fresh->status, [OutboundTaskStatus::Reviewed, OutboundTaskStatus::Exception], true)
            || $fresh->reviewed_at === null) {
            throw new BusinessRuleException('任务未完成复核，不能发货');
        }

        try {
            return $this->shipTransaction($actor, $fresh);
        } catch (OutboundShipNotReadyException $exception) {
            throw $exception;
        } catch (BusinessRuleException $exception) {
            $this->markShipFailure($fresh->getKey(), $actor, $exception);

            throw $exception;
        }
    }

    public function markShipFailure(
        int $taskId,
        ?User $actor,
        Throwable $exception,
        int $attempts = 1,
    ): void {
        DB::transaction(function () use ($taskId, $actor, $exception, $attempts): void {
            $task = OutboundTask::query()->whereKey($taskId)->lockForUpdate()->first();

            if (! $task instanceof OutboundTask
                || ! in_array($task->status, [OutboundTaskStatus::Reviewed, OutboundTaskStatus::Exception], true)
                || $task->reviewed_at === null) {
                return;
            }

            $statusBefore = $task->status;
            $task->update([
                'status' => OutboundTaskStatus::Exception,
                'exception_reason' => mb_substr($exception->getMessage(), 0, 500),
            ]);

            if ($statusBefore !== OutboundTaskStatus::Exception) {
                OutboundTaskEvent::query()->create([
                    'outbound_task_id' => $task->getKey(),
                    'event_type' => 'exception_marked',
                    'quantity' => null,
                    'actor_id' => $actor?->getKey(),
                    'actor_type' => $actor instanceof User ? 'user' : 'system',
                    'idempotency_key' => null,
                    'payload' => [
                        'status_before' => $statusBefore->value,
                        'status_after' => OutboundTaskStatus::Exception->value,
                        'error' => mb_substr($exception->getMessage(), 0, 500),
                    ],
                    'created_at' => now(),
                ]);
            }

            $this->manual->record(
                'ship_outbound_task',
                'ship:'.$task->getKey(),
                [
                    'task_id' => $task->getKey(),
                    'task_no' => $task->task_no,
                    'document_id' => $task->document_id,
                    'warehouse_id' => $task->warehouse_id,
                ],
                $exception,
                $task->getKey(),
                $task->warehouse_id,
                $actor?->getKey(),
                $attempts,
            );
        }, attempts: 3);
    }

    private function shipTransaction(User $actor, OutboundTask $fresh): OutboundTask
    {
        return DB::transaction(function () use ($actor, $fresh): OutboundTask {
            $document = Document::query()
                ->with(['lines'])
                ->whereKey($fresh->document_id)
                ->lockForUpdate()
                ->first();

            if (! $document instanceof Document) {
                throw new OutboundShipNotReadyException('来源出库单不存在，不能发货');
            }

            /** @var Collection<int, OutboundTask> $tasks */
            $tasks = OutboundTask::query()
                ->where('document_id', $document->getKey())
                ->where('status', '!=', OutboundTaskStatus::Cancelled->value)
                ->orderBy('id')
                ->lockForUpdate()
                ->get();
            $current = $tasks->firstWhere('id', $fresh->getKey());

            if (! $current instanceof OutboundTask) {
                throw new OutboundShipNotReadyException('任务已取消或失效，不能发货');
            }

            if ($current->status === OutboundTaskStatus::Completed) {
                return $current;
            }

            $dimensions = [];

            foreach ($tasks as $task) {
                $dimensions[$task->warehouse_id.'|'.$task->location_id.'|'.$task->item_id.'|'.$task->lot_id] = [
                    $task->warehouse_id,
                    $task->location_id,
                    $task->item_id,
                    $task->lot_id,
                ];
            }

            ksort($dimensions);

            foreach ($dimensions as $dimension) {
                [$warehouseId, $locationId, $itemId, $lotId] = $dimension;
                StockBalance::query()
                    ->where('warehouse_id', $warehouseId)
                    ->where('location_id', $locationId)
                    ->where('item_id', $itemId)
                    ->where('lot_id', $lotId)
                    ->lockForUpdate()
                    ->first();
            }

            $this->assertShipReady($document, $tasks);

            $this->documents->approve($actor, $document, true);

            foreach ($tasks as $task) {
                $statusBefore = $task->status;
                $task->update([
                    'status' => OutboundTaskStatus::Completed,
                    'shipped_by' => $actor->getKey(),
                    'shipped_at' => now(),
                    'remaining_quantity' => '0.000',
                    'exception_reason' => null,
                ]);
                OutboundTaskEvent::query()->create([
                    'outbound_task_id' => $task->getKey(),
                    'event_type' => 'shipped',
                    'quantity' => (string) $task->picked_quantity,
                    'actor_id' => $actor->getKey(),
                    'actor_type' => 'user',
                    'idempotency_key' => null,
                    'payload' => [
                        'status_before' => $statusBefore->value,
                        'status_after' => OutboundTaskStatus::Completed->value,
                        'document_id' => $document->getKey(),
                        'document_no' => $document->doc_no,
                        'reservation_id' => $task->stock_reservation_id,
                    ],
                    'created_at' => now(),
                ]);
            }

            $this->manual->resolveForTasks(
                array_values($tasks->map(static fn (OutboundTask $task): int => (int) $task->getKey())->all()),
                $actor,
                '发货成功重试',
            );

            return OutboundTask::query()->whereKey($fresh->getKey())->firstOrFail();
        }, attempts: 3);
    }

    private function assertReviewMatchesDocument(OutboundTask $task): void
    {
        if (! Quantity::isPositive((string) $task->picked_quantity)
            || Quantity::isPositive((string) $task->short_quantity)
            || Quantity::isPositive((string) $task->remaining_quantity)
            || Quantity::compare((string) $task->picked_quantity, (string) $task->planned_quantity) !== 0) {
            throw new BusinessRuleException('存在短拣或未完成拣货，实际拣货与出库明细不一致，不能复核通过');
        }

        $document = Document::query()->with(['lines'])->find($task->document_id);

        if (! $document instanceof Document
            || $document->doc_type->value !== 'outbound'
            || $document->status->value !== 'draft'
            || $document->warehouse_id !== $task->warehouse_id) {
            throw new BusinessRuleException('来源出库单状态不可复核');
        }

        $line = $document->lines->firstWhere('id', $task->document_line_id);

        if (! $line instanceof DocumentLine
            || $line->quantity === null
            || Quantity::compare((string) $line->quantity, (string) $task->picked_quantity) !== 0
            || $line->item_id !== $task->item_id
            || $line->lot_id !== $task->lot_id
            || $line->location_id !== $task->location_id) {
            throw new BusinessRuleException('实际拣货数量与出库单明细不一致，不能复核通过');
        }
    }

    /**
     * @param  Collection<int, OutboundTask>  $tasks
     */
    private function assertShipReady(Document $document, $tasks): void
    {
        foreach ($document->lines as $line) {
            $lineTask = $tasks->firstWhere('document_line_id', $line->getKey());

            if (! $lineTask instanceof OutboundTask) {
                throw new OutboundShipNotReadyException('出库单明细缺少已复核的拣货任务，不能发货');
            }

            if (! in_array($lineTask->status, [OutboundTaskStatus::Reviewed, OutboundTaskStatus::Exception], true)
                || $lineTask->reviewed_at === null) {
                throw new OutboundShipNotReadyException('出库单存在未完成复核的任务，不能发货');
            }

            if (Quantity::isPositive((string) $lineTask->short_quantity)
                || Quantity::isPositive((string) $lineTask->remaining_quantity)
                || Quantity::compare((string) $lineTask->planned_quantity, (string) $lineTask->picked_quantity) !== 0
                || Quantity::compare((string) $line->quantity, (string) $lineTask->picked_quantity) !== 0
                || $line->item_id !== $lineTask->item_id
                || $line->lot_id !== $lineTask->lot_id
                || $line->location_id !== $lineTask->location_id) {
                throw new OutboundShipNotReadyException('实际拣货与出库明细不一致，不能发货');
            }
        }

        foreach ($tasks as $task) {
            if (! in_array($task->status, [OutboundTaskStatus::Reviewed, OutboundTaskStatus::Exception], true)
                || $task->reviewed_at === null) {
                throw new OutboundShipNotReadyException('出库单存在未完成复核的任务，不能发货');
            }

            $line = $document->lines->firstWhere('id', $task->document_line_id);

            if (! $line instanceof DocumentLine) {
                throw new OutboundShipNotReadyException('任务来源明细已变化，不能发货');
            }

            if ($task->stock_reservation_id === null) {
                throw new OutboundShipNotReadyException('任务缺少有效预占，不能发货');
            }

            $reservation = StockReservation::query()
                ->whereKey($task->stock_reservation_id)
                ->lockForUpdate()
                ->first();

            if (! $reservation instanceof StockReservation
                || $reservation->status !== 'active'
                || $reservation->expires_at->lte(now())
                || $reservation->warehouse_id !== $task->warehouse_id
                || $reservation->document_id !== $task->document_id
                || $reservation->document_line_id !== $task->document_line_id
                || $reservation->location_id !== $task->location_id
                || $reservation->item_id !== $task->item_id
                || $reservation->lot_id !== $task->lot_id
                || Quantity::compare((string) $reservation->quantity, (string) $task->picked_quantity) < 0) {
                throw new OutboundShipNotReadyException('任务 '.$task->task_no.' 的有效预占已失效，不能发货');
            }
        }
    }

    private function sourceInvalidReason(OutboundTask $task): ?string
    {
        $document = $task->document;

        if (! $document instanceof Document
            || $document->doc_type->value !== 'outbound'
            || $document->status->value !== 'draft'
            || $document->warehouse_id !== $task->warehouse_id) {
            return '来源单据非草稿出库单';
        }

        $reservation = $task->reservation;

        if (! $reservation instanceof StockReservation
            || $reservation->status !== 'active'
            || $reservation->expires_at->lte(now())
            || $reservation->warehouse_id !== $task->warehouse_id
            || $reservation->document_id !== $task->document_id
            || $reservation->document_line_id !== $task->document_line_id
            || $reservation->location_id !== $task->location_id
            || $reservation->item_id !== $task->item_id
            || $reservation->lot_id !== $task->lot_id
            || Quantity::compare((string) $reservation->quantity, (string) $task->planned_quantity) < 0) {
            return '有效预占已失效';
        }

        return null;
    }

    private function assertPermission(User $actor, string $permission, ?AgentExecutionGrant $grant = null): void
    {
        if (! $actor->hasPermission($permission) && ! ($grant !== null && $grant->permits($actor, $permission))) {
            throw new AuthorizationException('没有权限执行该操作');
        }
    }
}
