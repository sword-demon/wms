<?php

namespace Tests\Feature\Api\V1;

use App\Models\AgentAuthorization;
use App\Models\AuditLog;
use App\Models\Document;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\StockBalance;
use App\Models\StockTransaction;
use App\Models\TransferPlanAdjustment;
use App\Models\TransferPlanPolicyVersion;
use App\Models\TransferRoute;
use App\Models\Warehouse;
use App\Services\StockService;
use App\Services\TransferPlanPolicyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class CrossWarehousePlanningApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_planning_configuration_endpoints_validate_scope_and_audit(): void
    {
        $target = Warehouse::factory()->create();
        $source = Warehouse::factory()->create();
        $item = Item::factory()->create();
        $manager = $this->userWithPermissions(
            ['stock.transfer.plan.view', 'stock.transfer.plan.manage'],
            [$target->id, $source->id],
        );
        $viewer = $this->userWithPermissions(
            ['stock.transfer.plan.view'],
            [$target->id, $source->id],
        );
        Sanctum::actingAs($manager);

        $this->putJson('/api/v1/safety-stocks', [
            'warehouse_id' => $source->id,
            'item_id' => $item->id,
            'quantity' => '3.000',
        ])->assertOk()->assertJsonPath('data.safety_stock.quantity', '3.000');
        $this->assertDatabaseHas('safety_stocks', [
            'warehouse_id' => $source->id,
            'item_id' => $item->id,
            'quantity' => '3',
        ]);

        $this->putJson('/api/v1/transfer-routes', [
            'source_warehouse_id' => $source->id,
            'target_warehouse_id' => $target->id,
            'distance_km' => '12.500',
            'cost_per_unit' => '2.250',
            'is_active' => true,
        ])->assertOk()->assertJsonPath('data.route.cost_per_unit', '2.250');
        $this->putJson('/api/v1/transfer-routes', [
            'source_warehouse_id' => $source->id,
            'target_warehouse_id' => $source->id,
            'distance_km' => '1',
            'cost_per_unit' => '1',
        ])->assertUnprocessable();

        $this->postJson('/api/v1/transfer-plan-policies', [
            'rules' => [
                'cost_weight' => '1.000',
                'distance_weight' => '0.500',
                'max_sources_per_item' => 2,
            ],
            'note' => '默认策略',
        ])->assertCreated()
            ->assertJsonPath('data.policy_version.version', 1)
            ->assertJsonPath('data.policy_version.rules.max_sources_per_item', 2);
        $this->postJson('/api/v1/transfer-plan-policies', [
            'rules' => ['unknown_rule' => 1],
        ])->assertUnprocessable();
        $this->postJson('/api/v1/transfer-plan-policies', [
            'rules' => ['cost_weight' => '-1'],
        ])->assertUnprocessable();

        $this->getJson('/api/v1/transfer-planning/config')
            ->assertOk()
            ->assertJsonCount(1, 'data.safety_stocks')
            ->assertJsonCount(1, 'data.routes')
            ->assertJsonCount(1, 'data.policy_versions')
            ->assertJsonPath('data.policy_versions.0.version', 1);

        Sanctum::actingAs($viewer);
        $this->putJson('/api/v1/safety-stocks', [
            'warehouse_id' => $source->id,
            'item_id' => $item->id,
            'quantity' => '1.000',
        ])->assertForbidden();
        $this->postJson('/api/v1/transfer-plan-policies', ['rules' => []])->assertForbidden();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'stock.safety_stock.update',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'stock.transfer.route.update',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'stock.transfer.plan_policy.publish',
        ]);
    }

    public function test_plan_api_preview_idempotency_adjustment_confirmation_audit_and_existing_transfer_flow(): void
    {
        $target = Warehouse::factory()->create();
        $sourceOne = Warehouse::factory()->create();
        $sourceTwo = Warehouse::factory()->create();
        $targetLocation = Location::factory()->for($target)->create();
        $sourceOneLocation = Location::factory()->for($sourceOne)->create();
        $sourceTwoLocation = Location::factory()->for($sourceTwo)->create();
        $this->assertNotNull($targetLocation);
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->addStock($sourceOne, $sourceOneLocation, $item, $lot, '5.000');
        $this->addStock($sourceTwo, $sourceTwoLocation, $item, $lot, '10.000');
        $this->route($sourceOne, $target, '1.000', '10.000');
        $this->route($sourceTwo, $target, '2.000', '10.000');
        $policy = $this->publishPolicy(['cost_weight' => '1.000', 'distance_weight' => '0.000']);
        $warehouseIds = [$target->id, $sourceOne->id, $sourceTwo->id];
        $planner = $this->userWithPermissions([
            'stock.transfer.plan.view',
            'stock.transfer.plan.create',
            'stock.transfer.plan.adjust',
            'stock.transfer.plan.confirm',
            'stock.transfer.create',
            'stock.transfer.view',
            'stock.transfer.approve',
            'outbound.order.approve',
            'inbound.order.approve',
        ], $warehouseIds);
        Sanctum::actingAs($planner);
        $payload = [
            'policy_version_id' => $policy->id,
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'quantity' => '8.000',
            ]],
        ];

        $this->postJson('/api/v1/transfer-plans/preview', $payload)
            ->assertOk()
            ->assertJsonPath('data.result.summary.planned_quantity', '8.000')
            ->assertJsonPath('data.result.summary.shortage_quantity', '0.000')
            ->assertJsonPath('data.policy_version.id', $policy->id);
        $this->assertDatabaseCount('transfer_plans', 0);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'stock.transfer.plan.create']);

        $created = $this->postJson('/api/v1/transfer-plans', [
            ...$payload,
            'idempotency_key' => 'api-transfer-plan-1',
            'remark' => 'API 跨仓计划',
        ])->assertCreated()
            ->assertJsonPath('data.plan.status', 'planned')
            ->assertJsonCount(2, 'data.plan.result.demands.0.allocations');
        $planId = $created->json('data.plan.id');
        $this->postJson('/api/v1/transfer-plans', [
            ...$payload,
            'idempotency_key' => 'api-transfer-plan-1',
            'remark' => 'API 跨仓计划',
        ])->assertOk()->assertJsonPath('data.plan.id', $planId);
        $this->assertDatabaseCount('transfer_plans', 1);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'stock.transfer.plan.create')
            ->where('user_id', $planner->id)
            ->count());
        $this->postJson('/api/v1/transfer-plans', [
            ...$payload,
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'quantity' => '9.000',
            ]],
            'idempotency_key' => 'api-transfer-plan-1',
            'remark' => 'API 跨仓计划',
        ])->assertUnprocessable();
        $this->assertDatabaseCount('transfer_plans', 1);

        $adjusted = $this->postJson("/api/v1/transfer-plans/{$planId}/adjust", [
            'reason' => '只从第一来源补货',
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'allocations' => [['source_warehouse_id' => $sourceOne->id, 'quantity' => '5.000']],
            ]],
        ])->assertOk()
            ->assertJsonPath('data.plan.result.summary.planned_quantity', '5.000')
            ->assertJsonPath('data.plan.result.summary.shortage_quantity', '3.000')
            ->assertJsonPath('data.plan.original_result.summary.planned_quantity', '8.000')
            ->assertJsonCount(1, 'data.plan.adjustments');
        $this->assertSame(1, TransferPlanAdjustment::query()->count());
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $planner->id,
            'action' => 'stock.transfer.plan.adjust',
        ]);
        $adjustAudit = AuditLog::query()
            ->where('action', 'stock.transfer.plan.adjust')
            ->where('user_id', $planner->id)
            ->sole();
        $this->assertSame('8.000', $adjustAudit->payload['original_result']['summary']['planned_quantity']);
        $this->assertSame('5.000', $adjustAudit->payload['adjusted_result']['summary']['planned_quantity']);
        $viewer = $this->userWithPermissions(['stock.transfer.plan.view'], $warehouseIds);
        Sanctum::actingAs($viewer);
        $this->postJson("/api/v1/transfer-plans/{$planId}/adjust", [
            'reason' => '无权限调整',
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'allocations' => [['source_warehouse_id' => $sourceOne->id, 'quantity' => '1.000']],
            ]],
        ])->assertForbidden();
        $this->assertSame(1, TransferPlanAdjustment::query()->count());
        Sanctum::actingAs($planner);

        $ledgerBefore = StockTransaction::query()->count();
        $confirmed = $this->postJson("/api/v1/transfer-plans/{$planId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.plan.status', 'confirmed')
            ->assertJsonCount(1, 'data.plan.generated_documents')
            ->assertJsonPath('data.plan.generated_documents.0.doc_type', 'transfer')
            ->assertJsonPath('data.plan.generated_documents.0.status', 'draft');
        $documentId = $confirmed->json('data.plan.generated_documents.0.id');
        $this->assertDatabaseCount('transfer_plan_documents', 1);
        $this->assertSame($ledgerBefore, StockTransaction::query()->count());
        $this->assertSame(1, Document::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'stock.transfer.plan.confirm')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'document.transfer.create')->count());
        $this->postJson("/api/v1/transfer-plans/{$planId}/adjust", [
            'reason' => '确认后不可调整',
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'allocations' => [['source_warehouse_id' => $sourceOne->id, 'quantity' => '1.000']],
            ]],
        ])->assertUnprocessable();
        $this->assertSame(1, TransferPlanAdjustment::query()->count());

        $this->postJson("/api/v1/transfer-plans/{$planId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.plan.generated_documents.0.id', $documentId);
        $this->assertDatabaseCount('transfer_plan_documents', 1);
        $this->assertSame(1, Document::query()->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'stock.transfer.plan.confirm')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'document.transfer.create')->count());

        $approved = $this->postJson("/api/v1/transfers/{$documentId}/approve")->assertOk();
        $outboundId = collect($approved->json('data.document.generated_documents'))
            ->firstWhere('doc_type', 'outbound')['id'];
        $inboundId = collect($approved->json('data.document.generated_documents'))
            ->firstWhere('doc_type', 'inbound')['id'];
        $this->postJson("/api/v1/documents/{$outboundId}/approve")->assertOk();
        $this->assertSame('0.000', $this->stockQuantity($sourceOne, $item, $lot));
        $this->assertSame('0.000', $this->stockQuantity($target, $item, $lot));
        $this->postJson("/api/v1/documents/{$inboundId}/approve")->assertOk();
        $this->assertSame('5.000', $this->stockQuantity($target, $item, $lot));
        $this->assertSame('10.000', $this->stockQuantity($sourceTwo, $item, $lot));
        $this->postJson("/api/v1/transfer-plans/{$planId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.plan.generated_documents.0.id', $documentId);
        $this->assertSame(1, Document::query()->where('doc_type', 'transfer')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'stock.transfer.plan.confirm')->count());
    }

    public function test_warehouse_scope_and_permissions_block_unauthorized_planning_and_confirmation(): void
    {
        $target = Warehouse::factory()->create();
        $source = Warehouse::factory()->create();
        $other = Warehouse::factory()->create();
        $targetLocation = Location::factory()->for($target)->create();
        $sourceLocation = Location::factory()->for($source)->create();
        $this->assertNotNull($targetLocation);
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $this->addStock($source, $sourceLocation, $item, $lot, '5.000');
        $this->route($source, $target, '1.000', '10.000');
        $this->publishPolicy();
        $targetOnly = $this->userWithPermissions(['stock.transfer.plan.view'], [$target->id]);
        Sanctum::actingAs($targetOnly);

        $this->postJson('/api/v1/transfer-plans/preview', [
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'quantity' => '5.000',
            ]],
        ])->assertOk()
            ->assertJsonPath('data.result.summary.planned_quantity', '0.000')
            ->assertJsonPath('data.result.summary.shortage_quantity', '5.000')
            ->assertJsonPath('data.result.demands.0.candidate_sources.0.reason', '来源仓未授权');

        $otherOnly = $this->userWithPermissions(['stock.transfer.plan.view'], [$other->id]);
        Sanctum::actingAs($otherOnly);
        $this->postJson('/api/v1/transfer-plans/preview', [
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'quantity' => '5.000',
            ]],
        ])->assertForbidden();

        $noView = $this->userWithPermissions([], [$target->id, $source->id]);
        Sanctum::actingAs($noView);
        $this->postJson('/api/v1/transfer-plans/preview', [
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'quantity' => '5.000',
            ]],
        ])->assertForbidden();

        $withoutTransferCreate = $this->userWithPermissions([
            'stock.transfer.plan.view',
            'stock.transfer.plan.create',
            'stock.transfer.plan.confirm',
        ], [$target->id, $source->id]);
        Sanctum::actingAs($withoutTransferCreate);
        $planId = $this->postJson('/api/v1/transfer-plans', [
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'quantity' => '5.000',
            ]],
            'idempotency_key' => 'no-transfer-create-plan',
        ])->assertCreated()->json('data.plan.id');
        $this->postJson("/api/v1/transfer-plans/{$planId}/confirm")->assertForbidden();
        $this->assertDatabaseCount('documents', 0);

        Sanctum::actingAs($targetOnly);
        $this->getJson("/api/v1/transfer-plans/{$planId}")->assertForbidden();
        $this->getJson('/api/v1/transfer-plans')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_agent_authorization_api_default_suggestion_threshold_and_revocation(): void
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
        $warehouseIds = [$target->id, $source->id];
        $admin = $this->userWithPermissions([
            'system.agent.authorization.view',
            'system.agent.authorization.manage',
            'stock.transfer.plan.view',
        ], $warehouseIds);
        $planner = $this->userWithPermissions([
            'stock.transfer.plan.view',
            'stock.transfer.plan.create',
            'stock.transfer.plan.confirm',
            'stock.transfer.create',
        ], $warehouseIds);
        $agent = $this->userWithPermissions(['stock.transfer.plan.view'], $warehouseIds);
        $agent->update(['is_agent' => true]);
        $demandPayload = [
            'demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $item->id,
                'quantity' => '5.000',
            ]],
        ];
        Sanctum::actingAs($planner);
        $firstPlanId = $this->postJson('/api/v1/transfer-plans', [
            ...$demandPayload,
            'idempotency_key' => 'agent-api-plan-1',
        ])->assertCreated()->json('data.plan.id');

        Sanctum::actingAs($agent);
        $this->postJson('/api/v1/transfer-plans/preview', $demandPayload)
            ->assertOk()
            ->assertJsonPath('data.result.summary.planned_quantity', '5.000');
        $this->postJson("/api/v1/transfer-plans/{$firstPlanId}/confirm")
            ->assertForbidden()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '未获得'));
        $this->assertDatabaseCount('documents', 0);

        Sanctum::actingAs($admin);
        $sourceGrant = $this->postJson('/api/v1/agent-authorizations', [
            'user_id' => $agent->id,
            'warehouse_id' => $source->id,
            'action' => 'create_transfer',
            'max_quantity' => '4.000',
        ])->assertCreated()->json('data.authorization');
        $targetGrant = $this->postJson('/api/v1/agent-authorizations', [
            'user_id' => $agent->id,
            'warehouse_id' => $target->id,
            'action' => 'create_transfer',
            'max_quantity' => '4.000',
        ])->assertCreated()->json('data.authorization');
        $this->getJson('/api/v1/agent-authorizations')->assertOk()->assertJsonCount(2, 'data.authorizations');
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'system.agent_authorization.grant',
        ]);

        Sanctum::actingAs($agent);
        $this->postJson("/api/v1/transfer-plans/{$firstPlanId}/confirm")
            ->assertForbidden()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '阈值'));
        $this->assertDatabaseCount('documents', 0);

        Sanctum::actingAs($admin);
        $this->postJson('/api/v1/agent-authorizations', [
            'user_id' => $agent->id,
            'warehouse_id' => $source->id,
            'action' => 'create_transfer',
            'max_quantity' => '5.000',
        ])->assertCreated();
        $this->postJson('/api/v1/agent-authorizations', [
            'user_id' => $agent->id,
            'warehouse_id' => $target->id,
            'action' => 'create_transfer',
            'max_quantity' => '5.000',
        ])->assertCreated();

        Sanctum::actingAs($agent);
        $this->postJson("/api/v1/transfer-plans/{$firstPlanId}/confirm")
            ->assertOk()
            ->assertJsonPath('data.plan.status', 'confirmed')
            ->assertJsonPath('data.plan.confirmed_by', $agent->id)
            ->assertJsonCount(1, 'data.plan.generated_documents');
        $this->assertDatabaseCount('documents', 1);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'stock.transfer.plan.confirm')
            ->where('user_id', $agent->id)
            ->count());
        $this->postJson("/api/v1/transfer-plans/{$firstPlanId}/confirm")
            ->assertOk()
            ->assertJsonCount(1, 'data.plan.generated_documents');
        $this->assertDatabaseCount('documents', 1);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'stock.transfer.plan.confirm')
            ->where('user_id', $agent->id)
            ->count());

        Sanctum::actingAs($planner);
        $secondPlanId = $this->postJson('/api/v1/transfer-plans', [
            ...$demandPayload,
            'idempotency_key' => 'agent-api-plan-2',
        ])->assertCreated()->json('data.plan.id');
        Sanctum::actingAs($admin);
        $this->postJson("/api/v1/agent-authorizations/{$sourceGrant['id']}/revoke")
            ->assertOk()
            ->assertJsonPath('data.authorization.is_active', false);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'system.agent_authorization.revoke',
        ]);
        $this->assertTrue(AgentAuthorization::query()->findOrFail($targetGrant['id'])->is_active);
        $this->assertFalse(AgentAuthorization::query()->findOrFail($sourceGrant['id'])->is_active);

        Sanctum::actingAs($agent);
        $this->postJson("/api/v1/transfer-plans/{$secondPlanId}/confirm")
            ->assertForbidden()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '未获得'));
        $this->assertDatabaseCount('documents', 1);
        $this->assertDatabaseHas('transfer_plans', [
            'id' => $secondPlanId,
            'status' => 'planned',
        ]);
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function publishPolicy(array $rules = []): TransferPlanPolicyVersion
    {
        $service = app(TransferPlanPolicyService::class);
        $actor = $this->userWithPermissions(['stock.transfer.plan.manage']);

        return $service->publish($actor, array_replace($service->defaultRules(), $rules));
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

    private function stockQuantity(Warehouse $warehouse, Item $item, Lot $lot): string
    {
        $balance = StockBalance::query()
            ->where('warehouse_id', $warehouse->id)
            ->where('item_id', $item->id)
            ->where('lot_id', $lot->id)
            ->first();

        return $balance === null ? '0.000' : (string) $balance->quantity;
    }
}
