<?php

namespace Tests\Feature\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\OutboundTask;
use App\Models\OutboundWaveTask;
use App\Models\Partner;
use App\Models\StockBalance;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OutboundTaskService;
use App\Services\OutboundWaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class OutboundWaveServiceTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_preview_applies_filters_window_and_limits_and_create_is_idempotent(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $partner = Partner::factory()->create();
        $otherPartner = Partner::factory()->create();
        $actor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $rule = $this->publishOutboundWaveRule([
            'filters' => [
                'biz_types' => ['sales_outbound'],
                'partner_ids' => [$partner->id],
                'priority_min' => 1,
            ],
            'window_hours' => 24,
            'max_tasks' => 2,
        ], $actor);
        $high = $this->makeTask($warehouse, $location, $item, $lot, $actor, '1.000', 3, [
            'partner_id' => $partner->id,
        ]);
        $low = $this->makeTask($warehouse, $location, $item, $lot, $actor, '2.000', 2, [
            'partner_id' => $partner->id,
        ]);
        $overLimit = $this->makeTask($warehouse, $location, $item, $lot, $actor, '3.000', 1, [
            'partner_id' => $partner->id,
        ]);
        $wrongPartner = $this->makeTask($warehouse, $location, $item, $lot, $actor, '1.000', 5, [
            'partner_id' => $otherPartner->id,
        ]);
        $wrongBizType = $this->makeTask($warehouse, $location, $item, $lot, $actor, '1.000', 5, [
            'partner_id' => $partner->id,
            'biz_type' => 'return_outbound',
        ]);
        $lowPriority = $this->makeTask($warehouse, $location, $item, $lot, $actor, '1.000', 0, [
            'partner_id' => $partner->id,
        ]);
        $old = $this->makeTask($warehouse, $location, $item, $lot, $actor, '1.000', 5, [
            'partner_id' => $partner->id,
        ]);
        $old->forceFill(['created_at' => now()->subDays(3)])->save();
        $service = app(OutboundWaveService::class);

        $preview = $service->preview($actor, $warehouse->id);
        $selectedIds = $preview['selected']->map(static fn (OutboundTask $task): int => (int) $task->getKey())->all();
        $reasons = [];

        foreach ($preview['excluded'] as $excluded) {
            $reasons[$excluded['task']->getKey()] = $excluded['reason'];
        }

        $this->assertSame([$high->id, $low->id], $selectedIds);
        $this->assertSame('往来单位不在规则范围内', $reasons[$wrongPartner->id]);
        $this->assertSame('业务类型不在规则范围内', $reasons[$wrongBizType->id]);
        $this->assertSame('优先级低于规则要求', $reasons[$lowPriority->id]);
        $this->assertSame('超出规则时间窗口', $reasons[$old->id]);
        $this->assertSame('超出波次任务数量上限', $reasons[$overLimit->id]);

        $wave = $service->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'wave-1',
        ]);
        $this->assertSame('planned', $wave->status->value);
        $this->assertSame(2, $wave->task_count);
        $this->assertSame('3.000', $wave->planned_quantity);
        $this->assertSame($rule->id, $wave->rule_version_id);
        $this->assertSame($warehouse->id, $wave->warehouse_id);
        $this->assertSame('by_order', $wave->picking_strategy->value);
        $linkTaskIds = OutboundWaveTask::query()
            ->where('outbound_wave_id', $wave->id)
            ->orderBy('outbound_task_id')
            ->pluck('outbound_task_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->all();
        $this->assertSame([$high->id, $low->id], $linkTaskIds);
        $this->assertSame('waved', $high->fresh()->status->value);
        $this->assertSame($wave->id, $high->fresh()->current_wave_id);
        $this->assertSame('waved', $low->fresh()->status->value);
        $this->assertSame('pending', $overLimit->fresh()->status->value);

        $replayed = $service->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'wave-1',
        ]);
        $this->assertSame($wave->id, $replayed->id);
        $this->assertDatabaseCount('outbound_waves', 1);
        $this->assertDatabaseCount('outbound_wave_tasks', 2);

        try {
            $service->create($actor, [
                'warehouse_id' => $warehouse->id,
                'picking_strategy' => 'by_order',
                'idempotency_key' => 'wave-1',
                'remark' => '不同备注',
            ]);
            $this->fail('相同幂等键但不同备注应当被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('幂等键已用于不同的波次创建请求', $exception->getMessage());
        }

        try {
            $service->create($actor, [
                'warehouse_id' => $warehouse->id,
                'picking_strategy' => 'aggregate',
                'idempotency_key' => 'wave-1',
            ]);
            $this->fail('相同幂等键用于不同波次请求应当被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('幂等键已用于不同的波次创建请求', $exception->getMessage());
        }

        $secondWave = $service->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'wave-2',
        ]);
        $this->assertSame(1, $secondWave->task_count);
        $this->assertSame($overLimit->id, OutboundWaveTask::query()
            ->where('outbound_wave_id', $secondWave->id)
            ->value('outbound_task_id'));
        $this->assertSame('waved', $overLimit->fresh()->status->value);
        $this->assertDatabaseCount('outbound_wave_tasks', 3);
        $this->assertSame(
            $high->id,
            OutboundWaveTask::query()
                ->where('outbound_task_id', $high->id)
                ->where('outbound_wave_id', $wave->id)
                ->value('outbound_task_id'),
        );
    }

    public function test_wave_creation_explains_excluded_candidates_and_rejects_invalid_strategy(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([
            'filters' => ['biz_types' => ['sales_outbound']],
            'allowed_strategies' => ['by_order'],
            'default_strategy' => 'by_order',
        ], $actor);
        $task = $this->makeTask($warehouse, $location, $item, $lot, $actor, '5.000', 0, [
            'biz_type' => 'return_outbound',
        ]);
        $service = app(OutboundWaveService::class);

        $preview = $service->preview($actor, $warehouse->id);
        $this->assertCount(0, $preview['selected']);
        $this->assertSame('业务类型不在规则范围内', $preview['excluded'][0]['reason']);

        try {
            $service->create($actor, [
                'warehouse_id' => $warehouse->id,
                'picking_strategy' => 'by_order',
                'idempotency_key' => 'no-candidate',
            ]);
            $this->fail('没有候选任务时不应创建空波次');
        } catch (BusinessRuleException $exception) {
            $this->assertSame('没有符合条件的待执行出库任务', $exception->getMessage());
            $this->assertSame('业务类型不在规则范围内', $exception->errors()['candidates'][0]['reason'] ?? null);
        }

        $validTask = $this->makeTask($warehouse, $location, $item, $lot, $actor, '5.000');

        try {
            $service->create($actor, [
                'warehouse_id' => $warehouse->id,
                'picking_strategy' => 'aggregate',
                'idempotency_key' => 'disallowed-strategy',
            ]);
            $this->fail('规则未允许的拣货策略应当被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('拣货策略不在当前波次规则允许范围内', $exception->getMessage());
        }

        $this->assertDatabaseCount('outbound_waves', 0);
        $this->assertSame('pending', $task->fresh()->status->value);
        $this->assertSame('pending', $validTask->fresh()->status->value);
    }

    public function test_preview_reports_expired_reservation_and_cancel_marks_stale_task_cancelled(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $actor);
        $taskService = app(OutboundTaskService::class);
        $first = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '5.000', $actor);
        $firstTask = $taskService->createFromDocumentLine($actor, $first['line']->id);
        $second = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '4.000', $actor);
        $secondTask = $taskService->createFromDocumentLine($actor, $second['line']->id);
        $first['reservation']->update(['expires_at' => now()->subMinute()]);
        $service = app(OutboundWaveService::class);

        $preview = $service->preview($actor, $warehouse->id);
        $this->assertSame([$secondTask->id], $preview['selected']->map(static fn (OutboundTask $task): int => (int) $task->getKey())->all());
        $reasons = [];

        foreach ($preview['excluded'] as $excluded) {
            $reasons[$excluded['task']->getKey()] = $excluded['reason'];
        }

        $this->assertSame('有效预占已失效', $reasons[$firstTask->id] ?? null);

        $wave = $service->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'stale-reservation-wave',
        ]);
        $this->assertSame(1, $wave->task_count);
        $this->assertSame($secondTask->id, OutboundWaveTask::query()
            ->where('outbound_wave_id', $wave->id)
            ->value('outbound_task_id'));

        $second['reservation']->update(['expires_at' => now()->subMinute()]);
        $service->cancel($actor, $wave, '取消失效任务');

        $this->assertSame('cancelled', $secondTask->fresh()->status->value);
        $this->assertNull($secondTask->fresh()->current_wave_id);
        $this->assertSame('4.000', $secondTask->fresh()->cancelled_quantity);
        $this->assertSame('0.000', $secondTask->fresh()->remaining_quantity);
        $this->assertSame($actor->id, $secondTask->fresh()->cancelled_by);
        $this->assertSame('取消失效任务', $secondTask->fresh()->cancel_reason);
        $this->assertSame('released', $second['reservation']->fresh()->status);
        $this->assertSame('pending', $firstTask->fresh()->status->value);
    }

    public function test_cancel_returns_tasks_to_pending_and_allows_replanning_without_overlapping_active_waves(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $actor);
        $firstTask = $this->makeTask($warehouse, $location, $item, $lot, $actor, '5.000');
        $secondTask = $this->makeTask($warehouse, $location, $item, $lot, $actor, '2.000');
        $service = app(OutboundWaveService::class);
        $wave = $service->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'aggregate',
            'idempotency_key' => 'cancel-wave',
        ]);

        $cancelled = $service->cancel($actor, $wave, '现场改期');
        $replayedCancel = $service->cancel($actor, $wave, '现场改期');

        $this->assertSame('cancelled', $cancelled->status->value);
        $this->assertSame('现场改期', $cancelled->cancel_reason);
        $this->assertSame($cancelled->id, $replayedCancel->id);
        $this->assertSame('pending', $firstTask->fresh()->status->value);
        $this->assertNull($firstTask->fresh()->current_wave_id);
        $this->assertSame('pending', $secondTask->fresh()->status->value);
        $this->assertDatabaseCount('outbound_wave_tasks', 2);

        $nextWave = $service->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'aggregate',
            'idempotency_key' => 'next-wave',
        ]);
        $this->assertNotSame($wave->id, $nextWave->id);
        $this->assertSame(2, $nextWave->task_count);
        $this->assertSame('waved', $firstTask->fresh()->status->value);
        $this->assertSame($nextWave->id, $firstTask->fresh()->current_wave_id);
        $this->assertSame($nextWave->id, $secondTask->fresh()->current_wave_id);
        $this->assertDatabaseCount('outbound_wave_tasks', 4);
        $this->assertDatabaseCount('outbound_waves', 2);
    }

    public function test_release_validates_all_tasks_and_snapshots_plan_idempotently(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $actor);
        $firstTask = $this->makeTask($warehouse, $location, $item, $lot, $actor, '5.000');
        $secondTask = $this->makeTask($warehouse, $location, $item, $lot, $actor, '4.000');
        $service = app(OutboundWaveService::class);
        $wave = $service->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'release-wave',
        ]);

        $released = $service->release($actor, $wave);

        $this->assertSame('released', $released->status->value);
        $this->assertSame($actor->id, $released->released_by);
        $this->assertNotNull($released->released_at);
        $this->assertIsArray($released->release_snapshot);
        $this->assertSame('by_order', $released->release_snapshot['strategy'] ?? null);
        $this->assertArrayHasKey('pick_lists', $released->release_snapshot ?? []);
        $this->assertArrayHasKey('path_suggestion', $released->release_snapshot ?? []);
        $this->assertSame('released', $firstTask->fresh()->status->value);
        $this->assertSame('released', $secondTask->fresh()->status->value);
        $snapshot = $released->release_snapshot;
        $releasedAt = $released->released_at?->toIso8601String();
        $this->travel(1)->hours();
        $replayed = $service->release($actor, $released);

        $this->assertSame('released', $replayed->status->value);
        $this->assertSame($snapshot, $replayed->release_snapshot);
        $this->assertSame($releasedAt, $replayed->released_at?->toIso8601String());
        $this->assertSame('released', $firstTask->fresh()->status->value);
    }

    public function test_release_fails_atomically_when_reservation_expired_or_stock_unavailable(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $actor);
        $first = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '5.000', $actor);
        $firstTask = app(OutboundTaskService::class)->createFromDocumentLine($actor, $first['line']->id);
        $second = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '4.000', $actor);
        $secondTask = app(OutboundTaskService::class)->createFromDocumentLine($actor, $second['line']->id);
        $service = app(OutboundWaveService::class);
        $wave = $service->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'expired-reservation-wave',
        ]);
        $first['reservation']->update(['expires_at' => now()->subMinute()]);

        try {
            $service->release($actor, $wave);
            $this->fail('预占过期时不应释放波次');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('有效预占已失效', $exception->getMessage());
        }

        $this->assertSame('planned', $wave->fresh()->status->value);
        $this->assertNull($wave->fresh()->released_at);
        $this->assertNull($wave->fresh()->release_snapshot);
        $this->assertSame('waved', $firstTask->fresh()->status->value);
        $this->assertSame('waved', $secondTask->fresh()->status->value);
        $this->assertSame($wave->id, $secondTask->fresh()->current_wave_id);

        $first['reservation']->update(['expires_at' => now()->addMinutes(30)]);
        StockBalance::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('location_id', $location->id)
            ->where('item_id', $item->id)
            ->where('lot_id', $lot->id)
            ->update(['quantity' => '1.000']);

        try {
            $service->release($actor, $wave);
            $this->fail('当前可分配量不足时不应释放波次');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('当前可分配量不足', $exception->getMessage());
        }

        $this->assertSame('planned', $wave->fresh()->status->value);
        $this->assertSame('waved', $firstTask->fresh()->status->value);
        $this->assertSame('waved', $secondTask->fresh()->status->value);
    }

    public function test_release_fails_when_a_task_status_changed_then_cancelled_wave_cannot_be_released(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $actor);
        $firstTask = $this->makeTask($warehouse, $location, $item, $lot, $actor, '5.000');
        $secondTask = $this->makeTask($warehouse, $location, $item, $lot, $actor, '3.000');
        $service = app(OutboundWaveService::class);
        $wave = $service->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'aggregate',
            'idempotency_key' => 'status-changed-wave',
        ]);
        $firstTask->update(['status' => 'cancelled']);

        try {
            $service->release($actor, $wave);
            $this->fail('任务状态变化后不应释放波次');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('状态已变化', $exception->getMessage());
        }

        $this->assertSame('planned', $wave->fresh()->status->value);
        $this->assertSame('waved', $secondTask->fresh()->status->value);

        $service->cancel($actor, $wave, '改期');

        try {
            $service->release($actor, $wave->fresh());
            $this->fail('已取消波次不能释放');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('已取消的波次不能释放', $exception->getMessage());
        }
    }

    private function makeTask(
        Warehouse $warehouse,
        Location $location,
        Item $item,
        Lot $lot,
        User $actor,
        string $quantity = '5.000',
        int $priority = 0,
        array $documentAttributes = [],
    ): OutboundTask {
        $payload = $this->reservedOutboundLine(
            $warehouse,
            $item,
            $lot,
            $location,
            $quantity,
            $actor,
            $documentAttributes,
        );

        return app(OutboundTaskService::class)->createFromDocumentLine(
            $actor,
            $payload['line']->id,
            $priority,
        );
    }
}
