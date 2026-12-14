<?php

namespace Tests\Feature\Api\V1;

use App\Models\Warehouse;
use App\Support\SystemParams;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class ParamApiTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_lists_every_param_with_its_default_value(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['stock.balance.view']));

        $response = $this->getJson('/api/v1/params')->assertOk();

        $this->assertCount(5, $response->json('data.params'));
        $this->assertSame(
            ['expiry_warning_days', 'default_per_page', 'stocktake_default_blind', 'import_max_rows', 'reservation_expiry_minutes'],
            array_column($response->json('data.params'), 'key'),
        );
        $this->assertSame(30, $response->json('data.params.0.value'));
        $this->assertSame(30, $response->json('data.params.4.value'));
    }

    public function test_updates_a_param_and_records_an_audit_log(): void
    {
        $admin = $this->superAdmin();

        Sanctum::actingAs($admin);

        $this->putJson('/api/v1/params/expiry_warning_days', ['value' => 7])
            ->assertOk()
            ->assertJsonPath('data.params.0.value', 7);

        $this->assertSame(7, SystemParams::get(SystemParams::EXPIRY_WARNING_DAYS));
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $admin->id,
            'action' => 'param.update',
            'target_type' => 'param',
        ]);
    }

    public function test_rejects_a_value_outside_the_allowed_range(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->putJson('/api/v1/params/default_per_page', ['value' => 500])
            ->assertStatus(422)
            ->assertJsonPath('message', '参数取值超出范围');

        $this->assertSame(20, SystemParams::get(SystemParams::DEFAULT_PER_PAGE));
    }

    public function test_rejects_an_unknown_param_key(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->putJson('/api/v1/params/not_a_param', ['value' => 1])
            ->assertStatus(404)
            ->assertJsonPath('message', '参数不存在');
    }

    public function test_forbids_updating_params_without_permission(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['stock.balance.view']));

        $this->putJson('/api/v1/params/default_per_page', ['value' => 50])->assertForbidden();
        $this->assertSame(20, SystemParams::get(SystemParams::DEFAULT_PER_PAGE));
    }

    public function test_default_per_page_param_drives_list_pagination(): void
    {
        Warehouse::factory()->count(6)->create();

        Sanctum::actingAs($this->superAdmin());

        SystemParams::set(SystemParams::DEFAULT_PER_PAGE, 5);

        $this->getJson('/api/v1/warehouses')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 5)
            ->assertJsonCount(5, 'data');
    }
}
