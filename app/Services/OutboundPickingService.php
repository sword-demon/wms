<?php

namespace App\Services;

use App\Enums\OutboundWaveDecisionType;
use App\Enums\OutboundWaveStatus;
use App\Enums\PickingStrategy;
use App\Exceptions\BusinessRuleException;
use App\Models\OutboundTask;
use App\Models\OutboundWave;
use App\Models\OutboundWaveDecision;
use App\Models\OutboundWaveTask;
use App\Models\User;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * 按单/汇总拣货清单、稳定路径建议与人工覆盖。
 *
 * 路径仅基于现有库区编码与库位编码的字典序，不接入距离/通行数据，也不承诺物理最短路径。
 */
class OutboundPickingService
{
    /**
     * @return array<string, mixed>
     */
    public function plan(OutboundWave $wave, ?string $strategy = null): array
    {
        $resolved = $this->resolveStrategy($wave, $strategy);

        if ($wave->status === OutboundWaveStatus::Released
            && is_array($wave->release_snapshot)
            && $resolved === $wave->picking_strategy) {
            return $wave->release_snapshot;
        }

        return $this->generatePlan($wave, $resolved, true);
    }

    /**
     * 记录拣货顺序或批次顺序的人工覆盖；原建议由系统重新计算，避免客户端伪造。
     *
     * @param  array<int, mixed>  $selected
     */
    public function override(
        User $actor,
        OutboundWave $wave,
        string $type,
        array $selected,
        string $reason,
    ): OutboundWaveDecision {
        $this->assertPermission($actor, 'outbound.wave.override');
        WarehouseAccess::assert($actor, $wave->warehouse_id);
        $decisionType = OutboundWaveDecisionType::tryFrom($type);

        if ($decisionType === null) {
            throw new BusinessRuleException('人工覆盖类型无效');
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw new BusinessRuleException('必须填写人工覆盖原因');
        }

        return DB::transaction(function () use ($actor, $wave, $decisionType, $selected, $reason): OutboundWaveDecision {
            $locked = OutboundWave::query()->whereKey($wave->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === OutboundWaveStatus::Cancelled) {
                throw new BusinessRuleException('已取消的波次不能人工覆盖');
            }

            $base = $this->generatePlan($locked, $locked->picking_strategy, false);
            $selectedIds = $this->normalizeIntList($selected);

            if ($decisionType === OutboundWaveDecisionType::PickingOrder) {
                $taskIds = $this->waveTaskIds($locked);
                $this->assertSameSet($selectedIds, $taskIds, '拣货顺序必须覆盖当前波次的全部任务');
                $recommended = ['task_ids' => $this->orderedTaskIds($base)];
                $payload = ['task_ids' => $selectedIds];
            } else {
                $lotIds = OutboundTask::query()
                    ->whereIn('id', $this->waveTaskIds($locked))
                    ->distinct()
                    ->pluck('lot_id')
                    ->map(static fn (mixed $id): int => (int) $id)
                    ->sort()
                    ->values()
                    ->all();
                $this->assertSameSet($selectedIds, array_values($lotIds), '批次顺序必须覆盖当前波次的全部批次');
                $recommended = ['lot_ids' => $this->orderedLotIds($base)];
                $payload = ['lot_ids' => $selectedIds];
            }

            $decision = OutboundWaveDecision::query()->create([
                'outbound_wave_id' => $locked->getKey(),
                'actor_id' => $actor->getKey(),
                'decision_type' => $decisionType,
                'recommended' => $recommended,
                'selected' => $payload,
                'override_reason' => $reason,
                'created_at' => now(),
            ]);

            if ($locked->status === OutboundWaveStatus::Released) {
                $locked->update([
                    'release_snapshot' => $this->generatePlan($locked, $locked->picking_strategy, true),
                ]);
            }

            return $decision;
        }, attempts: 3);
    }

