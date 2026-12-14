<?php

namespace Tests\Feature\Api\V1;

use App\Models\AuditLog;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\OutboundTask;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\OutboundTaskService;
use App\Services\OutboundWaveService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class OutboundWaveApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_outbound_wave_rules_are_validated_published_listed_and_permission_protected(): void
    {
        $manager = $this->userWithPermissions(['outbound.wave.rule.manage', 'outbound.wave.view']);
        Sanctum::actingAs($manager);
        $payload = [
            'rules' => [
                'filters' => [
                    'warehouse_ids' => [1],
                    'biz_types' => ['sales_outbound'],
                    'partner_ids' => [1],
                    'priority_min' => 2,
                ],
                'window_hours' => 24,
                'max_tasks' => 5,
                'max_total_quantity' => '20',
                'allowed_strategies' => ['by_order', 'aggregate'],
                'default_strategy' => 'by_order',
                'max_lines_per_pick_list' => 2,
            ],
            'note' => '早班波次规则',
        ];

        $this->postJson('/api/v1/outbound-wave-rules', $payload)
            ->assertCreated()
            ->assertJsonPath('data.rule_version.strategy', 'outbound_wave')
            ->assertJsonPath('data.rule_version.version', 1)
            ->assertJsonPath('data.rule_version.status', 'published')
            ->assertJsonPath('data.rule_version.rules.filters.warehouse_ids.0', 1)
            ->assertJsonPath('data.rule_version.rules.filters.priority_min', 2)
            ->assertJsonPath('data.rule_version.rules.max_total_quantity', '20.000')
            ->assertJsonPath('data.rule_version.published_by', $manager->id)
            ->assertJsonPath('data.rule_version.note', '早班波次规则');

        $this->postJson('/api/v1/outbound-wave-rules', $payload)
            ->assertCreated()
            ->assertJsonPath('data.rule_version.version', 2);

        $this->getJson('/api/v1/outbound-wave-rules')
            ->assertOk()
            ->assertJsonCount(2, 'data.rule_versions')
            ->assertJsonPath('data.rule_versions.0.version', 2);

        $this->postJson('/api/v1/outbound-wave-rules', [
            'rules' => [
                'allowed_strategies' => ['by_order'],
                'default_strategy' => 'aggregate',
            ],
        ])->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '默认拣货策略必须属于允许的策略'));

        $this->postJson('/api/v1/outbound-wave-rules', [
            'rules' => ['unknown_key' => true],
        ])->assertUnprocessable()->assertJsonValidationErrors(['rules']);

        $this->postJson('/api/v1/outbound-wave-rules', [
            'rules' => ['allowed_strategies' => ['unknown_strategy']],
        ])->assertUnprocessable()->assertJsonValidationErrors(['rules.allowed_strategies.0']);

        Sanctum::actingAs($this->userWithPermissions(['outbound.wave.view']));

        $this->postJson('/api/v1/outbound-wave-rules', $payload)->assertForbidden();
    }

    public function test_outbound_task_creation_and_generation_api_requires_permissions_and_warehouse_access(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse);
        $first = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '5.000', $actor, [], 'api-res-1');
        $second = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '4.000', $actor, [], 'api-res-2');
        Sanctum::actingAs($actor);

        $created = $this->postJson('/api/v1/outbound-tasks', [
            'document_line_id' => $first['line']->id,
            'priority' => 2,
            'idempotency_key' => 'api-task-1',
        ])->assertCreated()
            ->assertJsonPath('data.task.planned_quantity', '5.000')
            ->assertJsonPath('data.task.priority', 2)
            ->assertJsonPath('data.task.status', 'pending')
            ->assertJsonPath('data.task.document.id', $first['document']->id)
            ->assertJsonPath('data.task.document_line_id', $first['line']->id)
            ->assertJsonPath('data.task.stock_reservation_id', $first['reservation']->id);
        $taskId = $created->json('data.task.id');

        $this->postJson('/api/v1/outbound-tasks', [
            'document_line_id' => $first['line']->id,
            'priority' => 2,
            'idempotency_key' => 'api-task-1',
        ])->assertCreated()->assertJsonPath('data.task.id', $taskId);
        $this->assertDatabaseCount('outbound_tasks', 1);

        $this->getJson('/api/v1/outbound-tasks?warehouse_id='.$warehouse->id)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $taskId);
        $this->getJson('/api/v1/outbound-tasks/'.$taskId)
            ->assertOk()
            ->assertJsonPath('data.task.document.doc_no', $first['document']->doc_no)
            ->assertJsonPath('data.task.reservation.status', 'active');

        $this->postJson('/api/v1/outbound-tasks/generate', ['warehouse_id' => $warehouse->id])
            ->assertCreated()
            ->assertJsonPath('data.created_count', 1)
            ->assertJsonPath('data.skipped', 0)
            ->assertJsonPath('data.tasks.0.planned_quantity', '4.000');
        $this->postJson('/api/v1/outbound-tasks/generate', ['warehouse_id' => $warehouse->id])
            ->assertOk()
            ->assertJsonPath('data.created_count', 0);
        $this->assertDatabaseCount('outbound_tasks', 2);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $actor->id,
            'action' => 'outbound.task.create',
            'target_type' => 'outbound_task',
            'target_id' => $taskId,
        ]);

        Sanctum::actingAs($this->userWithPermissions(['outbound.task.view'], []));
        $this->getJson('/api/v1/outbound-tasks/'.$taskId)->assertForbidden();
        $this->getJson('/api/v1/outbound-tasks')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);

        Sanctum::actingAs($this->userWithPermissions(['outbound.task.view'], [$warehouse->id]));
        $this->postJson('/api/v1/outbound-tasks', [
            'document_line_id' => $second['line']->id,
            'idempotency_key' => 'no-permission-task',
        ])->assertForbidden();
    }

    public function test_wave_preview_creation_candidate_reasons_and_warehouse_scope_api(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $rule = $this->publishOutboundWaveRule([
            'filters' => ['biz_types' => ['sales_outbound']],
        ], $actor);
        $first = $this->makeTask($warehouse, $location, $item, $lot, $actor, '5.000');
        $second = $this->makeTask($warehouse, $location, $item, $lot, $actor, '2.000');
        $excluded = $this->makeTask($warehouse, $location, $item, $lot, $actor, '3.000', [
            'biz_type' => 'return_outbound',
        ]);
        Sanctum::actingAs($actor);

        $this->getJson('/api/v1/outbound-waves/preview?warehouse_id='.$warehouse->id)
            ->assertOk()
            ->assertJsonPath('data.rule_version.version', 1)
            ->assertJsonCount(2, 'data.selected')
            ->assertJsonCount(1, 'data.excluded')
            ->assertJsonPath('data.excluded.0.task_id', $excluded->id)
            ->assertJsonPath('data.excluded.0.reason', '业务类型不在规则范围内');

        $created = $this->postJson('/api/v1/outbound-waves', [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-wave-1',
            'remark' => '早班波次',
        ])->assertCreated()
            ->assertJsonPath('data.wave.status', 'planned')
            ->assertJsonPath('data.wave.picking_strategy', 'by_order')
            ->assertJsonPath('data.wave.task_count', 2)
            ->assertJsonPath('data.wave.planned_quantity', '7.000')
            ->assertJsonPath('data.wave.remark', '早班波次')
            ->assertJsonPath('data.wave.rule_version.id', $rule->id)
            ->assertJsonCount(2, 'data.wave.task_links');
        $waveId = $created->json('data.wave.id');
        $this->assertSame(
            [$first->id, $second->id],
            OutboundTask::query()
                ->where('current_wave_id', $waveId)
                ->orderBy('id')
                ->pluck('id')
                ->map(static fn (mixed $id): int => (int) $id)
                ->all(),
        );
        $this->assertNotEmpty($created->json('data.wave.task_links.0.task.document.doc_no'));

        $this->postJson('/api/v1/outbound-waves', [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-wave-1',
            'remark' => '早班波次',
        ])->assertCreated()->assertJsonPath('data.wave.id', $waveId);
        $this->assertDatabaseCount('outbound_waves', 1);
        $this->assertSame(1, AuditLog::query()->where('action', 'outbound.wave.create')->count());

        $noCandidate = $this->postJson('/api/v1/outbound-waves', [
            'warehouse_id' => $warehouse->id,
            'idempotency_key' => 'api-wave-2',
        ])->assertUnprocessable()
            ->assertJsonPath('message', '没有符合条件的待执行出库任务');
        $candidateReasons = [];

        foreach ($noCandidate->json('errors.candidates') as $candidate) {
            $candidateReasons[(int) $candidate['task_id']] = $candidate['reason'];
        }

        $this->assertSame('业务类型不在规则范围内', $candidateReasons[$excluded->id] ?? null);
        $this->assertSame('已属于其他活动波次', $candidateReasons[$first->id] ?? null);
        $this->assertSame('已属于其他活动波次', $candidateReasons[$second->id] ?? null);

        Sanctum::actingAs($this->userWithPermissions(['outbound.wave.view'], []));

        $this->getJson('/api/v1/outbound-waves')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/outbound-waves/'.$waveId)->assertForbidden();
        $this->getJson('/api/v1/outbound-waves/'.$waveId.'/picking-plan')->assertForbidden();
    }

    public function test_wave_release_and_cancel_api_are_idempotent_and_permission_checked(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $actor);
        $first = $this->makeTask($warehouse, $location, $item, $lot, $actor, '5.000');
        $second = $this->makeTask($warehouse, $location, $item, $lot, $actor, '4.000');
        $wave = app(OutboundWaveService::class)->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'api-release-wave',
        ]);
        Sanctum::actingAs($actor);

        $released = $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/release')
            ->assertOk()
            ->assertJsonPath('data.wave.status', 'released')
            ->assertJsonPath('data.wave.released_by', $actor->id)
            ->assertJsonPath('data.wave.release_snapshot.strategy', 'by_order');
        $releasedAt = $released->json('data.wave.released_at');
        $this->assertSame('released', $first->fresh()->status->value);
        $this->assertSame('released', $second->fresh()->status->value);

        $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/release')
            ->assertOk()
            ->assertJsonPath('data.wave.released_at', $releasedAt);
        $this->assertSame(1, AuditLog::query()->where('action', 'outbound.wave.release')->count());

        $this->getJson('/api/v1/outbound-waves/'.$wave->id.'/picking-plan')
            ->assertOk()
            ->assertJsonPath('data.strategy', 'by_order')
            ->assertJsonPath('data.path_strategy', 'zone_code_then_location_code')
            ->assertJsonPath('data.wave.id', $wave->id)
            ->assertJsonPath('data.overrides', []);
        $this->assertStringContainsString('不代表物理最短路径', (string) $this->getJson('/api/v1/outbound-waves/'.$wave->id.'/picking-plan')
            ->json('data.path_explanation'));

        $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/cancel', ['reason' => '现场改期'])
            ->assertOk()
            ->assertJsonPath('data.wave.status', 'cancelled')
            ->assertJsonPath('data.wave.cancel_reason', '现场改期');
        $this->assertSame('pending', $first->fresh()->status->value);
        $this->assertNull($first->fresh()->current_wave_id);
        $this->assertSame(1, AuditLog::query()->where('action', 'outbound.wave.cancel')->count());

        $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/cancel', ['reason' => '现场改期'])
            ->assertOk();
        $this->assertSame(1, AuditLog::query()->where('action', 'outbound.wave.cancel')->count());

        $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/release')
            ->assertUnprocessable()
            ->assertJsonPath('message', '已取消的波次不能释放');

        Sanctum::actingAs($this->userWithPermissions(['outbound.wave.view'], [$warehouse->id]));
        $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/release')->assertForbidden();

        Sanctum::actingAs($this->userWithPermissions(['outbound.wave.release'], []));
        $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/release')->assertForbidden();
    }

    public function test_wave_release_api_fails_atomically_when_reservation_expired(): void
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
        $wave = app(OutboundWaveService::class)->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'aggregate',
            'idempotency_key' => 'api-expired-wave',
        ]);
        $first['reservation']->update(['expires_at' => now()->subMinute()]);
        Sanctum::actingAs($actor);

        $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/release')
            ->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '有效预占已失效'));

        $this->assertSame('planned', $wave->fresh()->status->value);
        $this->assertNull($wave->fresh()->released_at);
        $this->assertNull($wave->fresh()->release_snapshot);
        $this->assertSame('waved', $firstTask->fresh()->status->value);
        $this->assertSame('waved', $secondTask->fresh()->status->value);
        $this->assertSame(0, AuditLog::query()->where('action', 'outbound.wave.release')->count());
    }

    public function test_picking_plan_and_manual_override_api_records_history_and_validates(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $actor = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $actor);
        $first = $this->makeTask($warehouse, $location, $item, $lot, $actor, '1.000');
        $second = $this->makeTask($warehouse, $location, $item, $lot, $actor, '2.000');
        $wave = app(OutboundWaveService::class)->create($actor, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'api-override-wave',
        ]);
        Sanctum::actingAs($actor);
        $basePlan = $this->getJson('/api/v1/outbound-waves/'.$wave->id.'/picking-plan')->assertOk();
        $baseTaskIds = $this->pathTaskIds($basePlan->json('data.path_suggestion'));
        $selected = array_reverse($baseTaskIds);
        $basePlan->assertJsonPath('data.path_strategy', 'zone_code_then_location_code');

        $decision = $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/overrides', [
            'type' => 'picking_order',
            'selected' => $selected,
            'reason' => '现场优先',
        ])->assertCreated()
            ->assertJsonPath('data.decision.decision_type', 'picking_order')
            ->assertJsonPath('data.decision.override_reason', '现场优先')
            ->assertJsonPath('data.decision.actor_id', $actor->id)
            ->assertJsonPath('data.decision.recommended.task_ids', $baseTaskIds)
            ->assertJsonPath('data.decision.selected.task_ids', $selected);
        $decisionId = $decision->json('data.decision.id');
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $actor->id,
            'action' => 'outbound.wave.override',
            'target_type' => 'outbound_wave_decision',
            'target_id' => $decisionId,
        ]);

        $after = $this->getJson('/api/v1/outbound-waves/'.$wave->id.'/picking-plan')
            ->assertOk()
            ->assertJsonCount(1, 'data.overrides')
            ->assertJsonPath('data.overrides.0.type', 'picking_order')
            ->assertJsonPath('data.overrides.0.override_reason', '现场优先');
        $this->assertSame($selected, $this->pathTaskIds($after->json('data.path_suggestion')));
        $this->assertStringContainsString('已应用人工覆盖', (string) $after->json('data.path_explanation'));

        $lotIds = OutboundTask::query()
            ->whereIn('id', $baseTaskIds)
            ->distinct()
            ->pluck('lot_id')
            ->map(static fn (mixed $id): int => (int) $id)
            ->sort()
            ->values()
            ->all();
        $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/overrides', [
            'type' => 'batch',
            'selected' => array_reverse($lotIds),
            'reason' => '批次顺序调整',
        ])->assertCreated()
            ->assertJsonPath('data.decision.decision_type', 'batch')
            ->assertJsonPath('data.decision.recommended.lot_ids', $lotIds)
            ->assertJsonPath('data.decision.selected.lot_ids', array_reverse($lotIds));

        $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/overrides', [
            'type' => 'picking_order',
            'selected' => [$first->id],
            'reason' => '缺少任务',
        ])->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '拣货顺序必须覆盖当前波次的全部任务'));

        $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/overrides', [
            'type' => 'picking_order',
            'selected' => $selected,
        ])->assertUnprocessable()->assertJsonValidationErrors(['reason']);

        $this->postJson('/api/v1/outbound-waves/'.$wave->id.'/overrides', [
            'type' => 'unsupported',
            'selected' => $selected,
            'reason' => '原因',
        ])->assertUnprocessable()->assertJsonValidationErrors(['type']);

        Sanctum::actingAs($this->userWithPermissions(['outbound.wave.view'], [$warehouse->id]));
        $this->getJson('/api/v1/outbound-waves/'.$wave->id.'/picking-plan?strategy=unsupported')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['strategy']);
    }

    private function makeTask(
        Warehouse $warehouse,
        Location $location,
        Item $item,
        Lot $lot,
        User $actor,
        string $quantity,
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

        return app(OutboundTaskService::class)->createFromDocumentLine($actor, $payload['line']->id);
    }

    /**
     * @param  array<int, array<string, mixed>>  $steps
     * @return list<int>
     */
    private function pathTaskIds(array $steps): array
    {
        $ids = [];

        foreach ($steps as $step) {
            foreach ($step['task_ids'] as $taskId) {
                $ids[] = (int) $taskId;
            }
        }

        return $ids;
    }
}
