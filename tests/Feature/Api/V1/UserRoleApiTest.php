<?php

namespace Tests\Feature\Api\V1;

use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class UserRoleApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_disabling_a_user_revokes_all_of_their_tokens(): void
    {
        $target = User::factory()->create();
        $target->createToken('device-a');
        $target->createToken('device-b');

        Sanctum::actingAs($this->userWithPermissions(['system.user.disable']));

        $this->postJson("/api/v1/users/{$target->id}/disable")->assertOk();

        $this->assertFalse($target->fresh()->is_active);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_rejects_disabling_the_current_user_with_422(): void
    {
        $actor = $this->userWithPermissions(['system.user.disable']);
        Sanctum::actingAs($actor);

        $this->postJson("/api/v1/users/{$actor->id}/disable")->assertStatus(422);

        $this->assertTrue($actor->fresh()->is_active);
    }

    public function test_creates_a_role_with_permissions(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['system.role.create']));

        $response = $this->postJson('/api/v1/roles', [
            'code' => 'warehouse-keeper',
            'name' => '仓管员',
            'permissions' => ['inbound.order.view', 'inbound.order.create'],
        ])->assertCreated();

        $this->assertEqualsCanonicalizing(
            ['inbound.order.view', 'inbound.order.create'],
            $response->json('data.role.permissions'),
        );
        $this->assertDatabaseHas('role_permission', ['permission_code' => 'inbound.order.create']);
    }

    public function test_rejects_an_unknown_permission_code_with_422(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['system.role.create']));

        $this->postJson('/api/v1/roles', [
            'code' => 'bad-role',
            'name' => '错误角色',
            'permissions' => ['does.not.exist'],
        ])->assertStatus(422)->assertJsonValidationErrors('permissions.0');
    }

    public function test_rejects_updating_the_super_admin_role_with_422(): void
    {
        $admin = $this->superAdmin();
        $superRole = $admin->role;

        Sanctum::actingAs($admin);

        $this->putJson("/api/v1/roles/{$superRole->id}", [
            'name' => '改名',
            'permissions' => [],
        ])->assertStatus(422)->assertJsonPath('message', '超级管理员角色内置，不能修改');
    }

    public function test_creates_a_user_with_role_and_warehouses(): void
    {
        $role = Role::factory()->create();
        $warehouse = Warehouse::factory()->create();

        Sanctum::actingAs($this->userWithPermissions(['system.user.create']));

        $this->postJson('/api/v1/users', [
            'name' => '张三',
            'email' => 'zhangsan@example.com',
            'password' => 'password123',
            'role_id' => $role->id,
            'warehouse_ids' => [$warehouse->id],
        ])->assertCreated()->assertJsonPath('data.user.email', 'zhangsan@example.com');

        $this->assertDatabaseHas('users', ['email' => 'zhangsan@example.com', 'role_id' => $role->id]);
        $this->assertDatabaseHas('user_warehouse', ['warehouse_id' => $warehouse->id]);
    }

    public function test_forbids_an_inactive_user_from_using_an_existing_token(): void
    {
        $user = User::factory()->inactive()->create();
        $token = $user->createToken('device')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$token)
            ->getJson('/api/v1/stock/balances')
            ->assertForbidden();
    }

    public function test_login_rejects_an_inactive_user_with_403(): void
    {
        User::factory()->inactive()->create([
            'email' => 'disabled@example.com',
            'password' => 'password',
        ]);

        $this->postJson('/api/v1/auth/login', [
            'email' => 'disabled@example.com',
            'password' => 'password',
            'device_name' => 'phpunit',
        ])->assertForbidden()->assertJsonPath('message', '账号已被停用');
    }
}
