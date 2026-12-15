<?php

namespace Tests\Feature\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\OutboundTask;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Services\OutboundPickingService;
use App\Services\OutboundTaskService;
use App\Services\OutboundWaveService;
use App\Services\StockReservationService;
use App\Services\StockService;
use App\Support\Quantity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class OutboundPickingServiceTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_by_order_and_aggregate_plans_are_stable_and_keep_source_traceability(): void
    {
        [$warehouse, $actor, $zoneA, $zoneB, $locA1, $locA2, $locB, $item1, $lot1, $item2, $lot2] = $this->fixtures();
        $ruleActor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $ruleActor);
        $taskLocB = $this->makeTask($warehouse, $locB, $item2, $lot2, $actor, '1.000');
        $taskLocA2 = $this->makeTask($warehouse, $locA2, $item2, $lot2, $actor, '3.000');
        $taskLocA1 = $this->makeTask($warehouse, $locA1, $item1, $lot1, $actor, '2.000');
        $taskLocA1Second = $this->makeTask($warehouse, $locA1, $item1, $lot1, $actor, '4.000');
        $waveService = app(OutboundWaveService::class);
        $picking = app(OutboundPickingService::class);
        $byOrderWave = $waveService->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'plan-by-order',
        ]);

        $byOrderPlan = $picking->plan($byOrderWave);
        $byOrderAgain = $picking->plan($byOrderWave->fresh());
        $expectedPathTaskIds = [
            $taskLocA1->id,
            $taskLocA1Second->id,
            $taskLocA2->id,
            $taskLocB->id,
        ];

        $this->assertSame($byOrderPlan, $byOrderAgain);
        $this->assertSame('by_order', $byOrderPlan['strategy']);
        $this->assertSame('zone_code_then_location_code', $byOrderPlan['path_strategy']);
        $this->assertStringContainsString('不代表物理最短路径', $byOrderPlan['path_explanation']);
        $this->assertNotEmpty($byOrderPlan['applicability']);
        $this->assertNotEmpty($byOrderPlan['split_boundary']);
        $this->assertCount(4, $byOrderPlan['pick_lists']);
        $this->assertSame('order', $byOrderPlan['pick_lists'][0]['kind']);
        $this->assertSame($expectedPathTaskIds, $this->pathTaskIds($byOrderPlan));
        $this->assertSame(
            [$zoneA->code, $zoneA->code, $zoneA->code, $zoneB->code],
            array_column($byOrderPlan['path_suggestion'], 'zone_code'),
        );
        $this->assertSame(
            [$locA1->code, $locA1->code, $locA2->code, $locB->code],
            array_column($byOrderPlan['path_suggestion'], 'location_code'),
        );

        $waveService->cancel($actor, $byOrderWave, '切换汇总拣货');
        $aggregateWave = $waveService->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'aggregate',
            'idempotency_key' => 'plan-aggregate',
        ]);
        $aggregatePlan = $picking->plan($aggregateWave);
        $this->assertSame('aggregate', $aggregatePlan['strategy']);
        $this->assertCount(1, $aggregatePlan['pick_lists']);
        $this->assertSame('aggregate', $aggregatePlan['pick_lists'][0]['kind']);
        $lines = $aggregatePlan['pick_lists'][0]['lines'];
        $this->assertCount(3, $lines);
        $this->assertSame([$taskLocA1->id, $taskLocA1Second->id], $lines[0]['task_ids']);
        $this->assertSame('6.000', $lines[0]['quantity']);
        $this->assertSame($locA1->id, $lines[0]['location_id']);
        $this->assertSame($item1->id, $lines[0]['item_id']);
        $this->assertSame($lot1->id, $lines[0]['lot_id']);
        $this->assertSame([$taskLocA1->document_id, $taskLocA1Second->document_id], $lines[0]['document_ids']);
        $this->assertSame([
            Document::query()->findOrFail($taskLocA1->document_id)->doc_no,
            Document::query()->findOrFail($taskLocA1Second->document_id)->doc_no,
        ], $lines[0]['document_nos']);
        $this->assertSame($taskLocA2->id, $lines[1]['task_ids'][0]);
        $this->assertSame($taskLocB->id, $lines[2]['task_ids'][0]);
        $this->assertSame($taskLocA1->id, $aggregatePlan['path_suggestion'][0]['task_ids'][0]);
        $this->assertSame($taskLocA1Second->id, $aggregatePlan['path_suggestion'][0]['task_ids'][1]);
        $this->assertSame('10.000', $this->planTotalQuantity($aggregatePlan));
    }

    public function test_pick_lists_split_at_rule_boundary_for_both_strategies(): void
    {
        [$warehouse, $actor, , , $locA1, $locA2, , $item1, $lot1, $item2, $lot2] = $this->fixtures();
        $ruleActor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule(['max_lines_per_pick_list' => 1], $ruleActor);
        $document = Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);
        $firstLine = $this->addReservedLine($document, $warehouse, $item1, $lot1, $locA1, '1.000', $actor, 'split-line-1');
        $secondLine = $this->addReservedLine($document, $warehouse, $item2, $lot2, $locA2, '2.000', $actor, 'split-line-2');
        $taskService = app(OutboundTaskService::class);
        $firstTask = $taskService->createFromDocumentLine($actor, $firstLine->id);
        $secondTask = $taskService->createFromDocumentLine($actor, $secondLine->id);
        $waveService = app(OutboundWaveService::class);
        $picking = app(OutboundPickingService::class);
        $byOrderWave = $waveService->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'split-by-order',
        ]);

        $byOrderPlan = $picking->plan($byOrderWave);
        $this->assertCount(2, $byOrderPlan['pick_lists']);
        $this->assertSame([1, 2], array_column($byOrderPlan['pick_lists'], 'sequence'));
        $this->assertSame([$document->id, $document->id], array_column($byOrderPlan['pick_lists'], 'document_id'));
        $this->assertSame([1, 1], array_column($byOrderPlan['pick_lists'], 'line_count'));
        $this->assertSame($firstTask->id, $byOrderPlan['pick_lists'][0]['lines'][0]['task_id']);
        $this->assertSame($secondTask->id, $byOrderPlan['pick_lists'][1]['lines'][0]['task_id']);

        $waveService->cancel($actor, $byOrderWave, '切换汇总');
        $aggregateWave = $waveService->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'aggregate',
            'idempotency_key' => 'split-aggregate',
        ]);
        $aggregatePlan = $picking->plan($aggregateWave);
        $this->assertCount(2, $aggregatePlan['pick_lists']);
        $this->assertSame([1, 2], array_column($aggregatePlan['pick_lists'], 'sequence'));
        $this->assertSame(['aggregate', 'aggregate'], array_column($aggregatePlan['pick_lists'], 'kind'));
        $this->assertSame([1, 1], array_column($aggregatePlan['pick_lists'], 'line_count'));
        $this->assertSame($firstTask->id, $aggregatePlan['pick_lists'][0]['lines'][0]['task_ids'][0]);
        $this->assertSame($secondTask->id, $aggregatePlan['pick_lists'][1]['lines'][0]['task_ids'][0]);
    }

    public function test_manual_picking_order_override_records_original_and_changes_plan(): void
    {
        [$warehouse, $actor, , , $locA1, $locA2, $locB, $item1, $lot1, $item2, $lot2] = $this->fixtures();
        $ruleActor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $ruleActor);
        $taskA = $this->makeTask($warehouse, $locA1, $item1, $lot1, $actor, '1.000');
        $taskB = $this->makeTask($warehouse, $locA2, $item2, $lot2, $actor, '2.000');
        $taskC = $this->makeTask($warehouse, $locB, $item2, $lot2, $actor, '3.000');
        $waveService = app(OutboundWaveService::class);
        $picking = app(OutboundPickingService::class);
        $wave = $waveService->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'override-picking-order',
        ]);
        $base = $picking->plan($wave);
        $recommended = $this->pathTaskIds($base);
        $selected = [$taskC->id, $taskA->id, $taskB->id];
        $decision = $picking->override($actor, $wave, 'picking_order', $selected, '现场优先处理 B 区');

        $this->assertSame('picking_order', $decision->decision_type->value);
        $this->assertSame($actor->id, $decision->actor_id);
        $this->assertSame('现场优先处理 B 区', $decision->override_reason);
        $this->assertSame($recommended, $decision->recommended['task_ids'] ?? null);
        $this->assertSame($selected, $decision->selected['task_ids'] ?? null);

        $planAfter = $picking->plan($wave->fresh());
        $this->assertSame($selected, $this->pathTaskIds($planAfter));
        $this->assertStringContainsString('已应用人工覆盖', $planAfter['path_explanation']);
        $this->assertCount(1, $planAfter['overrides']);
        $this->assertSame('picking_order', $planAfter['overrides'][0]['type']);
        $this->assertSame('现场优先处理 B 区', $planAfter['overrides'][0]['override_reason']);

        try {
            $picking->override($actor, $wave, 'picking_order', [$taskA->id], '缺少任务');
            $this->fail('人工拣货顺序必须覆盖全部任务');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('拣货顺序必须覆盖当前波次的全部任务', $exception->getMessage());
        }

        try {
            $picking->override($actor, $wave, 'picking_order', $selected, '   ');
            $this->fail('人工覆盖必须填写原因');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('必须填写人工覆盖原因', $exception->getMessage());
        }

        try {
            $picking->override($actor, $wave, 'unsupported', $selected, '原因');
            $this->fail('不支持的人工覆盖类型应当被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('人工覆盖类型无效', $exception->getMessage());
        }
    }

    public function test_batch_override_reorders_cross_location_lots_and_plan_rejects_disallowed_strategy(): void
    {
        [$warehouse, $actor, , , $locA1, $locA2, , $item1, $lot1] = $this->fixtures();
        $lot2 = Lot::factory()->for($item1)->create();
        $ruleActor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule(['allowed_strategies' => ['by_order'], 'default_strategy' => 'by_order'], $ruleActor);
        $firstTask = $this->makeTask($warehouse, $locA1, $item1, $lot1, $actor, '1.000');
        $secondTask = $this->makeTask($warehouse, $locA2, $item1, $lot2, $actor, '2.000');
        $waveService = app(OutboundWaveService::class);
        $picking = app(OutboundPickingService::class);
        $wave = $waveService->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'override-batch',
        ]);
        $base = $picking->plan($wave);
        $this->assertSame([$lot1->id, $lot2->id], $this->orderedLotIds($base));
        $decision = $picking->override($actor, $wave, 'batch', [$lot2->id, $lot1->id], '近效期批次优先');

        $this->assertSame('batch', $decision->decision_type->value);
        $this->assertSame([$lot1->id, $lot2->id], $decision->recommended['lot_ids'] ?? null);
        $this->assertSame([$lot2->id, $lot1->id], $decision->selected['lot_ids'] ?? null);
        $planAfter = $picking->plan($wave->fresh());
        $this->assertSame([$lot2->id, $lot1->id], $this->orderedLotIds($planAfter));
        $this->assertSame([$secondTask->id, $firstTask->id], $this->pathTaskIds($planAfter));

        try {
            $picking->plan($wave, 'aggregate');
            $this->fail('规则未允许的拣货策略不能生成计划');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('拣货策略不在当前波次规则允许范围内', $exception->getMessage());
        }
    }

    public function test_released_wave_serves_frozen_snapshot_and_override_updates_snapshot(): void
    {
        [$warehouse, $actor, , , $locA1, , , $item1, $lot1] = $this->fixtures();
        $lot2 = Lot::factory()->for($item1)->create();
        $ruleActor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $ruleActor);
        $this->makeTask($warehouse, $locA1, $item1, $lot1, $actor, '1.000');
        $this->makeTask($warehouse, $locA1, $item1, $lot2, $actor, '2.000');
        $waveService = app(OutboundWaveService::class);
        $picking = app(OutboundPickingService::class);
        $wave = $waveService->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'snapshot-wave',
        ]);
        $released = $waveService->release($actor, $wave);
        $snapshot = $released->release_snapshot;
        $this->assertIsArray($snapshot);
        $locA1->update(['code' => 'Z-99-99']);

        $this->assertSame($snapshot, $picking->plan($released->fresh()));

        $baseIds = $this->pathTaskIds($snapshot);
        $selected = array_reverse($baseIds);
        $picking->override($actor, $released->fresh(), 'picking_order', $selected, '释放后调整顺序');
        $fresh = $released->fresh();
        $this->assertSame($selected, $this->pathTaskIds($fresh->release_snapshot ?? []));
        $this->assertSame($fresh->release_snapshot, $picking->plan($fresh));
        $planAfter = $picking->plan($fresh);
        $this->assertSame($selected, $this->pathTaskIds($planAfter));
        $this->assertCount(1, $planAfter['overrides']);
    }

    /**
     * @return array{Warehouse, User, Zone, Zone, Location, Location, Location, Item, Lot, Item, Lot}
     */
    private function fixtures(): array
    {
        $warehouse = Warehouse::factory()->create();
        $actor = $this->outboundActor($warehouse);
        $zoneA = Zone::factory()->for($warehouse)->create(['code' => 'A']);
        $zoneB = Zone::factory()->for($warehouse)->create(['code' => 'B']);
        $locA1 = Location::factory()->for($warehouse)->create(['zone_id' => $zoneA->id, 'code' => 'A-01-02']);
        $locA2 = Location::factory()->for($warehouse)->create(['zone_id' => $zoneA->id, 'code' => 'A-02-01']);
        $locB = Location::factory()->for($warehouse)->create(['zone_id' => $zoneB->id, 'code' => 'B-01-01']);
        $item1 = Item::factory()->create();
        $lot1 = Lot::factory()->for($item1)->create();
        $item2 = Item::factory()->create();
        $lot2 = Lot::factory()->for($item2)->create();

        return [$warehouse, $actor, $zoneA, $zoneB, $locA1, $locA2, $locB, $item1, $lot1, $item2, $lot2];
    }

    private function makeTask(
        Warehouse $warehouse,
        Location $location,
        Item $item,
        Lot $lot,
        User $actor,
        string $quantity,
    ): OutboundTask {
        $payload = $this->reservedOutboundLine($warehouse, $item, $lot, $location, $quantity, $actor);

        return app(OutboundTaskService::class)->createFromDocumentLine($actor, $payload['line']->id);
    }

    private function addReservedLine(
        Document $document,
        Warehouse $warehouse,
        Item $item,
        Lot $lot,
        Location $location,
        string $quantity,
        User $actor,
        string $reservationKey,
    ): DocumentLine {
        $line = DocumentLine::factory()->for($document)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => $quantity,
        ]);
        app(StockService::class)->change(
            $warehouse->id,
            $location->id,
            $item->id,
            $lot->id,
            $quantity,
        );
        app(StockReservationService::class)->create($actor, $line->id, $quantity, $reservationKey);

        return $line;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return list<int>
     */
    private function pathTaskIds(array $plan): array
    {
        $ids = [];

        foreach ($plan['path_suggestion'] as $step) {
            foreach ($step['task_ids'] as $taskId) {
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

        foreach ($plan['path_suggestion'] as $step) {
            $lotId = (int) $step['lot_id'];

            if (! in_array($lotId, $ids, true)) {
                $ids[] = $lotId;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    private function planTotalQuantity(array $plan): string
    {
        $total = '0.000';

        foreach ($plan['path_suggestion'] as $step) {
            $total = Quantity::add($total, (string) $step['quantity']);
        }

        return $total;
    }
}
