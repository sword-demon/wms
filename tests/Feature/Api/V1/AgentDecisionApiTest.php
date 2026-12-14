<?php

namespace Tests\Feature\Api\V1;

use App\Ai\Agents\WarehouseAdviceAgent;
use App\Enums\StrategyType;
use App\Models\AuditLog;
use App\Models\CustomStrategyVersion;
use App\Models\Location;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\CustomStrategyService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\Ai;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class AgentDecisionApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_agent_decision_api_generates_audits_filters_replays_and_records_override(): void
    {
        $this->configureAgent();
        $warehouse = Warehouse::factory()->create();
        $locationA = Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $locationB = Location::factory()->for($warehouse)->create(['code' => 'B-01']);
        $agent = User::factory()->agent()->create();
        $actor = $this->scenarioActor(
            ['basic.location.view'],
            $warehouse->id,
            ['agent.decision.view', 'agent.decision.override'],
        );
        $strategy = $this->publishRecommendationStrategy();
        $calls = 0;
        $this->fakeAgentClosure(function () use (&$calls, $locationA, $locationB): mixed {
            $calls++;

            return [
                'summary' => '优先使用 B-01。',
                'recommendations' => [
                    ['candidate_key' => 'location:'.$locationB->id, 'reason' => 'B-01 当前可用', 'quantity' => null],
                    ['candidate_key' => 'location:'.$locationA->id, 'reason' => 'A-01 备用', 'quantity' => null],
                ],
                'data_limits' => ['仅使用启用库位与当前策略'],
            ];
        });
        Sanctum::actingAs($actor);
        $payload = [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'agent_id' => $agent->id,
            'parameters' => ['mode' => 'location_inbound'],
            'idempotency_key' => 'api-agent-decision-1',
        ];
        $created = $this->postJson('/api/v1/agent-decisions', $payload)
            ->assertCreated()
            ->assertJsonPath('data.replayed', false)
            ->assertJsonPath('data.decision.status', 'completed')
            ->assertJsonPath('data.decision.triggered_by', $actor->id)
            ->assertJsonPath('data.decision.agent_id', $agent->id)
            ->assertJsonPath('data.decision.model', 'test-model')
            ->assertJsonPath('data.decision.prompt_version', 'wms-agent-test-v1')
            ->assertJsonPath('data.decision.strategy_version_id', $strategy->id)
            ->assertJsonPath('data.decision.result.recommendations.0.candidate_key', 'location:'.$locationB->id)
            ->assertJsonPath('data.decision.agent.id', $agent->id)
            ->assertJsonPath('data.decision.strategy_version.id', $strategy->id);
        $decisionId = $created->json('data.decision.id');
        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('agent_decisions', 1);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $actor->id,
            'action' => 'agent.decision.generate',
            'target_type' => 'agent_decision',
            'target_id' => $decisionId,
        ]);
        $this->assertDatabaseCount('documents', 0);
        $this->assertDatabaseCount('outbound_waves', 0);
        $this->assertDatabaseCount('stock_reservations', 0);
        $this->assertDatabaseCount('stock_transactions', 0);

        $this->postJson('/api/v1/agent-decisions', $payload)
            ->assertOk()
            ->assertJsonPath('data.replayed', true)
            ->assertJsonPath('data.decision.id', $decisionId);
        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('agent_decisions', 1);
        $this->assertSame(1, AuditLog::query()
            ->where('action', 'agent.decision.generate')
            ->where('target_id', $decisionId)
            ->count());

        $filters = http_build_query([
            'agent_id' => $agent->id,
            'warehouse_id' => $warehouse->id,
            'scenario' => 'recommendation',
            'status' => 'completed',
            'model' => 'test-model',
            'strategy_version_id' => $strategy->id,
            'triggered_by' => $actor->id,
        ]);
        $this->getJson('/api/v1/agent-decisions?'.$filters)
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $decisionId)
            ->assertJsonPath('data.0.scenario', 'recommendation');
        $this->getJson('/api/v1/agent-decisions?model=other-model')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/agent-decisions?scenario=outbound_wave')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
        $this->getJson('/api/v1/agent-decisions?overridden=0')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);
        $this->getJson("/api/v1/agent-decisions/{$decisionId}")
            ->assertOk()
            ->assertJsonPath('data.decision.id', $decisionId)
            ->assertJsonPath('data.decision.strategy_version.id', $strategy->id)
            ->assertJsonPath('data.decision.baseline.recommendations.0.candidate_key', 'location:'.$locationB->id);

        $this->postJson("/api/v1/agent-decisions/{$decisionId}/override", [
            'selected' => [['candidate_key' => 'location:'.$locationA->id, 'quantity' => null]],
            'reason' => '现场确认改选 A-01',
        ])->assertOk()
            ->assertJsonPath('data.decision.overridden_by', $actor->id)
            ->assertJsonPath('data.decision.override.reason', '现场确认改选 A-01')
            ->assertJsonPath('data.decision.override.selected.0.candidate_key', 'location:'.$locationA->id)
            ->assertJsonPath('data.decision.suggestion.recommendations.0.candidate_key', 'location:'.$locationB->id);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $actor->id,
            'action' => 'agent.decision.override',
            'target_type' => 'agent_decision',
            'target_id' => $decisionId,
        ]);
        $this->getJson('/api/v1/agent-decisions?overridden=1')
            ->assertOk()
            ->assertJsonPath('meta.total', 1);

        $viewer = $this->userWithPermissions(['agent.decision.view'], [$warehouse->id]);
        Sanctum::actingAs($viewer);
        $this->postJson("/api/v1/agent-decisions/{$decisionId}/override", [
            'selected' => [],
            'reason' => '无权覆盖',
        ])->assertForbidden();

        $otherWarehouse = Warehouse::factory()->create();
        $scoped = $this->userWithPermissions(
            ['agent.decision.view', 'agent.decision.override'],
            [$otherWarehouse->id],
        );
        Sanctum::actingAs($scoped);
        $this->getJson("/api/v1/agent-decisions/{$decisionId}")->assertForbidden();
        $this->postJson("/api/v1/agent-decisions/{$decisionId}/override", [
            'selected' => [],
            'reason' => '跨仓覆盖',
        ])->assertForbidden();
        $this->getJson('/api/v1/agent-decisions')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_agent_decision_api_falls_back_or_goes_manual_without_business_side_effects(): void
    {
        $this->configureAgent(['max_attempts' => 2, 'fallback_mode' => 'rule']);
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $actor = $this->scenarioActor(['basic.location.view'], $warehouse->id, ['agent.decision.view']);
        $calls = 0;
        $this->fakeAgentClosure(function () use (&$calls): mixed {
            $calls++;

            return $calls === 1
                ? 'invalid text'
                : ['summary' => '缺字段', 'recommendations' => []];
        });
        Sanctum::actingAs($actor);
        $fallback = $this->postJson('/api/v1/agent-decisions', [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])->assertCreated()
            ->assertJsonPath('data.decision.status', 'fallback')
            ->assertJsonPath('data.decision.error_code', 'invalid_output')
            ->assertJsonPath('data.decision.attempts', 2)
            ->assertJsonPath('data.decision.suggestion', null)
            ->assertJsonPath('data.decision.result.recommendations.0.candidate_key', 'location:'.$location->id);
        $this->assertNotEmpty($fallback->json('data.decision.validation_errors'));
        $this->assertSame(2, $calls);
        $this->assertDatabaseCount('agent_decisions', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'agent.decision.generate']);

        $this->configureAgent(['max_attempts' => 1, 'fallback_mode' => 'manual']);
        $this->fakeAgentClosure(function (): mixed {
            throw ProviderConnectionException::forProvider('openai');
        });
        $this->postJson('/api/v1/agent-decisions', [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])->assertCreated()
            ->assertJsonPath('data.decision.status', 'manual')
            ->assertJsonPath('data.decision.error_code', 'provider_unavailable')
            ->assertJsonPath('data.decision.attempts', 1)
            ->assertJsonPath('data.decision.result', null)
            ->assertJsonPath('data.decision.baseline.recommendations.0.candidate_key', 'location:'.$location->id);
        $this->assertDatabaseCount('agent_decisions', 2);

        foreach ([
            'documents',
            'inbound_tasks',
            'outbound_waves',
            'transfer_plans',
            'stock_reservations',
            'stock_balances',
            'stock_transactions',
        ] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_agent_decision_api_permission_denial_rate_limit_and_agent_identity_checks(): void
    {
        $this->configureAgent(['rate_limit_per_minute' => 1]);
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $otherWarehouse = Warehouse::factory()->create();
        $valid = [
            'summary' => '建议',
            'recommendations' => [[
                'candidate_key' => 'location:'.$location->id,
                'reason' => '可用',
                'quantity' => null,
            ]],
            'data_limits' => ['样例'],
        ];
        $calls = 0;
        $this->fakeAgentClosure(function () use (&$calls, $valid): mixed {
            $calls++;

            return $valid;
        });
        $noPermission = $this->userWithPermissions([], [$warehouse->id]);
        Sanctum::actingAs($noPermission);
        $this->postJson('/api/v1/agent-decisions', [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])->assertForbidden();
        $this->getJson('/api/v1/agent-decisions')->assertForbidden();

        $wrongWarehouse = $this->scenarioActor(['basic.location.view'], $otherWarehouse->id);
        Sanctum::actingAs($wrongWarehouse);
        $this->postJson('/api/v1/agent-decisions', [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])->assertForbidden();

        $identityActor = $this->scenarioActor(['basic.location.view'], $warehouse->id, ['agent.decision.view']);
        Sanctum::actingAs($identityActor);
        $nonAgent = User::factory()->create();
        $this->postJson('/api/v1/agent-decisions', [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'agent_id' => $nonAgent->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])->assertForbidden();
        $this->assertSame(0, $calls);
        $this->assertDatabaseCount('agent_decisions', 0);

        $actor = $this->scenarioActor(['basic.location.view'], $warehouse->id, ['agent.decision.view']);
        Sanctum::actingAs($actor);
        $this->postJson('/api/v1/agent-decisions', [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])->assertCreated();
        $this->assertSame(1, $calls);
        $this->postJson('/api/v1/agent-decisions', [
            'scenario' => 'recommendation',
            'warehouse_id' => $warehouse->id,
            'parameters' => ['mode' => 'location_inbound'],
        ])->assertTooManyRequests();
        $this->assertSame(1, $calls);
        $this->assertDatabaseCount('agent_decisions', 1);
        $this->assertSame(1, AuditLog::query()->where('action', 'agent.decision.generate')->count());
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

    private function publishRecommendationStrategy(): CustomStrategyVersion
    {
        $manager = $this->userWithPermissions(['system.strategy.view', 'system.strategy.manage']);
        $service = app(CustomStrategyService::class);
        $draft = $service->createDraft($manager, StrategyType::Recommendation, [
            'sorts' => [['field' => 'location_code', 'direction' => 'desc']],
        ]);

        return $service->publish($manager, $draft);
    }
}
