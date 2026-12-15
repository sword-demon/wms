<?php

namespace Tests\Feature\Services;

use App\Enums\StrategyType;
use App\Enums\StrategyVersionStatus;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\StrategyRuntimeException;
use App\Models\CustomStrategyVersion;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\TransferRoute;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CustomStrategyEngine;
use App\Services\CustomStrategyService;
use App\Services\InboundTaskService;
use App\Services\OutboundTaskService;
use App\Services\OutboundWaveService;
use App\Services\StockService;
use App\Services\TransferPlanPolicyService;
use App\Services\TransferPlanService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class CustomStrategyServiceTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    private ?User $adminUser = null;

    public function test_engine_rejects_unknown_fields_operators_values_and_complexity_overruns(): void
    {
        $engine = app(CustomStrategyEngine::class);
        $this->assertInvalid($engine, StrategyType::Recommendation, ['expression' => 'system("id")'], '不支持的字段');
        $this->assertInvalid($engine, StrategyType::Recommendation, ['filters' => 'system("id")'], '筛选条件必须是对象');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'filters' => ['all' => [['field' => 'php.system', 'operator' => 'eq', 'value' => 1]]],
        ], '不支持的字段');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'filters' => ['all' => [['field' => 'available_quantity', 'operator' => 'eval', 'value' => 1]]],
        ], '操作符');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'filters' => ['all' => [['field' => 'location_code', 'operator' => 'gt', 'value' => 'A']]],
        ], '操作符');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'filters' => ['all' => [['field' => 'is_active', 'operator' => 'eq', 'value' => 'yes']]],
        ], '布尔');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'sorts' => [['field' => 'available_quantity; DROP TABLE users', 'direction' => 'asc']],
        ], '排序字段不受支持');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'sorts' => [['field' => 'location_id', 'direction' => 'sideways']],
        ], '排序方向');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'weights' => [['field' => 'location_code', 'weight' => 1]],
        ], '权重字段不受支持');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'thresholds' => ['max_cpu' => 10],
        ], '阈值字段不受支持');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'thresholds' => ['max_candidates' => 99999],
        ], '超出允许范围');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'thresholds' => ['max_candidates' => 'many'],
        ], '必须是数值');

        $node = ['field' => 'available_quantity', 'operator' => 'gte', 'value' => 1];

        for ($i = 0; $i < 6; $i++) {
            $node = ['all' => [$node]];
        }

        $this->assertInvalid($engine, StrategyType::Recommendation, ['filters' => $node], '嵌套深度');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'filters' => ['all' => array_fill(0, 21, ['field' => 'available_quantity', 'operator' => 'gte', 'value' => 1])],
        ], '子条件数量');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'sorts' => array_fill(0, 11, ['field' => 'location_id', 'direction' => 'asc']),
        ], '排序字段数量');
        $this->assertInvalid($engine, StrategyType::OutboundWave, [
            'weights' => array_map(
                static fn (string $field): array => ['field' => $field, 'weight' => 1],
                ['task_id', 'warehouse_id', 'priority', 'planned_quantity', 'item_id', 'lot_id', 'location_id', 'document_id', 'partner_id', 'age_hours', 'current_wave_id'],
            ),
        ], '权重字段数量');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'filters' => ['all' => [[
                'field' => 'available_quantity',
                'operator' => 'in',
                'value' => range(1, 101),
            ]]],
        ], '条件值数组超出预算');
        $this->assertInvalid($engine, StrategyType::Recommendation, [
            'filters' => ['all' => []],
        ], '非空条件数组');
    }

    public function test_engine_evaluates_filters_sorting_weights_thresholds_and_runtime_budgets(): void
    {
        $engine = app(CustomStrategyEngine::class);
        $rules = $engine->normalize(StrategyType::Recommendation, [
            'filters' => [
                'all' => [
                    ['field' => 'context.mode', 'operator' => 'eq', 'value' => 'location_outbound'],
                    ['field' => 'available_quantity', 'operator' => 'gte', 'value' => '4.000'],
                    ['field' => 'location_code', 'operator' => 'starts_with', 'value' => 'A'],
                ],
            ],
            'weights' => [
                ['field' => 'available_quantity', 'weight' => 2],
                ['field' => 'zone_id', 'weight' => -1],
            ],
            'sorts' => [['field' => 'location_code', 'direction' => 'asc']],
            'thresholds' => ['max_candidates' => 1],
        ]);
        $candidates = [
            ['location_id' => 1, 'location_code' => 'A-01', 'available_quantity' => '8.000', 'zone_id' => 1, 'is_active' => true],
            ['location_id' => 2, 'location_code' => 'B-01', 'available_quantity' => '3.000', 'zone_id' => 2, 'is_active' => true],
            ['location_id' => 3, 'location_code' => 'A-02', 'available_quantity' => '5.000', 'zone_id' => 1, 'is_active' => true],
        ];
        $result = $engine->evaluate(
            StrategyType::Recommendation,
            $rules,
            ['mode' => 'location_outbound', 'warehouse_id' => 1],
            $candidates,
        );

        $this->assertSame(3, $result['evaluated_count']);
        $this->assertSame(2, $result['matched_count']);
        $this->assertCount(1, $result['selected']);
        $this->assertSame(0, $result['selected'][0]['index']);
        $this->assertSame(15.0, $result['selected'][0]['score']);
        $this->assertGreaterThanOrEqual(0, $result['duration_ms']);
        $excluded = collect($result['excluded'])->keyBy('index');
        $this->assertStringContainsString('不满足', $excluded[1]['reason']);
        $this->assertStringContainsString('max_candidates', $excluded[2]['reason']);
        $this->assertSame(1, $result['thresholds']['max_candidates']);

        $anyResult = $engine->evaluate(
            StrategyType::Recommendation,
            $engine->normalize(StrategyType::Recommendation, [
                'filters' => ['any' => [
                    ['field' => 'zone_id', 'operator' => 'eq', 'value' => 2],
                    ['field' => 'available_quantity', 'operator' => 'lt', 'value' => '4.000'],
                ]],
                'sorts' => [['field' => 'available_quantity', 'direction' => 'asc']],
            ]),
            [],
            $candidates,
        );
        $this->assertSame([1], array_column($anyResult['selected'], 'index'));

        $inboundResult = $engine->evaluate(
            StrategyType::InboundAggregation,
            $engine->normalize(StrategyType::InboundAggregation, [
                'sorts' => [['field' => 'planned_quantity', 'direction' => 'desc']],
                'thresholds' => ['max_total_quantity' => '7.000'],
            ]),
            [],
            [
                ['warehouse_id' => 1, 'planned_quantity' => '4.000'],
                ['warehouse_id' => 1, 'planned_quantity' => '5.000'],
            ],
        );
        $this->assertSame([1], array_column($inboundResult['selected'], 'index'));
        $this->assertStringContainsString('max_total_quantity', $inboundResult['excluded'][0]['reason']);

        $normalized = $engine->normalize(StrategyType::OutboundWave, [
            'thresholds' => ['max_tasks' => 2, 'max_total_quantity' => '100.5'],
        ]);
        $this->assertSame(2, $normalized['thresholds']['max_tasks']);
        $this->assertSame('100.500', $normalized['thresholds']['max_total_quantity']);

        $weighted = $engine->normalize(StrategyType::Recommendation, [
            'weights' => [['field' => 'available_quantity', 'weight' => '2.500']],
        ]);

        try {
            $engine->evaluate(StrategyType::Recommendation, $weighted, [], [['available_quantity' => 'oops']]);
            $this->fail('运行期非数值权重字段必须抛出策略运行异常');
        } catch (StrategyRuntimeException $exception) {
            $this->assertStringContainsString('不是数值', $exception->getMessage());
        }

        try {
            $engine->evaluate(
                StrategyType::Recommendation,
                $engine->normalize(StrategyType::Recommendation, []),
                [],
                array_fill(0, 1001, ['location_id' => 1]),
            );
            $this->fail('候选数量超出预算必须抛出策略运行异常');
        } catch (StrategyRuntimeException $exception) {
            $this->assertStringContainsString('候选数量', $exception->getMessage());
        }
    }

    public function test_version_lifecycle_rollback_history_and_immutability(): void
    {
        $manager = $this->manager();
        $viewer = $this->userWithPermissions(['system.strategy.view']);
        $service = app(CustomStrategyService::class);
        $draft = $service->createDraft($manager, StrategyType::Recommendation, [
            'sorts' => [['field' => 'location_code', 'direction' => 'desc']],
        ], '首版');

        $this->assertSame(StrategyVersionStatus::Draft, $draft->status);
        $this->assertSame(1, $draft->version);

        try {
            $service->updateDraft($viewer, $draft, ['sorts' => []]);
            $this->fail('只有策略管理权限可以编辑草稿');
        } catch (AuthorizationException) {
            $this->assertSame([['field' => 'location_code', 'direction' => 'desc']], $draft->fresh()->rules['sorts']);
        }

        $updated = $service->updateDraft($manager, $draft, [
            'sorts' => [['field' => 'available_quantity', 'direction' => 'desc']],
            'thresholds' => ['max_candidates' => 2],
        ], '第二稿');
        $published = $service->publish($manager, $updated);

        $this->assertSame(StrategyVersionStatus::Published, $published->status);
        $this->assertSame($manager->id, $published->published_by);
        $this->assertNotNull($published->published_at);
        $this->assertNull($published->previous_version_id);
        $this->assertNotEmpty($published->diff['changes']);
        $this->assertSame($service->latestPublishedId(StrategyType::Recommendation), $published->id);

        try {
            $published->update(['rules' => ['sorts' => []]]);
            $this->fail('已发布策略版本不可修改规则');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('不可修改', $exception->getMessage());
        }

        $secondDraft = $service->createDraft($manager, StrategyType::Recommendation, [
            'sorts' => [['field' => 'location_code', 'direction' => 'asc']],
        ]);
        $secondPublished = $service->publish($manager, $secondDraft);
        $firstAfter = $published->fresh();

        $this->assertSame(2, $secondPublished->version);
        $this->assertSame($published->id, $secondPublished->previous_version_id);
        $this->assertSame(StrategyVersionStatus::Disabled, $firstAfter->status);
        $this->assertSame($manager->id, $firstAfter->disabled_by);
        $this->assertNotNull($firstAfter->disabled_at);
        $this->assertSame([['field' => 'available_quantity', 'direction' => 'desc']], $firstAfter->rules['sorts']);
        $this->assertNotEmpty($secondPublished->diff['changes']);

        $disabled = $service->disable($manager, $secondPublished);
        $this->assertSame(StrategyVersionStatus::Disabled, $disabled->status);
        $this->assertNull($service->latestPublished(StrategyType::Recommendation));

        $rollback = $service->rollback($manager, $published);
        $this->assertSame(StrategyVersionStatus::Published, $rollback->status);
        $this->assertSame(3, $rollback->version);
        $this->assertSame($published->id, $rollback->rollback_of_id);
        $this->assertSame($published->fresh()->rules, $rollback->rules);
        $this->assertSame(2, $rollback->rules['thresholds']['max_candidates']);
        $this->assertSame(StrategyVersionStatus::Disabled, $published->fresh()->status);
        $this->assertSame($rollback->id, $service->latestPublishedId(StrategyType::Recommendation));

        $active = $service->latestPublished(StrategyType::Recommendation);
        $this->assertNotNull($active);

        try {
            $service->rollback($manager, $active);
            $this->fail('回滚到当前生效版本应被拒绝');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('当前生效版本', $exception->getMessage());
        }

        $draftRollback = $service->createDraft($manager, StrategyType::Recommendation, []);

        try {
            $service->rollback($manager, $draftRollback);
            $this->fail('不能回滚到草稿版本');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('草稿', $exception->getMessage());
        }

        $this->assertDatabaseCount('custom_strategy_versions', 4);
    }

    public function test_runtime_invalid_published_strategy_falls_back_to_safe_default(): void
    {
        $manager = $this->manager();
        $service = app(CustomStrategyService::class);
        $invalid = CustomStrategyVersion::factory()->create([
            'strategy_type' => StrategyType::Recommendation,
            'version' => 1,
            'status' => StrategyVersionStatus::Published,
            'created_by' => $manager->id,
            'rules' => [
                'filters' => ['all' => [['field' => 'unknown_field', 'operator' => 'eval', 'value' => 1]]],
                'sorts' => [],
                'weights' => [],
                'thresholds' => [],
            ],
        ]);
        $candidates = [
            ['location_id' => 1, 'location_code' => 'B'],
            ['location_id' => 2, 'location_code' => 'A'],
        ];
        $decision = $service->runtimeDecision(StrategyType::Recommendation, [], $candidates);

        $this->assertTrue($decision['used_default']);
        $this->assertNull($decision['strategy_version_id']);
        $this->assertSame($invalid->id, $decision['attempted_strategy_version_id']);
        $this->assertStringContainsString('不支持', $decision['fallback_reason']);
        $this->assertSame([0, 1], array_column($decision['selected'], 'index'));
        $this->assertSame([], $decision['excluded']);

        try {
            $service->simulate($manager, StrategyType::Recommendation, $invalid->rules, [], $candidates);
            $this->fail('无效策略模拟必须返回校验错误');
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString('不支持', $exception->getMessage());
        }
    }

    public function test_inbound_aggregation_uses_custom_strategy_filter_and_records_version(): void
    {
        $manager = $this->manager();
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $itemSmall = Item::factory()->create();
        $lotSmall = Lot::factory()->for($itemSmall)->create();
        $itemLarge = Item::factory()->create();
        $lotLarge = Lot::factory()->for($itemLarge)->create();
        $this->publishInboundTaskRule([], $this->admin());
        $this->approvedInboundLine($warehouse, $itemSmall, $lotSmall, $location, '4.000');
        $this->approvedInboundLine($warehouse, $itemLarge, $lotLarge, $location, '7.000');
        $version = $this->publish($manager, StrategyType::InboundAggregation, [
            'filters' => ['all' => [
                ['field' => 'planned_quantity', 'operator' => 'gte', 'value' => '5.000'],
            ]],
        ]);
        $actor = $this->userWithPermissions(
            ['inbound.task.view', 'inbound.task.create'],
            [$warehouse->id],
        );
        $service = app(InboundTaskService::class);
        $suggestion = $service->suggest($actor, $warehouse->id);

        $this->assertSame($version->id, $suggestion['strategy_version_id']);
        $this->assertFalse($suggestion['strategy_used_default']);
        $this->assertCount(1, $suggestion['proposed_tasks']);
        $this->assertSame('7.000', $suggestion['proposed_tasks'][0]['planned_quantity']);

        $result = $service->aggregate($actor, $warehouse->id, null, 'custom-inbound-strategy-1');
        $task = $result['tasks']->first();
        $this->assertNotNull($task);
        $this->assertSame($version->id, $result['strategy_version_id']);
        $this->assertSame($version->id, $task->strategy_version_id);
        $this->assertSame('7.000', $task->planned_quantity);
        $this->assertDatabaseCount('inbound_tasks', 1);

        $replay = $service->aggregate($actor, $warehouse->id, null, 'custom-inbound-strategy-1');
        $this->assertTrue($replay['replayed']);
        $this->assertSame($version->id, $replay['strategy_version_id']);
    }

    public function test_outbound_wave_uses_custom_strategy_and_records_version(): void
    {
        $manager = $this->manager();
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $admin = $this->outboundActor($warehouse, ['outbound.wave.rule.manage']);
        $this->publishOutboundWaveRule([], $this->admin());
        $payload = $this->reservedOutboundLine($warehouse, $item, $lot, $location, '5.000', $admin);
        $task = app(OutboundTaskService::class)->createFromDocumentLine($admin, $payload['line']->id);
        $task->update(['priority' => 5]);
        $version = $this->publish($manager, StrategyType::OutboundWave, [
            'filters' => ['all' => [
                ['field' => 'priority', 'operator' => 'gte', 'value' => 3],
            ]],
        ]);
        $service = app(OutboundWaveService::class);
        $preview = $service->preview($admin, $warehouse->id);

        $this->assertSame($version->id, $preview['strategy_version_id']);
        $this->assertFalse($preview['strategy_used_default']);
        $this->assertCount(1, $preview['selected']);
        $this->assertSame($task->id, $preview['selected']->first()->id);

        $wave = $service->create($admin, [
            'warehouse_id' => $warehouse->id,
            'picking_strategy' => 'by_order',
            'idempotency_key' => 'custom-wave-strategy-1',
        ]);
        $this->assertSame($version->id, $wave->strategy_version_id);
        $this->assertSame(1, $wave->task_count);
    }

    public function test_cross_warehouse_planning_uses_custom_ranking_and_records_version(): void
    {
        $manager = $this->manager();
        $target = Warehouse::factory()->create();
        $cheap = Warehouse::factory()->create();
        $large = Warehouse::factory()->create();
        $targetLocation = Location::factory()->for($target)->create();
        $cheapLocation = Location::factory()->for($cheap)->create();
        $largeLocation = Location::factory()->for($large)->create();
        $this->assertNotNull($targetLocation);
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $stock = app(StockService::class);
        $stock->change($cheap->id, $cheapLocation->id, $item->id, $lot->id, '5.000');
        $stock->change($large->id, $largeLocation->id, $item->id, $lot->id, '10.000');
        TransferRoute::factory()->create([
            'source_warehouse_id' => $cheap->id,
            'target_warehouse_id' => $target->id,
            'cost_per_unit' => '1.000',
            'distance_km' => '10.000',
        ]);
        TransferRoute::factory()->create([
            'source_warehouse_id' => $large->id,
            'target_warehouse_id' => $target->id,
            'cost_per_unit' => '2.000',
            'distance_km' => '10.000',
        ]);
        $policy = app(TransferPlanPolicyService::class)->publish($this->admin(), [
            'cost_weight' => '1.000',
            'distance_weight' => '0.000',
            'max_sources_per_item' => null,
        ]);
        $version = $this->publish($manager, StrategyType::CrossWarehousePlanning, [
            'sorts' => [['field' => 'available_quantity', 'direction' => 'desc']],
        ]);
        $planner = $this->userWithPermissions(
            ['stock.transfer.plan.view', 'stock.transfer.plan.create'],
            [$target->id, $cheap->id, $large->id],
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
        $preview = $service->preview($planner, $payload)['result'];
        $demand = $preview['demands'][0];

        $this->assertSame($version->id, $preview['strategy_version_id']);
        $this->assertFalse($preview['strategy_used_default']);
        $this->assertSame([$large->id], array_column($demand['allocations'], 'source_warehouse_id'));
        $this->assertSame('8.000', $demand['allocations'][0]['quantity']);

        $plan = $service->create($planner, [
            ...$payload,
            'idempotency_key' => 'custom-plan-strategy-1',
        ]);
        $this->assertSame($version->id, $plan->strategy_version_id);
        $this->assertSame($version->id, $plan->result['strategy_version_id']);
        $this->assertSame([$large->id], array_column($plan->result['demands'][0]['allocations'], 'source_warehouse_id'));
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function assertInvalid(
        CustomStrategyEngine $engine,
        StrategyType $type,
        array $rules,
        string $expectedMessage,
    ): void {
        try {
            $engine->normalize($type, $rules);
            $this->fail('非法规则应该被拒绝：'.$expectedMessage);
        } catch (BusinessRuleException $exception) {
            $this->assertStringContainsString($expectedMessage, $exception->getMessage());
        }
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    private function publish(User $manager, StrategyType $type, array $rules): CustomStrategyVersion
    {
        $service = app(CustomStrategyService::class);
        $draft = $service->createDraft($manager, $type, $rules);

        return $service->publish($manager, $draft);
    }

    private function manager(): User
    {
        return $this->userWithPermissions(['system.strategy.manage', 'system.strategy.view']);
    }

    private function admin(): User
    {
        return $this->adminUser ??= $this->superAdmin();
    }
}