    /**
     * @return array<string, mixed>
     */
    private function generatePlan(OutboundWave $wave, PickingStrategy $strategy, bool $applyOverrides): array
    {
        $links = OutboundWaveTask::query()
            ->where('outbound_wave_id', $wave->getKey())
            ->with([
                'task.document',
                'task.item',
                'task.lot',
                'task.location.zone',
            ])
            ->orderBy('id')
            ->get();
        $entries = [];

        foreach ($links as $link) {
            if (! $link->task instanceof OutboundTask) {
                continue;
            }

            $entries[] = ['link' => $link, 'task' => $link->task];
        }

        $latestByType = [];
        $appliedDecisions = [];

        if ($applyOverrides) {
            $decisions = OutboundWaveDecision::query()
                ->where('outbound_wave_id', $wave->getKey())
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->get();

            foreach ($decisions as $decision) {
                $type = $decision->decision_type->value;

                if (! isset($latestByType[$type])) {
                    $latestByType[$type] = $decision;
                    $appliedDecisions[] = $decision;
                }
            }
        }

        $pickingOrder = $this->decisionIds(
            $latestByType[OutboundWaveDecisionType::PickingOrder->value] ?? null,
            'task_ids',
        );
        $batchOrder = $this->decisionIds(
            $latestByType[OutboundWaveDecisionType::Batch->value] ?? null,
            'lot_ids',
        );
        $pickingRank = [];

        foreach ($pickingOrder as $index => $taskId) {
            $pickingRank[$taskId] = $index + 1;
        }

        $batchRank = [];

        foreach ($batchOrder as $index => $lotId) {
            $batchRank[$lotId] = $index + 1;
        }

        $pathKey = function (array $entry) use ($batchRank): array {
            /** @var OutboundTask $task */
            $task = $entry['task'];
            $zoneCode = $task->location->zone->code ?? '';
            $locationCode = $task->location->code;

            if ($batchRank !== []) {
                return [
                    $batchRank[$task->lot_id] ?? PHP_INT_MAX,
                    $zoneCode,
                    $locationCode,
                    $task->lot_id,
                    $task->item_id,
                    $task->document_id,
                    $task->id,
                ];
            }

            return [
                $zoneCode,
                $locationCode,
                $task->lot_id,
                $task->item_id,
                $task->document_id,
                $task->id,
            ];
        };
        $sortEntries = function (array $entries) use ($pathKey, $pickingRank): array {
            usort($entries, function (array $left, array $right) use ($pathKey, $pickingRank): int {
                if ($pickingRank !== []) {
                    $rankLeft = $pickingRank[$left['task']->id] ?? PHP_INT_MAX;
                    $rankRight = $pickingRank[$right['task']->id] ?? PHP_INT_MAX;

                    if ($rankLeft !== $rankRight) {
                        return $rankLeft <=> $rankRight;
                    }
                }

                return $pathKey($left) <=> $pathKey($right);
            });

            return $entries;
        };
        $maxLines = $this->maxPerPickList($wave);
        $pickLists = [];
        $pathSteps = [];
        $listSequence = 0;
        $stepSequence = 0;

        if ($strategy === PickingStrategy::ByOrder) {
            $groups = [];

            foreach ($entries as $entry) {
                $groups[$entry['task']->document_id][] = $entry;
            }

            $preparedGroups = [];

            foreach ($groups as $documentId => $groupEntries) {
                $sorted = $sortEntries($groupEntries);
                $preparedGroups[] = ['document_id' => (int) $documentId, 'entries' => $sorted];
            }

            usort($preparedGroups, function (array $left, array $right) use ($pickingRank, $pathKey): int {
                if ($pickingRank !== []) {
                    $leftRanks = array_map(
                        static fn (array $entry): int => $pickingRank[$entry['task']->id] ?? PHP_INT_MAX,
                        $left['entries'],
                    );
                    $rightRanks = array_map(
                        static fn (array $entry): int => $pickingRank[$entry['task']->id] ?? PHP_INT_MAX,
                        $right['entries'],
                    );
                    $minLeft = $leftRanks === [] ? PHP_INT_MAX : min($leftRanks);
                    $minRight = $rightRanks === [] ? PHP_INT_MAX : min($rightRanks);

                    if ($minLeft !== $minRight) {
                        return $minLeft <=> $minRight;
                    }
                }

                $keyLeft = $pathKey($left['entries'][0]);
                $keyRight = $pathKey($right['entries'][0]);

                return ($keyLeft <=> $keyRight) ?: ($left['document_id'] <=> $right['document_id']);
            });

            foreach ($preparedGroups as $group) {
                $chunks = $maxLines === null ? [$group['entries']] : array_chunk($group['entries'], max(1, $maxLines));

                foreach ($chunks as $chunk) {
                    $listSequence++;
                    $lines = [];
                    $total = '0.000';

                    foreach ($chunk as $index => $entry) {
                        /** @var OutboundTask $task */
                        $task = $entry['task'];
                        $lineQuantity = Quantity::normalize((string) $entry['link']->planned_quantity);
                        $total = Quantity::add($total, $lineQuantity);
                        $stepSequence++;
                        $step = [
                            'sequence' => $stepSequence,
                            'pick_list_sequence' => $listSequence,
                            'task_id' => $task->getKey(),
                            'task_no' => $task->task_no,
                            'task_ids' => [$task->getKey()],
                            'document_id' => $task->document_id,
                            'document_no' => $task->document?->doc_no,
                            'item_id' => $task->item_id,
                            'item_sku' => $task->item?->sku,
                            'lot_id' => $task->lot_id,
                            'lot_no' => $task->lot?->lot_no,
                            'location_id' => $task->location_id,
                            'location_code' => $task->location?->code,
                            'zone_code' => $task->location?->zone?->code,
                            'quantity' => $lineQuantity,
                        ];
                        $lines[] = [
                            'sequence' => $index + 1,
                            'task_id' => $task->getKey(),
                            'task_no' => $task->task_no,
                            'document_id' => $task->document_id,
                            'document_no' => $task->document?->doc_no,
                            'item_id' => $task->item_id,
                            'item_sku' => $task->item?->sku,
                            'item_name' => $task->item?->name,
                            'lot_id' => $task->lot_id,
                            'lot_no' => $task->lot?->lot_no,
                            'location_id' => $task->location_id,
                            'location_code' => $task->location?->code,
                            'zone_code' => $task->location?->zone?->code,
                            'quantity' => $lineQuantity,
                            'priority' => $entry['link']->priority,
                        ];
                        $pathSteps[] = $step;
                    }

                    $firstTask = $chunk[0]['task'];
                    $pickLists[] = [
                        'sequence' => $listSequence,
                        'kind' => 'order',
                        'document_id' => $group['document_id'],
                        'document_no' => $firstTask->document?->doc_no,
                        'line_count' => count($lines),
                        'total_quantity' => $total,
                        'lines' => $lines,
                    ];
                }
            }
        } else {
            $grouped = [];

            foreach ($entries as $entry) {
                /** @var OutboundTask $task */
                $task = $entry['task'];
                $key = $task->location_id.'|'.$task->item_id.'|'.$task->lot_id;
                $grouped[$key][] = $entry;
            }

            $aggregateLines = [];

            foreach ($grouped as $key => $groupEntries) {
                usort($groupEntries, static fn (array $left, array $right): int => $left['task']->id <=> $right['task']->id);
                /** @var OutboundTask $first */
                $first = $groupEntries[0]['task'];
                $quantity = '0.000';
                $taskIds = [];
                $taskNos = [];
                $documentIds = [];
                $documentNos = [];
                $minRank = PHP_INT_MAX;
                $maxPriority = 0;

                foreach ($groupEntries as $entry) {
                    /** @var OutboundTask $entryTask */
                    $entryTask = $entry['task'];
                    $quantity = Quantity::add($quantity, Quantity::normalize((string) $entry['link']->planned_quantity));
                    $taskIds[] = $entryTask->getKey();
                    $taskNos[] = $entryTask->task_no;
                    $documentIds[$entryTask->document_id] = $entryTask->document_id;
                    $documentNos[$entryTask->document_id] = $entryTask->document?->doc_no;
                    $minRank = min($minRank, $pickingRank[$entryTask->getKey()] ?? PHP_INT_MAX);
                    $maxPriority = max($maxPriority, (int) $entry['link']->priority);
                }

                $aggregateLines[] = [
                    'group_key' => (string) $key,
                    'path_key' => $pathKey($groupEntries[0]),
                    'min_rank' => $minRank,
                    'task_ids' => $taskIds,
                    'task_nos' => $taskNos,
                    'document_ids' => array_values($documentIds),
                    'document_nos' => array_values($documentNos),
                    'item_id' => $first->item_id,
                    'item_sku' => $first->item?->sku,
                    'item_name' => $first->item?->name,
                    'lot_id' => $first->lot_id,
                    'lot_no' => $first->lot?->lot_no,
                    'location_id' => $first->location_id,
                    'location_code' => $first->location?->code,
                    'zone_code' => $first->location?->zone?->code,
                    'quantity' => $quantity,
                    'priority' => $maxPriority,
                ];
            }

            usort($aggregateLines, function (array $left, array $right) use ($pickingRank): int {
                if ($pickingRank !== []) {
                    if ($left['min_rank'] !== $right['min_rank']) {
                        return $left['min_rank'] <=> $right['min_rank'];
                    }
                }

                return $left['path_key'] <=> $right['path_key'];
            });

            $chunks = $aggregateLines === []
                ? []
                : ($maxLines === null ? [$aggregateLines] : array_chunk($aggregateLines, max(1, $maxLines)));

            foreach ($chunks as $chunk) {
                $listSequence++;
                $lines = [];
                $total = '0.000';

                foreach ($chunk as $index => $line) {
                    $total = Quantity::add($total, $line['quantity']);
                    $stepSequence++;
                    $step = [
                        'sequence' => $stepSequence,
                        'pick_list_sequence' => $listSequence,
                        'task_id' => $line['task_ids'][0],
                        'task_no' => $line['task_nos'][0],
                        'task_ids' => $line['task_ids'],
                        'document_id' => $line['document_ids'][0],
                        'document_no' => $line['document_nos'][0],
                        'item_id' => $line['item_id'],
                        'item_sku' => $line['item_sku'],
                        'lot_id' => $line['lot_id'],
                        'lot_no' => $line['lot_no'],
                        'location_id' => $line['location_id'],
                        'location_code' => $line['location_code'],
                        'zone_code' => $line['zone_code'],
                        'quantity' => $line['quantity'],
                    ];
                    $lines[] = [
                        'sequence' => $index + 1,
                        'task_ids' => $line['task_ids'],
                        'task_nos' => $line['task_nos'],
                        'document_ids' => $line['document_ids'],
                        'document_nos' => $line['document_nos'],
                        'item_id' => $line['item_id'],
                        'item_sku' => $line['item_sku'],
                        'item_name' => $line['item_name'],
                        'lot_id' => $line['lot_id'],
                        'lot_no' => $line['lot_no'],
                        'location_id' => $line['location_id'],
                        'location_code' => $line['location_code'],
                        'zone_code' => $line['zone_code'],
                        'quantity' => $line['quantity'],
                        'priority' => $line['priority'],
                    ];
                    $pathSteps[] = $step;
                }

                $pickLists[] = [
                    'sequence' => $listSequence,
                    'kind' => 'aggregate',
                    'document_id' => null,
                    'document_no' => null,
                    'line_count' => count($lines),
                    'total_quantity' => $total,
                    'lines' => $lines,
                ];
            }
        }

        $overrode = $pickingOrder !== [] || $batchOrder !== [];

        return [
            'strategy' => $strategy->value,
            'strategy_label' => $strategy->label(),
            'applicability' => $strategy->applicability(),
            'split_boundary' => $strategy->splitBoundary(),
            'path_strategy' => 'zone_code_then_location_code',
            'path_explanation' => '按现有库区编码、库位编码生成稳定建议排序；未接入真实距离或通行数据，不代表物理最短路径。'
                .($overrode ? ' 已应用人工覆盖。' : ''),
            'max_lines_per_pick_list' => $maxLines,
            'pick_lists' => $pickLists,
            'path_suggestion' => $pathSteps,
            'overrides' => array_map(static fn (OutboundWaveDecision $decision): array => [
                'id' => $decision->getKey(),
                'type' => $decision->decision_type->value,
                'actor_id' => $decision->actor_id,
                'recommended' => $decision->recommended,
                'selected' => $decision->selected,
                'override_reason' => $decision->override_reason,
                'created_at' => $decision->created_at->toIso8601String(),
            ], $appliedDecisions),
        ];
    }

