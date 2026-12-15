<?php

namespace Tests\Feature\Services;

use App\Ai\Agents\WarehouseAdviceAgent;
use App\Ai\Tools\ReadScenarioContextTool;
use App\Enums\AgentDecisionStatus;
use App\Enums\StrategyType;
use App\Exceptions\BusinessRuleException;
use App\Models\AgentManualItem;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\TransferRoute;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AgentDecisionService;
use App\Services\AgentScenarioService;
use App\Services\OutboundTaskService;
use App\Services\StockService;
use App\Services\TransferPlanPolicyService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Ai;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Tools\Request as ToolRequest;
use RuntimeException;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class AgentDecisionServiceTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    private ?User $adminUser = null;

    public function test_recommendation_scenario_generates_validated_structured_advice_and_audit_record(): void
    {
        $this->configureAgent();
        $warehouse = Warehouse::factory()->create();
        $locationA = Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $locationB = Location::factory()->for($warehouse)->create(['code' => 'B-01']);
        $actor = $this->scenarioActor(['basic.location.view'], $warehouse->id);
        $agent = User::factory()->agent()->create();
        $this->fakeAgent([
            [
                'summary' => '建议优先使用 B-01 库位。',
                'recommendations' => [
                    ['candidate_key' => 'location:'.$locationB->id, 'reason' => 'B-01 为当前可用库位', 'quantity' => null],
                    ['candidate_key' => 'location:'.$locationA->id, 'reason' => 'A-01 作为后续候选', 'quantity' => null],
                ],
                'data_limits' => ['仅基于启用库位数据'],
            ],
        ]);

        $result = app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'agent_id' => $agent->id,
            'parameters' => ['mode' => 'location_inbound'],
        ]);
        $decision = $result['decision'];

        $this->assertFalse($result['replayed']);
        $this->assertSame(AgentDecisionStatus::Completed, $decision->status);
        $this->assertSame(StrategyType::Recommendation, $decision->scenario);
        $this->assertSame($actor->id, $decision->triggered_by);
        $this->assertSame($agent->id, $decision->agent_id);
        $this->assertSame('test-model', $decision->model);
        $this->assertSame('wms-agent-test-v1', $decision->prompt_version);
        $this->assertSame(1, $decision->attempts);
        $this->assertNull($decision->error_code);
        $this->assertNotNull($decision->duration_ms);
        $this->assertSame('location:'.$locationB->id, $decision->suggestion['recommendations'][0]['candidate_key']);
        $this->assertCount(2, $decision->baseline['recommendations']);
        $this->assertSame('location:'.$locationA->id, $decision->baseline['recommendations'][0]['candidate_key']);
        $this->assertSame(2, $decision->context_summary['candidate_count']);
        $this->assertIsArray($decision->usage);
        $this->assertSame([], $decision->tool_calls);
        $this->assertDatabaseCount('agent_decisions', 1);
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('outbound_waves', 0);
        $this->assertDatabaseCount('stock_transactions', 0);
    }

    public function test_batch_recommendation_baseline_and_model_quantities_are_validated(): void
    {
        $this->configureAgent();
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $item = Item::factory()->create();
        $early = Lot::factory()->for($item)->create(['lot_no' => 'EARLY', 'expiry_date' => now()->addDays(10)->toDateString()]);
        $late = Lot::factory()->for($item)->create(['lot_no' => 'LATE', 'expiry_date' => now()->addDays(100)->toDateString()]);
        $stock = app(StockService::class);
        $stock->change($warehouse->id, $location->id, $item->id, $early->id, '5.000');
        $stock->change($warehouse->id, $location->id, $item->id, $late->id, '5.000');
        $actor = $this->scenarioActor(['outbound.order.view'], $warehouse->id);
        $context = app(AgentScenarioService::class)->context($actor, StrategyType::Recommendation, $warehouse->id, [
            'mode' => 'outbound_suggestion',
            'item_id' => $item->id,
            'quantity' => '8.000',
        ]);
        $baseline = $context['baseline'];
        $this->assertCount(2, $baseline['recommendations']);
        $this->assertSame('5.000', $baseline['recommendations'][0]['quantity']);
        $this->assertSame('3.000', $baseline['recommendations'][1]['quantity']);
        $this->fakeAgent([$baseline]);

        $decision = app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => [
                'mode' => 'outbound_suggestion',
                'item_id' => $item->id,
                'quantity' => '8.000',
            ],
        ])['decision'];

        $this->assertSame(AgentDecisionStatus::Completed, $decision->status);
        $this->assertSame('5.000', $decision->suggestion['recommendations'][0]['quantity']);
        $this->assertSame('3.000', $decision->suggestion['recommendations'][1]['quantity']);
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertDatabaseCount('stock_transactions', 2);
        $this->assertDatabaseCount('documents', 0);

        $this->configureAgent(['max_attempts' => 1]);
        $this->fakeAgent([[
            'summary' => '数量错误建议',
            'recommendations' => [[
                'candidate_key' => $baseline['recommendations'][0]['candidate_key'],
                'reason' => '超过可分配量',
                'quantity' => '6.000',
            ]],
            'data_limits' => ['测试越界'],
        ]]);
        $fallback = app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => [
                'mode' => 'outbound_suggestion',
                'item_id' => $item->id,
                'quantity' => '8.000',
            ],
        ])['decision'];
        $this->assertSame(AgentDecisionStatus::Fallback, $fallback->status);
        $this->assertSame('business_conflict', $fallback->error_code);
        $this->assertNull($fallback->suggestion);
    }

    public function test_inbound_aggregation_wave_and_transfer_scenarios_record_versions_and_do_not_write_business_objects(): void
    {
        $this->configureAgent();
        $admin = $this->admin();

        // Inbound aggregation scenario.
        $inboundWarehouse = Warehouse::factory()->create();
        $inboundLocation = Location::factory()->for($inboundWarehouse)->create();
        $inboundItem = Item::factory()->create();
        $inboundLot = Lot::factory()->for($inboundItem)->create();
        $this->publishInboundTaskRule([], $admin);
        $this->approvedInboundLine($inboundWarehouse, $inboundItem, $inboundLot, $inboundLocation, '6.000');
        $inboundActor = $this->scenarioActor(['inbound.task.view'], $inboundWarehouse->id);
        $inboundContext = app(AgentScenarioService::class)->context(
            $inboundActor,
            StrategyType::InboundAggregation,
            $inboundWarehouse->id,
            [],
        );
        $this->fakeAgent([$inboundContext['baseline']]);
        $inboundDecision = app(AgentDecisionService::class)->generate($inboundActor, [
            'scenario' => 'inbound_aggregation',
            'warehouse_id' => $inboundWarehouse->id,
        ])['decision'];
        $this->assertSame(AgentDecisionStatus::Completed, $inboundDecision->status);
        $this->assertSame('group:', substr($inboundDecision->suggestion['recommendations'][0]['candidate_key'], 0, 6));
        $this->assertSame('6.000', $inboundDecision->suggestion['recommendations'][0]['quantity']);
        $this->assertNotNull($inboundDecision->context_summary['legacy_version']['rule_version_id']);
        $this->assertDatabaseCount('inbound_tasks', 0);

        // Outbound wave scenario.
        $waveWarehouse = Warehouse::factory()->create();
        $waveLocation = Location::factory()->for($waveWarehouse)->create();
        $waveItem = Item::factory()->create();
        $waveLot = Lot::factory()->for($waveItem)->create();
        $this->publishOutboundWaveRule([], $admin);
        $linePayload = $this->reservedOutboundLine($waveWarehouse, $waveItem, $waveLot, $waveLocation, '5.000', $admin);
        $task = app(OutboundTaskService::class)->createFromDocumentLine($admin, $linePayload['line']->id);
        $waveActor = $this->scenarioActor(['outbound.wave.view'], $waveWarehouse->id);
        $waveContext = app(AgentScenarioService::class)->context(
            $waveActor,
            StrategyType::OutboundWave,
            $waveWarehouse->id,
            [],
        );
        $this->fakeAgent([$waveContext['baseline']]);
        $waveDecision = app(AgentDecisionService::class)->generate($waveActor, [
            'scenario' => 'outbound_wave',
            'warehouse_id' => $waveWarehouse->id,
        ])['decision'];
        $this->assertSame(AgentDecisionStatus::Completed, $waveDecision->status);
        $this->assertSame('task:'.$task->id, $waveDecision->suggestion['recommendations'][0]['candidate_key']);
        $this->assertNotNull($waveDecision->context_summary['legacy_version']['rule_version_id']);
        $this->assertDatabaseCount('outbound_waves', 0);

        // Cross warehouse planning scenario.
        $target = Warehouse::factory()->create();
        $source = Warehouse::factory()->create();
        $targetLocation = Location::factory()->for($target)->create();
        $sourceLocation = Location::factory()->for($source)->create();
        $this->assertNotNull($targetLocation);
        $transferItem = Item::factory()->create();
        $transferLot = Lot::factory()->for($transferItem)->create();
        $stock = app(StockService::class);
        $stock->change($source->id, $sourceLocation->id, $transferItem->id, $transferLot->id, '10.000');
        TransferRoute::factory()->create([
            'source_warehouse_id' => $source->id,
            'target_warehouse_id' => $target->id,
            'cost_per_unit' => '1.000',
            'distance_km' => '10.000',
        ]);
        $policy = app(TransferPlanPolicyService::class)->publish($admin, [
            'cost_weight' => '1.000',
            'distance_weight' => '0.000',
            'max_sources_per_item' => null,
        ]);
        $transferActor = $this->userWithPermissions(
            ['agent.decision.run', 'stock.transfer.plan.view'],
            [$target->id, $source->id],
        );
        $transferContext = app(AgentScenarioService::class)->context(
            $transferActor,
            StrategyType::CrossWarehousePlanning,
            $target->id,
            ['demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $transferItem->id,
                'quantity' => '8.000',
            ]]],
        );
        $this->assertSame('8.000', $transferContext['baseline']['recommendations'][0]['quantity']);
        $this->fakeAgent([$transferContext['baseline']]);
        $transferDecision = app(AgentDecisionService::class)->generate($transferActor, [
            'scenario' => 'cross_warehouse_planning',
            'warehouse_id' => $target->id,
            'parameters' => ['demands' => [[
                'target_warehouse_id' => $target->id,
                'item_id' => $transferItem->id,
                'quantity' => '8.000',
            ]]],
        ])['decision'];
        $this->assertSame(AgentDecisionStatus::Completed, $transferDecision->status);
        $this->assertSame($source->id, $transferDecision->suggestion['recommendations'][0]['source_warehouse_id']);
        $this->assertSame('8.000', $transferDecision->suggestion['recommendations'][0]['quantity']);
        $this->assertSame($policy->id, $transferDecision->context_summary['legacy_version']['policy_version_id']);
        $this->assertDatabaseCount('transfer_plans', 0);
        $this->assertDatabaseCount('transfer_plan_documents', 0);
    }

    public function test_invalid_output_is_retried_then_falls_back_to_rule_or_manual_without_side_effects(): void
    {
        $this->configureAgent(['max_attempts' => 2, 'fallback_mode' => 'rule']);
        $warehouse = Warehouse::factory()->create();
        Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $actor = $this->scenarioActor(['basic.location.view'], $warehouse->id);
        $calls = 0;
        $this->fakeAgentClosure(function () use (&$calls): mixed {
            $calls++;

            return $calls === 1
                ? 'not-json'
                : ['summary' => '缺少 data_limits', 'recommendations' => []];
        });

        $fallback = app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])['decision'];

        $this->assertSame(AgentDecisionStatus::Fallback, $fallback->status);
        $this->assertSame('invalid_output', $fallback->error_code);
        $this->assertSame(2, $fallback->attempts);
        $this->assertSame(2, $calls);
        $this->assertNull($fallback->suggestion);
        $this->assertNotEmpty($fallback->baseline['recommendations']);
        $this->assertNotEmpty($fallback->validation_errors);
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertDatabaseCount('stock_transactions', 0);
        $this->assertDatabaseCount('agent_manual_items', 1);
        $fallbackManual = AgentManualItem::query()->firstOrFail();
        $this->assertSame('open', $fallbackManual->status);
        $this->assertSame($fallback->id, $fallbackManual->agent_decision_id);
        $this->assertNull($fallbackManual->agent_command_id);
        $this->assertSame('agent_decision:recommendation', $fallbackManual->action);
        $this->assertSame('invalid_output', $fallbackManual->error_code);
        $this->assertSame(2, $fallbackManual->attempts);
        $this->assertSame($fallback->id, $fallbackManual->context['decision_id']);

        $this->configureAgent(['max_attempts' => 1, 'fallback_mode' => 'manual']);
        $this->fakeAgent(['invalid']);
        $manual = app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])['decision'];
        $this->assertSame(AgentDecisionStatus::Manual, $manual->status);
        $this->assertSame('invalid_output', $manual->error_code);
        $this->assertNull($manual->suggestion);
        $this->assertNotEmpty($manual->baseline['recommendations']);
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('agent_manual_items', 2);
        $this->assertDatabaseHas('agent_manual_items', [
            'agent_decision_id' => $manual->id,
            'status' => 'open',
            'error_code' => 'invalid_output',
            'attempts' => 1,
        ]);

        $this->configureAgent(['max_attempts' => 2, 'fallback_mode' => 'rule']);
        $valid = [
            'summary' => '第二次有效',
            'recommendations' => [[
                'candidate_key' => 'location:'.Location::query()->where('warehouse_id', $warehouse->id)->value('id'),
                'reason' => '有效候选',
                'quantity' => null,
            ]],
            'data_limits' => ['样例'],
        ];
        $retryCalls = 0;
        $this->fakeAgentClosure(function () use (&$retryCalls, $valid): mixed {
            $retryCalls++;

            return $retryCalls === 1 ? ['summary' => '坏输出'] : $valid;
        });
        $completed = app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])['decision'];
        $this->assertSame(AgentDecisionStatus::Completed, $completed->status);
        $this->assertSame(2, $completed->attempts);
        $this->assertSame(2, $retryCalls);
        $this->assertNull($completed->error_code);
    }

    public function test_transient_timeout_and_rate_limit_are_retried_and_fallback_when_exhausted(): void
    {
        $this->configureAgent(['max_attempts' => 2, 'fallback_mode' => 'rule']);
        $warehouse = Warehouse::factory()->create();
        Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $actor = $this->scenarioActor(['basic.location.view'], $warehouse->id);
        $valid = [
            'summary' => '重试成功',
            'recommendations' => [[
                'candidate_key' => 'location:'.Location::query()->where('warehouse_id', $warehouse->id)->value('id'),
                'reason' => '有效候选',
                'quantity' => null,
            ]],
            'data_limits' => ['样例'],
        ];
        $calls = 0;
        $this->fakeAgentClosure(function () use (&$calls, $valid): mixed {
            $calls++;

            if ($calls === 1) {
                throw ProviderConnectionException::forProvider('openai');
            }

            return $valid;
        });
        $retried = app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])['decision'];
        $this->assertSame(AgentDecisionStatus::Completed, $retried->status);
        $this->assertSame(2, $retried->attempts);
        $this->assertSame(2, $calls);
        $this->assertNull($retried->error_code);

        $this->fakeAgentClosure(function (): mixed {
            throw new RuntimeException('provider request timeout');
        });
        $timeout = app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])['decision'];
        $this->assertSame(AgentDecisionStatus::Fallback, $timeout->status);
        $this->assertSame('timeout', $timeout->error_code);
        $this->assertSame(2, $timeout->attempts);
        $this->assertNotEmpty($timeout->baseline['recommendations']);

        $this->configureAgent(['max_attempts' => 2, 'fallback_mode' => 'manual']);
        $this->fakeAgentClosure(function (): mixed {
            throw RateLimitedException::forProvider('openai', 429);
        });
        $limited = app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])['decision'];
        $this->assertSame(AgentDecisionStatus::Manual, $limited->status);
        $this->assertSame('rate_limited', $limited->error_code);
        $this->assertSame(2, $limited->attempts);
        $this->assertNull($limited->suggestion);
    }

    public function test_permission_denial_and_unauthorized_warehouse_never_call_model_or_write_decision(): void
    {
        $this->configureAgent();
        $warehouse = Warehouse::factory()->create();
        $otherWarehouse = Warehouse::factory()->create();
        $calls = 0;
        $this->fakeAgentClosure(function () use (&$calls): mixed {
            $calls++;

            return [];
        });

        $noScenarioPermission = $this->userWithPermissions(['agent.decision.run'], [$warehouse->id]);
        $this->assertDenied(fn () => app(AgentDecisionService::class)->generate($noScenarioPermission, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ]));

        $wrongWarehouse = $this->scenarioActor(['basic.location.view'], $otherWarehouse->id);
        $this->assertDenied(fn () => app(AgentDecisionService::class)->generate($wrongWarehouse, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ]));

        $noRun = $this->userWithPermissions(['basic.location.view'], [$warehouse->id]);
        $this->assertDenied(fn () => app(AgentDecisionService::class)->generate($noRun, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ]));

        $actor = $this->scenarioActor(['basic.location.view'], $warehouse->id);
        $nonAgent = User::factory()->create();
        $this->assertDenied(fn () => app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'agent_id' => $nonAgent->id,
            'parameters' => ['mode' => 'location_inbound'],
        ]));

        $this->assertSame(0, $calls);
        $this->assertDatabaseCount('agent_decisions', 0);
        $this->assertDatabaseCount('documents', 0);
    }

    public function test_state_change_during_model_call_is_detected_and_falls_back_to_latest_baseline(): void
    {
        $this->configureAgent(['max_attempts' => 1, 'fallback_mode' => 'rule']);
        $warehouse = Warehouse::factory()->create();
        $locationA = Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $locationB = Location::factory()->for($warehouse)->create(['code' => 'B-01']);
        $actor = $this->scenarioActor(['basic.location.view'], $warehouse->id);
        $this->fakeAgentClosure(function () use ($locationB): mixed {
            Location::query()->whereKey($locationB->id)->update(['is_active' => false]);

            return [
                'summary' => '使用已被停用的库位',
                'recommendations' => [[
                    'candidate_key' => 'location:'.$locationB->id,
                    'reason' => '原上下文可用',
                    'quantity' => null,
                ]],
                'data_limits' => ['旧状态样例'],
            ];
        });

        $decision = app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])['decision'];

        $this->assertSame(AgentDecisionStatus::Fallback, $decision->status);
        $this->assertSame('business_conflict', $decision->error_code);
        $this->assertStringContainsString('发生变化', (string) $decision->error_message);
        $this->assertNull($decision->suggestion);
        $this->assertSame(['location:'.$locationA->id], array_column(
            $decision->baseline['recommendations'],
            'candidate_key',
        ));
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('stock_transactions', 0);
    }

    public function test_idempotency_replay_skips_model_and_conflicting_request_is_rejected(): void
    {
        $this->configureAgent();
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $actor = $this->scenarioActor(['basic.location.view'], $warehouse->id);
        $calls = 0;
        $this->fakeAgentClosure(function () use (&$calls, $location): mixed {
            $calls++;

            return [
                'summary' => '建议',
                'recommendations' => [[
                    'candidate_key' => 'location:'.$location->id,
                    'reason' => '可用',
                    'quantity' => null,
                ]],
                'data_limits' => ['样例'],
            ];
        });
        $payload = [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
            'idempotency_key' => 'agent-idempotent-1',
        ];
        $first = app(AgentDecisionService::class)->generate($actor, $payload);
        $second = app(AgentDecisionService::class)->generate($actor, $payload);

        $this->assertFalse($first['replayed']);
        $this->assertTrue($second['replayed']);
        $this->assertSame($first['decision']->id, $second['decision']->id);
        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('agent_decisions', 1);

        try {
            app(AgentDecisionService::class)->generate($actor, [
                ...$payload,
                'parameters' => ['mode' => 'location_inbound', 'item_id' => 999],
            ]);
            $this->fail('相同幂等键不同参数应被拒绝');
        } catch (BusinessRuleException|AuthorizationException $exception) {
            $this->assertTrue(true);
        }
        $this->assertDatabaseCount('agent_decisions', 1);
    }

    public function test_human_override_records_selection_and_preserves_original_suggestion(): void
    {
        $this->configureAgent();
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $actor = $this->scenarioActor(['basic.location.view'], $warehouse->id);
        $this->fakeAgent([[
            'summary' => '模型建议',
            'recommendations' => [[
                'candidate_key' => 'location:'.$location->id,
                'reason' => '可用',
                'quantity' => null,
            ]],
            'data_limits' => ['样例'],
        ]]);
        $decision = app(AgentDecisionService::class)->generate($actor, [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])['decision'];
        $originalSuggestion = $decision->suggestion;
        $operator = $this->scenarioActor(['basic.location.view'], $warehouse->id, ['agent.decision.override']);
        $overridden = app(AgentDecisionService::class)->override($operator, $decision, [
            'selected' => [['candidate_key' => 'location:'.$location->id, 'quantity' => null]],
            'reason' => '现场确认',
        ]);

        $this->assertSame($operator->id, $overridden->overridden_by);
        $this->assertNotNull($overridden->overridden_at);
        $this->assertSame('现场确认', $overridden->override['reason']);
        $this->assertSame($originalSuggestion, $overridden->suggestion);
        $this->assertSame($decision->baseline, $overridden->baseline);
        $this->assertDatabaseCount('documents', 0);

        $unauthorized = $this->scenarioActor(['basic.location.view'], $warehouse->id);

        try {
            app(AgentDecisionService::class)->override($unauthorized, $overridden, [
                'selected' => [],
                'reason' => '无权覆盖',
            ]);
            $this->fail('缺少覆盖权限应被拒绝');
        } catch (AuthorizationException) {
            $this->assertSame('现场确认', $overridden->fresh()->override['reason']);
        }

        $otherWarehouse = Warehouse::factory()->create();
        $wrongScope = $this->scenarioActor(
            ['basic.location.view'],
            $otherWarehouse->id,
            ['agent.decision.override'],
        );

        try {
            app(AgentDecisionService::class)->override($wrongScope, $overridden, [
                'selected' => [],
                'reason' => '跨仓覆盖',
            ]);
            $this->fail('跨仓库范围不能覆盖');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    public function test_read_only_scenario_tool_returns_current_context_without_writes(): void
    {
        $this->configureAgent();
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $actor = $this->scenarioActor(['basic.location.view'], $warehouse->id);
        $tool = new ReadScenarioContextTool(
            app(AgentScenarioService::class),
            $actor,
            StrategyType::Recommendation,
            $warehouse->id,
            ['mode' => 'location_inbound'],
        );
        $payload = json_decode((string) $tool->handle(new ToolRequest(['scope' => 'candidates'])), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['location:'.$location->id], array_column($payload['candidates'], 'candidate_key'));
        $this->assertArrayNotHasKey('baseline', $payload);
        $this->assertDatabaseCount('agent_decisions', 0);
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('outbound_waves', 0);
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertDatabaseCount('stock_transactions', 0);

        $deniedActor = $this->userWithPermissions(['agent.decision.run'], [$warehouse->id]);
        $deniedTool = new ReadScenarioContextTool(
            app(AgentScenarioService::class),
            $deniedActor,
            StrategyType::Recommendation,
            $warehouse->id,
            ['mode' => 'location_inbound'],
        );

        try {
            $deniedTool->handle(new ToolRequest(['scope' => 'all']));
            $this->fail('缺少场景权限时只读工具应拒绝');
        } catch (AuthorizationException) {
            $this->assertDatabaseCount('agent_decisions', 0);
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function configureAgent(array $overrides = []): void
    {
        $normalized = [];

        foreach ($overrides as $key => $value) {
            $normalized[str_starts_with((string) $key, 'agent.') ? $key : 'agent.'.$key] = $value;
        }

        config(array_replace([
            'agent.provider' => 'openai',
            'agent.model' => 'test-model',
            'agent.timeout_seconds' => 5,
            'agent.max_attempts' => 2,
            'agent.retry_backoff_ms' => 0,
            'agent.fallback_mode' => 'rule',
            'agent.prompt_version' => 'wms-agent-test-v1',
            'agent.max_candidates' => 50,
            'agent.rate_limit_per_minute' => 30,
        ], $normalized));
    }

    /**
     * @param  array<int, mixed>  $responses
     */
    private function fakeAgent(array $responses): void
    {
        Ai::fakeAgent(WarehouseAdviceAgent::class, $responses)->preventStrayPrompts();
    }

    private function fakeAgentClosure(callable $callback): void
    {
        Ai::fakeAgent(WarehouseAdviceAgent::class, $callback)->preventStrayPrompts();
    }

    /**
     * @param  list<string>  $permissions
     * @param  list<string>  $extraPermissions
     */
    private function scenarioActor(array $permissions, int $warehouseId, array $extraPermissions = []): User
    {
        return $this->userWithPermissions(
            array_values(array_unique([
                'agent.decision.run',
                ...$permissions,
                ...$extraPermissions,
            ])),
            [$warehouseId],
        );
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function assertDenied(callable $callback): void
    {
        try {
            $callback();
            $this->fail('应拒绝未授权请求');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
    }

    private function admin(): User
    {
        return $this->adminUser ??= $this->superAdmin();
    }
}
