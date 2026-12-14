<?php

namespace Tests\Feature\Api\V1;

use App\Enums\StrategyType;
use App\Enums\StrategyVersionStatus;
use App\Models\AuditLog;
use App\Models\CustomStrategyVersion;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\RecommendationDecision;
use App\Models\Warehouse;
use App\Services\CustomStrategyService;
use App\Services\StockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class CustomStrategyApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_strategy_api_lifecycle_permissions_diff_and_audit(): void
    {
        $manager = $this->userWithPermissions([
            'system.strategy.view',
            'system.strategy.manage',
        ]);
        $viewer = $this->userWithPermissions(['system.strategy.view']);
        $service = app(CustomStrategyService::class);
        Sanctum::actingAs($viewer);

        $index = $this->getJson('/api/v1/strategies')->assertOk();
        $this->assertCount(4, $index->json('data.definitions'));
        $this->assertSame(
            ['recommendation', 'inbound_aggregation', 'outbound_wave', 'cross_warehouse_planning'],
            array_column($index->json('data.definitions'), 'type'),
        );
        $recommendationDefinition = $index->json('data.definitions.0');
        $this->assertArrayHasKey('fields', $recommendationDefinition);
        $this->assertArrayHasKey('context_fields', $recommendationDefinition);
        $this->assertArrayHasKey('thresholds', $recommendationDefinition);
        $this->assertArrayHasKey('operators', $recommendationDefinition);
        $this->assertArrayHasKey('limits', $recommendationDefinition);
        $this->assertSame(
            ['filters', 'sorts', 'weights', 'thresholds'],
            array_keys($recommendationDefinition['default_rules']),
        );
        $this->getJson('/api/v1/strategies/recommendation')
            ->assertOk()
            ->assertJsonPath('data.active_version_id', null)
            ->assertJsonCount(0, 'data.versions');

        $this->postJson('/api/v1/strategies/recommendation/drafts', [
            'rules' => ['sorts' => [['field' => 'location_code', 'direction' => 'desc']]],
            'note' => '首版',
        ])->assertForbidden();
        $this->assertDatabaseCount('custom_strategy_versions', 0);

        Sanctum::actingAs($manager);
        $created = $this->postJson('/api/v1/strategies/recommendation/drafts', [
            'rules' => ['sorts' => [['field' => 'location_code', 'direction' => 'desc']]],
            'note' => '首版',
        ])->assertCreated()
            ->assertJsonPath('data.strategy_version.status', 'draft')
            ->assertJsonPath('data.strategy_version.version', 1);
        $firstId = $created->json('data.strategy_version.id');
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'system.strategy.create',
            'target_type' => 'custom_strategy',
            'target_id' => $firstId,
        ]);

        Sanctum::actingAs($viewer);
        $this->putJson("/api/v1/strategies/versions/{$firstId}/draft", [
            'rules' => ['sorts' => []],
        ])->assertForbidden();
        $this->postJson("/api/v1/strategies/versions/{$firstId}/publish")->assertForbidden();
        Sanctum::actingAs($manager);
        $this->putJson("/api/v1/strategies/versions/{$firstId}/draft", [
            'rules' => [
                'sorts' => [['field' => 'available_quantity', 'direction' => 'desc']],
                'thresholds' => ['max_candidates' => 1],
            ],
            'note' => '第二稿',
        ])->assertOk()
            ->assertJsonPath('data.strategy_version.rules.thresholds.max_candidates', 1);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $manager->id,
            'action' => 'system.strategy.update',
        ]);

        $published = $this->postJson("/api/v1/strategies/versions/{$firstId}/publish")
            ->assertOk()
            ->assertJsonPath('data.strategy_version.status', 'published')
            ->assertJsonPath('data.strategy_version.published_by', $manager->id);
        $this->assertNotEmpty($published->json('data.strategy_version.diff.changes'));
        $publishAudit = AuditLog::query()
            ->where('action', 'system.strategy.publish')
            ->where('target_id', $firstId)
            ->sole();
        $this->assertSame($manager->id, $publishAudit->user_id);
        $this->assertArrayHasKey('diff', $publishAudit->payload);

        $secondId = $this->postJson('/api/v1/strategies/recommendation/drafts', [
            'rules' => [
                'sorts' => [['field' => 'location_code', 'direction' => 'asc']],
                'thresholds' => ['max_candidates' => 2],
            ],
        ])->assertCreated()->json('data.strategy_version.id');
        $secondPublished = $this->postJson("/api/v1/strategies/versions/{$secondId}/publish")
            ->assertOk()
            ->assertJsonPath('data.strategy_version.previous_version_id', $firstId);
        $this->assertNotEmpty($secondPublished->json('data.strategy_version.diff.changes'));
        $firstVersion = CustomStrategyVersion::query()->findOrFail($firstId);
        $this->assertSame(StrategyVersionStatus::Disabled, $firstVersion->status);
        $this->assertSame($manager->id, $firstVersion->disabled_by);
        $this->assertSame(1, $firstVersion->rules['thresholds']['max_candidates']);

        $this->getJson('/api/v1/strategies/recommendation')
            ->assertOk()
            ->assertJsonPath('data.active_version_id', $secondId)
            ->assertJsonCount(2, 'data.versions');

        Sanctum::actingAs($viewer);
        $this->postJson("/api/v1/strategies/versions/{$firstId}/rollback")->assertForbidden();
        $this->postJson("/api/v1/strategies/versions/{$secondId}/disable")->assertForbidden();
        Sanctum::actingAs($manager);
        $rollback = $this->postJson("/api/v1/strategies/versions/{$firstId}/rollback")
            ->assertCreated()
            ->assertJsonPath('data.strategy_version.version', 3)
            ->assertJsonPath('data.strategy_version.status', 'published')
            ->assertJsonPath('data.strategy_version.rollback_of_id', $firstId);
        $rollbackId = $rollback->json('data.strategy_version.id');
        $this->assertSame(
            $firstVersion->fresh()->rules,
            $rollback->json('data.strategy_version.rules'),
        );
        $this->assertSame(StrategyVersionStatus::Disabled, CustomStrategyVersion::query()->findOrFail($secondId)->status);
        $rollbackAudit = AuditLog::query()
            ->where('action', 'system.strategy.rollback')
            ->where('target_id', $rollbackId)
            ->sole();
        $this->assertSame($firstId, $rollbackAudit->payload['rollback_of_id']);
        $this->assertArrayHasKey('diff', $rollbackAudit->payload);

        $this->postJson("/api/v1/strategies/versions/{$rollbackId}/disable")
            ->assertOk()
            ->assertJsonPath('data.strategy_version.status', 'disabled');
        $this->assertTrue(AuditLog::query()
            ->where('action', 'system.strategy.disable')
            ->where('target_id', $rollbackId)
            ->exists());
        $this->getJson('/api/v1/strategies/recommendation')
            ->assertOk()
            ->assertJsonPath('data.active_version_id', null);

        $this->putJson("/api/v1/strategies/versions/{$rollbackId}/draft", [
            'rules' => ['sorts' => []],
        ])->assertUnprocessable();
        $this->postJson('/api/v1/strategies/recommendation/drafts', [
            'rules' => ['filters' => ['all' => [[
                'field' => 'system_command',
                'operator' => 'eq',
                'value' => 'id',
            ]]]],
        ])->assertUnprocessable();
        $this->postJson('/api/v1/strategies/recommendation/drafts', [
            'rules' => ['sorts' => [['field' => 'location_id; DROP TABLE users', 'direction' => 'asc']]],
        ])->assertUnprocessable();
        $this->postJson('/api/v1/strategies/recommendation/drafts', [
            'rules' => ['filters' => ['all' => [[
                'field' => 'available_quantity',
                'operator' => 'invoke',
                'value' => 1,
            ]]]],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('custom_strategy_versions', 3);
        $this->assertSame(2, AuditLog::query()->where('action', 'system.strategy.publish')->count());
        $this->assertSame(1, AuditLog::query()->where('action', 'system.strategy.update')->count());
    }

    public function test_strategy_simulation_returns_ranking_reasons_timing_errors_and_has_no_side_effects(): void
    {
        $viewer = $this->userWithPermissions(['system.strategy.view']);
        $manager = $this->userWithPermissions([
            'system.strategy.view',
            'system.strategy.manage',
        ]);
        Sanctum::actingAs($viewer);
        $payload = [
            'rules' => [
                'filters' => ['all' => [
                    ['field' => 'context.mode', 'operator' => 'eq', 'value' => 'location_outbound'],
                    ['field' => 'available_quantity', 'operator' => 'gte', 'value' => '4.000'],
                    ['field' => 'location_code', 'operator' => 'starts_with', 'value' => 'A'],
                ]],
                'weights' => [
                    ['field' => 'available_quantity', 'weight' => 2],
                    ['field' => 'zone_id', 'weight' => -1],
                ],
                'sorts' => [['field' => 'location_code', 'direction' => 'asc']],
                'thresholds' => ['max_candidates' => 1],
            ],
            'context' => ['mode' => 'location_outbound', 'warehouse_id' => 1],
            'candidates' => [
                ['location_id' => 1, 'location_code' => 'A-01', 'available_quantity' => '8.000', 'zone_id' => 1, 'secret' => 'x'],
                ['location_id' => 2, 'location_code' => 'B-01', 'available_quantity' => '3.000', 'zone_id' => 2, 'secret' => 'y'],
                ['location_id' => 3, 'location_code' => 'A-02', 'available_quantity' => '5.000', 'zone_id' => 1, 'secret' => 'z'],
            ],
        ];
        $response = $this->postJson('/api/v1/strategies/recommendation/simulate', $payload)
            ->assertOk()
            ->assertJsonPath('data.used_default', false)
            ->assertJsonPath('data.evaluated_count', 3)
            ->assertJsonPath('data.matched_count', 2)
            ->assertJsonCount(1, 'data.selected')
            ->assertJsonPath('data.selected.0.index', 0)
            ->assertJsonPath('data.thresholds.max_candidates', 1)
            ->assertJsonPath('data.rules.thresholds.max_candidates', 1);
        $this->assertEquals(15.0, $response->json('data.selected.0.score'));
        $this->assertIsNumeric($response->json('data.duration_ms'));
        $this->assertCount(2, $response->json('data.excluded'));
        $this->assertStringContainsString('不满足', $response->json('data.excluded.0.reason'));
        $this->assertStringContainsString('max_candidates', $response->json('data.excluded.1.reason'));
        $this->assertStringNotContainsString('secret', $response->getContent());

        foreach ([
            'inbound_tasks',
            'outbound_waves',
            'transfer_plans',
            'documents',
            'stock_reservations',
            'stock_balances',
            'stock_transactions',
            'recommendation_decisions',
            'custom_strategy_versions',
            'audit_logs',
        ] as $table) {
            $this->assertDatabaseCount($table, 0);
        }

        $this->postJson('/api/v1/strategies/recommendation/simulate', [
            'rules' => ['filters' => ['all' => [[
                'field' => 'php.system',
                'operator' => 'eq',
                'value' => 1,
            ]]]],
            'candidates' => [['location_id' => 1]],
        ])->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '不支持的字段'));
        $this->postJson('/api/v1/strategies/recommendation/simulate', [
            'rules' => ['filters' => ['all' => [[
                'field' => 'available_quantity',
                'operator' => 'eval',
                'value' => 1,
            ]]]],
            'candidates' => [['available_quantity' => '5.000']],
        ])->assertUnprocessable();
        $this->postJson('/api/v1/strategies/recommendation/simulate', [
            'rules' => [],
            'candidates' => array_fill(0, 101, ['location_id' => 1]),
        ])->assertUnprocessable();
        $this->postJson('/api/v1/strategies/recommendation/simulate', [
            'rules' => [
                'weights' => [['field' => 'available_quantity', 'weight' => 1]],
                'thresholds' => [],
            ],
            'candidates' => [['available_quantity' => 'oops']],
        ])->assertUnprocessable()
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, '不是数值'));

        Sanctum::actingAs($manager);
        $versionId = $this->postJson('/api/v1/strategies/recommendation/drafts', [
            'rules' => ['sorts' => [['field' => 'location_id', 'direction' => 'desc']]],
        ])->assertCreated()->json('data.strategy_version.id');
        Sanctum::actingAs($viewer);
        $this->postJson('/api/v1/strategies/recommendation/simulate', [
            'version_id' => $versionId,
            'candidates' => [
                ['location_id' => 1],
                ['location_id' => 2],
            ],
        ])->assertOk()
            ->assertJsonPath('data.source_version_id', $versionId)
            ->assertJsonCount(2, 'data.selected')
            ->assertJsonPath('data.selected.0.candidate.location_id', 2);
        $this->postJson('/api/v1/strategies/outbound_wave/simulate', [
            'version_id' => $versionId,
            'candidates' => [['task_id' => 1]],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('custom_strategy_versions', 1);
        $this->assertDatabaseCount('audit_logs', 1);

        $noPermission = $this->userWithPermissions([]);
        Sanctum::actingAs($noPermission);
        $this->getJson('/api/v1/strategies')->assertForbidden();
        $this->postJson('/api/v1/strategies/recommendation/simulate', [
            'rules' => [],
            'candidates' => [],
        ])->assertForbidden();
    }

    public function test_runtime_recommendation_and_decision_version_references_follow_rollback(): void
    {
        $manager = $this->userWithPermissions([
            'system.strategy.view',
            'system.strategy.manage',
        ]);
        $warehouse = Warehouse::factory()->create();
        $locationB = Location::factory()->for($warehouse)->create(['code' => 'B-01']);
        $locationA = Location::factory()->for($warehouse)->create(['code' => 'A-01']);
        $item = Item::factory()->create();
        $lot = Lot::factory()->for($item)->create();
        $service = app(CustomStrategyService::class);
        $firstDraft = $service->createDraft($manager, StrategyType::Recommendation, [
            'sorts' => [['field' => 'location_code', 'direction' => 'desc']],
        ]);
        $first = $service->publish($manager, $firstDraft);
        $actor = $this->userWithPermissions([
            'basic.location.view',
            'outbound.order.view',
            'outbound.order.create',
        ], [$warehouse->id]);
        Sanctum::actingAs($actor);

        $this->getJson("/api/v1/locations/recommendations?warehouse_id={$warehouse->id}&mode=inbound")
            ->assertOk()
            ->assertJsonPath('data.strategy_version_id', $first->id)
            ->assertJsonPath('data.used_default', false)
            ->assertJsonPath('data.rows.0.location_code', 'B-01')
            ->assertJsonPath('data.rows.1.location_code', 'A-01');

        $document = $this->postJson('/api/v1/documents', [
            'doc_type' => 'outbound',
            'biz_type' => 'sales_outbound',
            'warehouse_id' => $warehouse->id,
            'lines' => [[
                'item_id' => $item->id,
                'lot_id' => $lot->id,
                'location_id' => $locationB->id,
                'quantity' => '2.000',
                'recommendation_decision' => [
                    'type' => 'location',
                    'strategy_version_id' => $first->id,
                    'recommended' => [
                        'lot_id' => $lot->id,
                        'location_id' => $locationB->id,
                        'quantity' => '2.000',
                    ],
                    'selected' => [
                        'lot_id' => $lot->id,
                        'location_id' => $locationB->id,
                        'quantity' => '2.000',
                    ],
                ],
            ]],
        ])->assertCreated()
            ->assertJsonPath('data.document.recommendation_decisions.0.strategy_version_id', $first->id);
        $firstDocumentId = $document->json('data.document.id');

        $secondDraft = $service->createDraft($manager, StrategyType::Recommendation, [
            'sorts' => [['field' => 'location_code', 'direction' => 'asc']],
        ]);
        $second = $service->publish($manager, $secondDraft);
        $this->getJson("/api/v1/locations/recommendations?warehouse_id={$warehouse->id}&mode=inbound")
            ->assertOk()
            ->assertJsonPath('data.strategy_version_id', $second->id)
            ->assertJsonPath('data.rows.0.location_code', 'A-01');

        $rolledBack = $service->rollback($manager, $first);
        $this->getJson("/api/v1/locations/recommendations?warehouse_id={$warehouse->id}&mode=inbound")
            ->assertOk()
            ->assertJsonPath('data.strategy_version_id', $rolledBack->id)
            ->assertJsonPath('data.rows.0.location_code', 'B-01')
            ->assertJsonPath('data.rows.1.location_code', 'A-01');
        $this->assertSame(
            $first->id,
            RecommendationDecision::query()->where('document_id', $firstDocumentId)->value('strategy_version_id'),
        );

        $secondDocument = $this->postJson('/api/v1/documents', [
            'doc_type' => 'outbound',
            'biz_type' => 'sales_outbound',
            'warehouse_id' => $warehouse->id,
            'lines' => [[
                'item_id' => $item->id,
                'lot_id' => $lot->id,
                'location_id' => $locationB->id,
                'quantity' => '1.000',
                'recommendation_decision' => [
                    'type' => 'location',
                    'recommended' => [
                        'lot_id' => $lot->id,
                        'location_id' => $locationB->id,
                        'quantity' => '1.000',
                    ],
                    'selected' => [
                        'lot_id' => $lot->id,
                        'location_id' => $locationB->id,
                        'quantity' => '1.000',
                    ],
                ],
            ]],
        ])->assertCreated()->json('data.document.id');
        $this->assertSame(
            $rolledBack->id,
            RecommendationDecision::query()->where('document_id', $secondDocument)->value('strategy_version_id'),
        );

        $lotRules = $service->createDraft($manager, StrategyType::Recommendation, [
            'sorts' => [['field' => 'lot_no', 'direction' => 'asc']],
            'thresholds' => ['max_candidates' => 1],
        ]);
        $lotStrategy = $service->publish($manager, $lotRules);
        $earlyLot = Lot::factory()->for($item)->create([
            'lot_no' => 'Z-EARLY',
            'expiry_date' => now()->addDays(5)->toDateString(),
        ]);
        $lateLot = Lot::factory()->for($item)->create([
            'lot_no' => 'A-LATE',
            'expiry_date' => now()->addDays(100)->toDateString(),
        ]);
        $stock = app(StockService::class);
        $stock->change($warehouse->id, $locationA->id, $item->id, $earlyLot->id, '5.000');
        $stock->change($warehouse->id, $locationA->id, $item->id, $lateLot->id, '5.000');

        $suggestion = $this->getJson("/api/v1/stock/outbound-suggestions?warehouse_id={$warehouse->id}&item_id={$item->id}&quantity=8")
            ->assertOk()
            ->assertJsonPath('data.strategy_version_id', $lotStrategy->id)
            ->assertJsonPath('data.used_default', false)
            ->assertJsonCount(1, 'data.rows')
            ->assertJsonPath('data.rows.0.lot_no', 'A-LATE')
            ->assertJsonPath('data.rows.0.suggested_quantity', '5.000')
            ->assertJsonPath('data.shortage', '3.000');
        $this->assertStringContainsString('max_candidates', $suggestion->json('data.excluded.0.reason'));
    }
}