    private function resolveStrategy(OutboundWave $wave, ?string $strategy): PickingStrategy
    {
        $requested = $strategy === null ? $wave->picking_strategy : PickingStrategy::tryFrom($strategy);

        if (! $requested instanceof PickingStrategy) {
            throw new BusinessRuleException('拣货策略无效');
        }

        $wave->loadMissing('ruleVersion');
        $allowed = $wave->ruleVersion->rules['allowed_strategies'] ?? [];
        $allowedValues = is_array($allowed)
            ? array_values(array_map(static fn (mixed $value): string => (string) $value, $allowed))
            : [];

        if (! in_array($requested->value, $allowedValues, true)) {
            throw new BusinessRuleException('拣货策略不在当前波次规则允许范围内');
        }

        return $requested;
    }

    private function maxPerPickList(OutboundWave $wave): ?int
    {
        $wave->loadMissing('ruleVersion');
        $value = $wave->ruleVersion->rules['max_lines_per_pick_list'] ?? null;

        return is_int($value) && $value > 0 ? $value : null;
    }

    /**
     * @return list<int>
     */
    private function waveTaskIds(OutboundWave $wave): array
    {
        return array_values(OutboundWaveTask::query()
            ->where('outbound_wave_id', $wave->getKey())
            ->orderBy('outbound_task_id')
            ->pluck('outbound_task_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * @return list<int>
     */
    private function decisionIds(?OutboundWaveDecision $decision, string $key): array
    {
        if (! $decision instanceof OutboundWaveDecision) {
            return [];
        }

        $selected = $decision->selected[$key] ?? [];

        if (! is_array($selected)) {
            return [];
        }

        return array_values(array_map(static fn (mixed $id): int => (int) $id, $selected));
    }

    /**
     * @param  array<int, mixed>  $selected
     * @return list<int>
     */
    private function normalizeIntList(array $selected): array
    {
        if ($selected === []) {
            throw new BusinessRuleException('人工覆盖选择不能为空');
        }

        $ids = [];

        foreach ($selected as $value) {
            if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
                throw new BusinessRuleException('人工覆盖选择必须是整数数组');
            }

            $ids[] = (int) $value;
        }

        return $ids;
    }

    /**
     * @param  list<int>  $selected
     * @param  list<int>  $expected
     */
    private function assertSameSet(array $selected, array $expected, string $message): void
    {
        $selectedSorted = $selected;
        $expectedSorted = $expected;
        sort($selectedSorted);
        sort($expectedSorted);

        if ($selectedSorted !== $expectedSorted) {
            throw new BusinessRuleException($message);
        }
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<int>
     */
    private function orderedTaskIds(array $plan): array
    {
        $ids = [];
        $steps = $plan['path_suggestion'] ?? [];

        if (! is_array($steps)) {
            return $ids;
        }

        foreach ($steps as $step) {
            if (! is_array($step)) {
                continue;
            }

            $taskIds = $step['task_ids'] ?? [];

            if (! is_array($taskIds)) {
                continue;
            }

            foreach ($taskIds as $taskId) {
                $ids[] = (int) $taskId;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<int>
     */
    private function orderedLotIds(array $plan): array
    {
        $ids = [];
        $steps = $plan['path_suggestion'] ?? [];

        if (! is_array($steps)) {
            return $ids;
        }

        foreach ($steps as $step) {
            if (! is_array($step) || ! isset($step['lot_id'])) {
                continue;
            }

            $lotId = (int) $step['lot_id'];

            if (! in_array($lotId, $ids, true)) {
                $ids[] = $lotId;
            }
        }

        return $ids;
    }

    private function assertPermission(User $actor, string $permission): void
    {
        if (! $actor->hasPermission($permission)) {
            throw new AuthorizationException('没有权限执行该操作');
        }
    }
}
