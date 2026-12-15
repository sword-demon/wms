<?php

namespace Tests\Feature\Services;

use App\Enums\TransferPlanStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\AgentAuthorization;
use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\SafetyStock;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Models\TransferPlanAdjustment;
use App\Models\TransferPlanPolicyVersion;
use App\Models\TransferRoute;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AgentAuthorizationService;
use App\Services\DocumentService;
use App\Services\StockReservationService;
use App\Services\StockService;
use App\Services\TransferPlanPolicyService;
use App\Services\TransferPlanService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class TransferPlanServiceTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    private ?User $adminUser = null;

    public function test_planning_applies_safety_stock_reservations_inactive_unauthorized_and_no_route_sources(): void
    {
        $target = Warehouse::factory()->create();
        $source = Warehouse::factory()->create();
        $inactive = Warehouse::factory()->create(['is_active' => false]);
        $unauthorized = Warehouse::factory()->create();
        $noRoute = Warehouse::factory()->create();
        $empty = Warehouse::factory()->create();
        $sourceLocation = Location::factory()->for($source)->create();
        $targetLocation = Location::factory()->for($target)->create();
        $inactiveLocation = Location::factory()->for($inactive)->create();
        $unauthorizedLocation = Location::factory()->for($unauthorized)->create();
        $noRouteLocation = Location::factory()->for($noRoute)->create();
        $emptyLocation = Location::factory()->for($empty)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->addStock($source, $sourceLocation, $item, $lot, '10.000');
        $this->addStock($inactive, $inactiveLocation, $item, $lot, '100.000');
        $this->addStock($unauthorized, $unauthorizedLocation, $item, $lot, '100.000');
        $this->addStock($noRoute, $noRouteLocation, $item, $lot, '100.000');
        $this->reserveStock($source, $sourceLocation, $item, $lot, '3.000');
        SafetyStock::factory()->create([
            'warehouse_id' => $source->id,
            'item_id' => $item->id,
            'quantity' => '2.000',
        ]);
        $this->route($source, $target, '1.000', '10.000');
        $this->route($unauthorized, $target, '0.100', '1.000');
        $this->route($empty, $target, '0.100', '1.000');
        $policy = $this->publishPolicy(['cost_weight' => '1.000', 'distance_weight' => '1.000']);
        $planner = $this->userWithPermissions(
            ['stock.transfer.plan.view'],
            [$target->id, $source->id, $inactive->id, $noRoute->id, $empty->id],
        );
        $service = app(TransferPlanService::class);
        $payload = [
            'policy_version_id' => $policy->id,
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'quantity' => '8.000',
            ]],
        ];

        $first = $service->preview($planner, $payload)['result'];
        $second = $service->preview($planner, $payload)['result'];

        $this->assertSame($first, $second);
        $demand = $first['demands'][0];
        $this->assertSame('5.000', $demand['planned_quantity']);
        $this->assertSame('5.000', $demand['satisfied_quantity']);
        $this->assertSame('3.000', $demand['shortage_quantity']);
        $this->assertSame([$source->id], array_column($demand['allocations'], 'source_warehouse_id'));
        $this->assertSame('5.000', $demand['allocations'][0]['quantity']);
        $this->assertContains('来源仓可调拨量不足', $demand['shortage_reasons']);
        $options = collect($demand['candidate_sources'])->keyBy('source_warehouse_id');
        $this->assertTrue($options[$source->id]['eligible']);
        $this->assertSame('10.000', $options[$source->id]['on_hand_quantity']);
        $this->assertSame('3.000', $options[$source->id]['active_reserved_quantity']);
        $this->assertSame('2.000', $options[$source->id]['safety_stock_quantity']);
        $this->assertSame('5.000', $options[$source->id]['available_quantity']);
        $this->assertSame('来源仓已停用', $options[$inactive->id]['reason']);
        $this->assertSame('来源仓未授权', $options[$unauthorized->id]['reason']);
        $this->assertSame('未配置有效跨仓路线', $options[$noRoute->id]['reason']);
        $this->assertStringContainsString('无可用库存', (string) $options[$empty->id]['reason']);
        $this->assertDatabaseCount('transfer_plans', 0);
    }

    public function test_policy_weights_and_source_limit_change_ranking_and_are_stable(): void
    {
        $target = Warehouse::factory()->create();
        $cheap = Warehouse::factory()->create();
        $near = Warehouse::factory()->create();
        $cheapLocation = Location::factory()->for($cheap)->create();
        $nearLocation = Location::factory()->for($near)->create();
        $targetLocation = Location::factory()->for($target)->create();
        $this->assertNotNull($targetLocation);
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->addStock($cheap, $cheapLocation, $item, $lot, '5.000');
        $this->addStock($near, $nearLocation, $item, $lot, '10.000');
        $this->route($cheap, $target, '1.000', '100.000');
        $this->route($near, $target, '2.000', '1.000');
        $planner = $this->userWithPermissions(
            ['stock.transfer.plan.view'],
            [$target->id, $cheap->id, $near->id],
        );
        $service = app(TransferPlanService::class);
        $costPolicy = $this->publishPolicy(['cost_weight' => '1.000', 'distance_weight' => '0.000']);
        $costResult = $service->preview($planner, [
            'policy_version_id' => $costPolicy->id,
            'demands' => [$this->demand($target, $item, '8.000')],
        ])['result'];

        $this->assertSame(
            [$cheap->id, $near->id],
            array_column($costResult['demands'][0]['allocations'], 'source_warehouse_id'),
        );
        $this->assertSame('5.000', $costResult['demands'][0]['allocations'][0]['quantity']);
        $this->assertSame('3.000', $costResult['demands'][0]['allocations'][1]['quantity']);
        $this->assertSame('5.000', $costResult['demands'][0]['allocations'][0]['estimated_transfer_cost']);

        $distancePolicy = $this->publishPolicy(['cost_weight' => '0.000', 'distance_weight' => '1.000']);
        $distanceInput = [
            'policy_version_id' => $distancePolicy->id,
            'demands' => [$this->demand($target, $item, '8.000')],
        ];
        $distanceResult = $service->preview($planner, $distanceInput)['result'];
        $this->assertSame(
            [$near->id],
            array_column($distanceResult['demands'][0]['allocations'], 'source_warehouse_id'),
        );
        $this->assertSame('8.000', $distanceResult['demands'][0]['allocations'][0]['quantity']);
        $this->assertSame($distanceResult, $service->preview($planner, $distanceInput)['result']);

        $limitedPolicy = $this->publishPolicy([
            'cost_weight' => '1.000',
            'distance_weight' => '0.000',
            'max_sources_per_item' => 1,
        ]);
        $limited = $service->preview($planner, [
            'policy_version_id' => $limitedPolicy->id,
            'demands' => [$this->demand($target, $item, '8.000')],
        ])['result']['demands'][0];
        $this->assertCount(1, $limited['allocations']);
        $this->assertSame('5.000', $limited['planned_quantity']);
        $this->assertSame('3.000', $limited['shortage_quantity']);
        $this->assertContains('达到规则限制的最大来源仓数量', $limited['shortage_reasons']);
    }

    public function test_in_transit_is_not_double_subtracted_and_inbound_in_transit_covers_target_demand(): void
    {
        $source = Warehouse::factory()->create();
        $target = Warehouse::factory()->create();
        $otherTarget = Warehouse::factory()->create();
        $sourceLocation = Location::factory()->for($source)->create();
        $targetLocation = Location::factory()->for($target)->create();
        $otherLocation = Location::factory()->for($otherTarget)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->addStock($source, $sourceLocation, $item, $lot, '10.000');
        $admin = $this->admin();
        $documents = app(DocumentService::class);
        $transfer = $documents->create($admin, [
            'doc_type' => 'transfer',
            'warehouse_id' => $source->id,
            'target_warehouse_id' => $otherTarget->id,
            'lines' => [[
                'item_id' => $item->id,
                'lot_id' => $lot->id,
                'location_id' => $sourceLocation->id,
                'to_location_id' => $otherLocation->id,
                'quantity' => '4.000',
            ]],
        ]);
        $documents->approve($admin, $transfer);
        $outbound = $transfer->generatedDocuments()->where('doc_type', 'outbound')->sole();
        $documents->approve($admin, $outbound);
        $this->assertSame('6.000', $this->stockQuantity($source, $item, $lot));
        $this->route($source, $target, '1.000', '10.000');
        $this->route($source, $otherTarget, '1.000', '10.000');
        $policy = $this->publishPolicy(['cost_weight' => '1.000', 'distance_weight' => '0.000']);
        $planner = $this->userWithPermissions(
            ['stock.transfer.plan.view'],
            [$source->id, $target->id, $otherTarget->id],
        );

        $result = app(TransferPlanService::class)->preview($planner, [
            'policy_version_id' => $policy->id,
            'demands' => [
                $this->demand($target, $item, '5.000'),
                $this->demand($otherTarget, $item, '6.000'),
            ],
        ])['result'];
        $first = collect($result['demands'])->firstWhere('target_warehouse_id', $target->id);
        $second = collect($result['demands'])->firstWhere('target_warehouse_id', $otherTarget->id);

        $this->assertSame('0.000', $first['in_transit_inbound_quantity']);
        $this->assertSame('5.000', $first['planned_quantity']);
        $this->assertSame('0.000', $first['shortage_quantity']);
        $sourceOption = collect($first['candidate_sources'])->firstWhere('source_warehouse_id', $source->id);
        $this->assertSame('6.000', $sourceOption['on_hand_quantity']);
        $this->assertSame('4.000', $sourceOption['in_transit_outbound_quantity']);
        $this->assertSame('6.000', $sourceOption['available_quantity']);
        $this->assertSame('4.000', $second['in_transit_inbound_quantity']);
        $this->assertSame('1.000', $second['planned_quantity']);
        $this->assertSame('5.000', $second['satisfied_quantity']);
        $this->assertSame('1.000', $second['shortage_quantity']);
        $this->assertContains('来源仓可调拨量不足', $second['shortage_reasons']);
    }

    public function test_plan_creation_and_confirmation_are_idempotent_and_generated_transfers_follow_existing_flow(): void
    {
        $target = Warehouse::factory()->create();
        $sourceOne = Warehouse::factory()->create();
        $sourceTwo = Warehouse::factory()->create();
        $targetLocation = Location::factory()->for($target)->create();
        $sourceOneLocation = Location::factory()->for($sourceOne)->create();
        $sourceTwoLocation = Location::factory()->for($sourceTwo)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->addStock($sourceOne, $sourceOneLocation, $item, $lot, '5.000');
        $this->addStock($sourceTwo, $sourceTwoLocation, $item, $lot, '10.000');
        $this->route($sourceOne, $target, '1.000', '10.000');
        $this->route($sourceTwo, $target, '2.000', '10.000');
        $policy = $this->publishPolicy(['cost_weight' => '1.000', 'distance_weight' => '0.000']);
        $planner = $this->userWithPermissions([
            'stock.transfer.plan.view',
            'stock.transfer.plan.create',
            'stock.transfer.plan.confirm',
            'stock.transfer.create',
            'stock.transfer.view',
        ], [$target->id, $sourceOne->id, $sourceTwo->id]);
        $service = app(TransferPlanService::class);
        $payload = [
            'policy_version_id' => $policy->id,
            'demands' => [$this->demand($target, $item, '8.000')],
            'idempotency_key' => 'plan-idempotent-1',
            'remark' => '首轮跨仓补货',
        ];
        $plan = $service->create($planner, $payload);
        $replayed = $service->create($planner, $payload);

        $this->assertSame($plan->id, $replayed->id);
        $this->assertSame($plan->plan_no, $replayed->plan_no);
        $this->assertDatabaseCount('transfer_plans', 1);
        $this->assertCount(2, $plan->result['demands'][0]['allocations']);

        try {
            $service->create($planner, [
                ...$payload,
                'demands' => [$this->demand($target, $item, '9.000')],
            ]);
            $this->fail('相同幂等键不同请求应该被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('幂等键', $exception->getMessage());
        }

        $ledgerBefore = StockTransaction::query()->count();
        $confirmed = $service->confirm($planner, $plan);
        $documents = $confirmed->documents()->get();

        $this->assertSame(TransferPlanStatus::Confirmed, $confirmed->status);
        $this->assertCount(2, $documents);
        $this->assertDatabaseCount('transfer_plan_documents', 2);
        $this->assertSame($ledgerBefore, StockTransaction::query()->count());
        foreach ($documents as $document) {
            $this->assertSame('transfer', $document->doc_type->value);
            $this->assertSame('draft', $document->status->value);
        }

        $this->assertEquals(
            8.0,
            $documents->flatMap(fn (Document $document) => $document->lines)->sum(fn ($line): float => (float) $line->quantity),
        );
        $this->assertSame('5.000', $this->stockQuantity($sourceOne, $item, $lot));
        $this->assertSame('10.000', $this->stockQuantity($sourceTwo, $item, $lot));
        $this->assertSame('0.000', $this->stockQuantity($target, $item, $lot));

        $replayedConfirm = $service->confirm($planner, $plan->fresh());
        $this->assertSame($confirmed->id, $replayedConfirm->id);
        $this->assertCount(2, $replayedConfirm->documents()->get());
        $this->assertDatabaseCount('transfer_plan_documents', 2);
        $this->assertSame(2, Document::query()->where('doc_type', 'transfer')->count());

        $documentsService = app(DocumentService::class);
        $admin = $this->admin();
        foreach ($replayedConfirm->documents()->get() as $transfer) {
            $documentsService->approve($admin, $transfer);
            $outbound = $transfer->generatedDocuments()->where('doc_type', 'outbound')->sole();
            $inbound = $transfer->generatedDocuments()->where('doc_type', 'inbound')->sole();
            $documentsService->approve($admin, $outbound);
            $documentsService->approve($admin, $inbound);
        }

        $this->assertSame('0.000', $this->stockQuantity($sourceOne, $item, $lot));
        $this->assertSame('7.000', $this->stockQuantity($sourceTwo, $item, $lot));
        $this->assertSame('8.000', $this->stockQuantity($target, $item, $lot));
        $replayAfterExecution = $service->confirm($planner, $plan->fresh());
        $this->assertSame(TransferPlanStatus::Confirmed, $replayAfterExecution->status);
        $this->assertCount(2, $replayAfterExecution->documents()->get());
        $this->assertSame(2, Document::query()->where('doc_type', 'transfer')->count());
    }

    public function test_manual_adjustment_revalidates_availability_and_requested_quantity_and_records_snapshots(): void
    {
        $target = Warehouse::factory()->create();
        $sourceOne = Warehouse::factory()->create();
        $sourceTwo = Warehouse::factory()->create();
        $unauthorized = Warehouse::factory()->create();
        $targetLocation = Location::factory()->for($target)->create();
        $sourceOneLocation = Location::factory()->for($sourceOne)->create();
        $sourceTwoLocation = Location::factory()->for($sourceTwo)->create();
        $unauthorizedLocation = Location::factory()->for($unauthorized)->create();
        $this->assertNotNull($targetLocation);
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->addStock($sourceOne, $sourceOneLocation, $item, $lot, '5.000');
        $this->addStock($sourceTwo, $sourceTwoLocation, $item, $lot, '10.000');
        $this->addStock($unauthorized, $unauthorizedLocation, $item, $lot, '10.000');
        $this->route($sourceOne, $target, '1.000', '10.000');
        $this->route($sourceTwo, $target, '2.000', '10.000');
        $this->route($unauthorized, $target, '0.100', '1.000');
        $this->publishPolicy(['cost_weight' => '1.000', 'distance_weight' => '0.000']);
        $planner = $this->userWithPermissions([
            'stock.transfer.plan.view',
            'stock.transfer.plan.create',
            'stock.transfer.plan.adjust',
            'stock.transfer.plan.confirm',
            'stock.transfer.create',
        ], [$target->id, $sourceOne->id, $sourceTwo->id]);
        $service = app(TransferPlanService::class);
        $plan = $service->create($planner, [
            'demands' => [$this->demand($target, $item, '8.000')],
            'idempotency_key' => 'plan-adjust-1',
        ]);
        $original = $plan->result;
        $this->assertSame('8.000', $original['summary']['planned_quantity']);
        $this->assertSame('0.000', $original['summary']['shortage_quantity']);
        $this->assertSame(
            [$sourceOne->id, $sourceTwo->id],
            array_column($original['demands'][0]['allocations'], 'source_warehouse_id'),
        );

        $this->reserveStock($sourceTwo, $sourceTwoLocation, $item, $lot, '9.000');

        try {
            $service->adjust($planner, $plan, [
                'reason' => '现场只从第二来源补货',
                'demands' => [[
                    'target_warehouse_id' => $target->id,
                    'item_id' => $item->id,
                    'allocations' => [['source_warehouse_id' => $sourceTwo->id, 'quantity' => '3.000']],
                ]],
            ]);
            $this->fail('调整后超过来源仓可调拨量必须被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('可调拨量不足', $exception->getMessage());
        }

        $this->assertSame($original, $plan->fresh()->result);
        $this->assertDatabaseCount('transfer_plan_adjustments', 0);

        $adjusted = $service->adjust($planner, $plan->fresh(), [
            'reason' => '只保留第一来源',
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'allocations' => [['source_warehouse_id' => $sourceOne->id, 'quantity' => '5.000']],
            ]],
        ]);
        $adjustment = TransferPlanAdjustment::query()->sole();

        $this->assertSame($plan->id, $adjusted->id);
        $this->assertSame($original, $adjusted->original_result);
        $this->assertSame($original, $adjustment->original_result);
        $this->assertSame($adjusted->result, $adjustment->adjusted_result);
        $this->assertSame('只保留第一来源', $adjustment->reason);
        $this->assertSame($planner->id, $adjustment->actor_id);
        $this->assertSame('5.000', $adjusted->result['summary']['planned_quantity']);
        $this->assertSame('3.000', $adjusted->result['summary']['shortage_quantity']);
        $this->assertSame('5.000', $adjusted->result['demands'][0]['satisfied_quantity']);
        $this->assertSame(
            [$sourceOne->id],
            array_column($adjusted->result['demands'][0]['allocations'], 'source_warehouse_id'),
        );
        $this->assertSame(
            ['人工调整后未满足全部需求'],
            $adjusted->result['demands'][0]['shortage_reasons'],
        );

        $snapshot = $adjusted->result;

        try {
            $service->adjust($planner, $adjusted, [
                'reason' => '尝试使用未授权来源',
                'demands' => [[
                    'target_warehouse_id' => $target->id,
                    'item_id' => $item->id,
                    'allocations' => [['source_warehouse_id' => $unauthorized->id, 'quantity' => '1.000']],
                ]],
            ]);
            $this->fail('人工调整不能使用未授权来源仓');
        } catch (AuthorizationException) {
            $this->assertSame($snapshot, $adjusted->fresh()->result);
            $this->assertDatabaseCount('transfer_plan_adjustments', 1);
        }

        try {
            $service->adjust($planner, $adjusted, [
                'reason' => '超过需求数量',
                'demands' => [[
                    'target_warehouse_id' => $target->id,
                    'item_id' => $item->id,
                    'allocations' => [['source_warehouse_id' => $sourceOne->id, 'quantity' => '9.000']],
                ]],
            ]);
            $this->fail('人工调整不能超过需求数量');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('需求数量', $exception->getMessage());
            $this->assertSame($snapshot, $adjusted->fresh()->result);
        }
    }

    public function test_agent_only_suggests_by_default_and_requires_explicit_threshold_grants_to_confirm(): void
    {
        $target = Warehouse::factory()->create();
        $source = Warehouse::factory()->create();
        $targetLocation = Location::factory()->for($target)->create();
        $sourceLocation = Location::factory()->for($source)->create();
        $this->assertNotNull($targetLocation);
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->addStock($source, $sourceLocation, $item, $lot, '5.000');
        $this->route($source, $target, '1.000', '10.000');
        $this->publishPolicy();
        $planner = $this->userWithPermissions([
            'stock.transfer.plan.create',
            'stock.transfer.plan.confirm',
            'stock.transfer.create',
            'stock.transfer.plan.adjust',
        ], [$target->id, $source->id]);
        $agent = $this->userWithPermissions(
            ['stock.transfer.plan.view'],
            [$target->id, $source->id],
        );
        $agent->update(['is_agent' => true]);
        $service = app(TransferPlanService::class);
        $firstPlan = $service->create($planner, [
            'demands' => [$this->demand($target, $item, '5.000')],
            'idempotency_key' => 'agent-plan-1',
        ]);
        $suggestion = $service->preview($agent, [
            'demands' => [$this->demand($target, $item, '5.000')],
        ]);
        $this->assertSame('5.000', $suggestion['result']['summary']['planned_quantity']);

        try {
            $service->confirm($agent, $firstPlan);
            $this->fail('Agent 默认未授权时只能建议');
        } catch (AuthorizationException $exception) {
            $this->assertStringContainsString('未获得', $exception->getMessage());
        }

        $this->assertDatabaseCount('documents', 0);
        $authorizations = app(AgentAuthorizationService::class);
        $admin = $this->admin();
        $authorizations->grant($admin, [
            'user_id' => $agent->id,
            'warehouse_id' => $source->id,
            'action' => 'create_transfer',
            'max_quantity' => '4.000',
        ]);
        $authorizations->grant($admin, [
            'user_id' => $agent->id,
            'warehouse_id' => $target->id,
            'action' => 'create_transfer',
            'max_quantity' => '4.000',
        ]);

        try {
            $service->confirm($agent, $firstPlan);
            $this->fail('超过 Agent 授权数量阈值必须被拒绝');
        } catch (AuthorizationException $exception) {
            $this->assertStringContainsString('阈值', $exception->getMessage());
        }

        $this->assertDatabaseCount('documents', 0);
        $sourceAuthorization = AgentAuthorization::query()
            ->where('user_id', $agent->id)
            ->where('warehouse_id', $source->id)
            ->sole();
        $targetAuthorization = AgentAuthorization::query()
            ->where('user_id', $agent->id)
            ->where('warehouse_id', $target->id)
            ->sole();
        $authorizations->grant($admin, [
            'user_id' => $agent->id,
            'warehouse_id' => $source->id,
            'action' => 'create_transfer',
            'max_quantity' => '5.000',
        ]);
        $authorizations->grant($admin, [
            'user_id' => $agent->id,
            'warehouse_id' => $target->id,
            'action' => 'create_transfer',
            'max_quantity' => '5.000',
        ]);
        $confirmed = $service->confirm($agent, $firstPlan);
        $this->assertSame(TransferPlanStatus::Confirmed, $confirmed->status);
        $this->assertSame($agent->id, $confirmed->confirmed_by);
        $this->assertDatabaseCount('documents', 1);

        $secondPlan = $service->create($planner, [
            'demands' => [$this->demand($target, $item, '5.000')],
            'idempotency_key' => 'agent-plan-2',
        ]);
        $authorizations->revoke($admin, $sourceAuthorization->fresh());
        $targetAuthorization->refresh();

        try {
            $service->confirm($agent, $secondPlan);
            $this->fail('撤权后未开始的命令不能继续');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('documents', 1);
            $this->assertSame(TransferPlanStatus::Planned, $secondPlan->fresh()->status);
        }

        $this->assertSame('5.000', $service->preview($agent, [
            'demands' => [$this->demand($target, $item, '5.000')],
        ])['result']['summary']['planned_quantity']);
        $this->assertSame('planned', $secondPlan->fresh()->status->value);
    }

    public function test_confirmation_revalidates_current_availability_and_rolls_back_without_documents(): void
    {
        $target = Warehouse::factory()->create();
        $source = Warehouse::factory()->create();
        $targetLocation = Location::factory()->for($target)->create();
        $sourceLocation = Location::factory()->for($source)->create();
        $this->assertNotNull($targetLocation);
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->addStock($source, $sourceLocation, $item, $lot, '5.000');
        $this->route($source, $target, '1.000', '10.000');
        $this->publishPolicy();
        $planner = $this->userWithPermissions([
            'stock.transfer.plan.view',
            'stock.transfer.plan.create',
            'stock.transfer.plan.confirm',
            'stock.transfer.create',
        ], [$target->id, $source->id]);
        $service = app(TransferPlanService::class);
        $plan = $service->create($planner, [
            'demands' => [$this->demand($target, $item, '5.000')],
            'idempotency_key' => 'plan-confirm-revalidate',
        ]);
        $this->reserveStock($source, $sourceLocation, $item, $lot, '4.000');

        try {
            $service->confirm($planner, $plan);
            $this->fail('确认前必须重新校验当前可调拨量');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('可调拨量不足', $exception->getMessage());
        }

        $this->assertSame(TransferPlanStatus::Planned, $plan->fresh()->status);
        $this->assertDatabaseCount('transfer_plan_documents', 0);
        $this->assertSame(0, Document::query()->where('doc_type', 'transfer')->count());
    }

    public function test_policy_versions_are_validated_and_immutable(): void
    {
        $service = app(TransferPlanPolicyService::class);
        $policy = $service->publish($this->admin(), ['cost_weight' => '2.000', 'distance_weight' => '0.000']);

        $this->assertSame(1, $policy->version);
        $this->assertSame('2.000', $policy->rules['cost_weight']);
        $this->assertSame('0.000', $policy->rules['distance_weight']);
        $this->assertNull($policy->rules['max_sources_per_item']);

        try {
            $policy->update(['rules' => ['cost_weight' => '3.000']]);
            $this->fail('已发布跨仓策略版本不可修改');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('不可修改', $exception->getMessage());
        }

        try {
            $service->publish($this->admin(), ['unknown_rule' => true]);
            $this->fail('未知规则字段必须被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('不支持', $exception->getMessage());
        }

        $second = $service->publish($this->admin(), ['max_sources_per_item' => 1]);
        $this->assertSame(2, $second->version);
        $this->assertSame(1, $second->rules['max_sources_per_item']);
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function admin(): User
    {
        return $this->adminUser ??= $this->superAdmin();
    }

    private function publishPolicy(array $rules = []): TransferPlanPolicyVersion
    {
        $service = app(TransferPlanPolicyService::class);

        return $service->publish(
            $this->admin(),
            array_replace($service->defaultRules(), $rules),
        );
    }

    private function addStock(
        Warehouse $warehouse,
        Location $location,
        Item $item,
        Lot $lot,
        string $quantity,
    ): void {
        app(StockService::class)->change(
            $warehouse->id,
            $location->id,
            $item->id,
            $lot->id,
            $quantity,
        );
    }

    private function reserveStock(
        Warehouse $warehouse,
        Location $location,
        Item $item,
        Lot $lot,
        string $quantity,
    ): void {
        $document = Document::factory()->outbound()->create(['warehouse_id' => $warehouse->id]);
        $line = DocumentLine::factory()->for($document)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => $quantity,
        ]);
        app(StockReservationService::class)->create(
            $this->admin(),
            $line->id,
            $quantity,
            'res-'.Str::uuid()->toString(),
        );
    }

    private function stockQuantity(Warehouse $warehouse, Item $item, Lot $lot): string
    {
        $balance = StockBalance::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('item_id', $item->id)
            ->where('lot_id', $lot->id)
            ->first();

        return $balance === null ? '0.000' : (string) $balance->quantity;
    }

    private function route(
        Warehouse $source,
        Warehouse $target,
        string $costPerUnit,
        string $distanceKm,
    ): TransferRoute {
        return TransferRoute::factory()->create([
            'source_warehouse_id' => $source->id,
            'target_warehouse_id' => $target->id,
            'cost_per_unit' => $costPerUnit,
            'distance_km' => $distanceKm,
            'is_active' => true,
        ]);
    }

    /**
     * @return array{target_warehouse_id: int, item_id: int, quantity: string}
     */
    private function demand(Warehouse $target, Item $item, string $quantity): array
    {
        return [
            'target_warehouse_id' => $target->id,
            'item_id' => $item->id,
            'quantity' => $quantity,
        ];
    }
}
