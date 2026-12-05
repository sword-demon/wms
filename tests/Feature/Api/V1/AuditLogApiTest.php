<?php

namespace Tests\Feature\Api\V1;

use App\Enums\BusinessType;
use App\Enums\DocumentType;
use App\Models\AuditLog;
use App\Models\Item;
use App\Models\Location;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class AuditLogApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_records_a_successful_login_and_a_failed_login(): void
    {
        $user = User::factory()->create(['email' => 'keeper@example.com']);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'keeper@example.com',
            'password' => 'wrong-password',
            'device_name' => 'phpunit',
        ])->assertStatus(401);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'keeper@example.com',
            'password' => 'password',
            'device_name' => 'phpunit',
        ])->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => null,
            'action' => 'auth.login_failed',
            'ip' => '127.0.0.1',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'auth.login',
            'target_type' => 'user',
            'target_id' => $user->id,
        ]);
    }

    public function test_records_document_approval_with_its_target(): void
    {
        $warehouse = Warehouse::factory()->create();
        $location = Location::factory()->for($warehouse)->create();
        $item = Item::factory()->create();

        $user = $this->userWithPermissions(
            ['inbound.order.view', 'inbound.order.create', 'inbound.order.approve'],
            [$warehouse->id],
        );

        Sanctum::actingAs($user);

        $documentId = $this->postJson('/api/v1/documents', [
            'doc_type' => DocumentType::Inbound->value,
            'biz_type' => BusinessType::PurchaseInbound->value,
            'warehouse_id' => $warehouse->id,
            'lines' => [
                ['item_id' => $item->id, 'lot_no' => 'LOT-1', 'location_id' => $location->id, 'quantity' => '3'],
            ],
        ])->assertCreated()->json('data.document.id');

        $this->postJson("/api/v1/documents/{$documentId}/approve")->assertOk();

        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'document.inbound.approve',
            'target_type' => 'document',
            'target_id' => $documentId,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'document.inbound.create',
            'target_id' => $documentId,
        ]);
    }

    public function test_redacts_password_fields_in_the_payload(): void
    {
        $admin = $this->superAdmin();
        $role = Role::factory()->create();

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/users', [
            'name' => '新用户',
            'email' => 'new@example.com',
            'password' => 'secret-password',
            'role_id' => $role->id,
            'warehouse_ids' => [],
        ])->assertCreated();

        $log = AuditLog::query()->where('action', 'user.create')->firstOrFail();

        $this->assertSame('***', $log->payload['password']);
        $this->assertSame('new@example.com', $log->payload['email']);
    }

    public function test_lists_audit_logs_with_labels_and_filters_by_action(): void
    {
        $admin = $this->superAdmin();

        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/warehouses', ['code' => 'WH-9', 'name' => '九仓'])->assertCreated();

        $response = $this->getJson('/api/v1/audit-logs?action=warehouse.create')->assertOk();

        $this->assertSame(1, $response->json('meta.total'));
        $this->assertSame('新增仓库', $response->json('data.0.action_label'));
        $this->assertSame('warehouse', $response->json('data.0.target_type'));
        $this->assertSame($admin->id, $response->json('data.0.user.id'));

        $this->getJson('/api/v1/audit-logs?action=warehouse.update')
            ->assertOk()
            ->assertJsonPath('meta.total', 0);
    }

    public function test_forbids_listing_audit_logs_without_permission(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['stock.balance.view']));

        $this->getJson('/api/v1/audit-logs')->assertForbidden();
    }
}
