<?php

namespace Tests\Feature\Api\V1;

use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Location;
use App\Models\Warehouse;
use App\Models\Zone;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\InteractsWithWms;
use Tests\TestCase;

class BasicDataTest extends TestCase
{
    use InteractsWithWms, RefreshDatabase;

    public function test_returns_401_when_no_token_is_provided(): void
    {
        $this->getJson('/api/v1/warehouses')->assertUnauthorized();
    }

    public function test_forbids_a_user_without_the_warehouse_permission(): void
    {
        Sanctum::actingAs($this->userWithPermissions(['basic.item.view']));

        $this->getJson('/api/v1/warehouses')->assertForbidden();
    }

    public function test_lists_only_warehouses_the_user_is_authorized_for(): void
    {
        $allowed = Warehouse::factory()->create();
        Warehouse::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['basic.warehouse.view'], [$allowed->id]));

        $response = $this->getJson('/api/v1/warehouses')->assertOk();

        $this->assertSame([$allowed->id], array_column($response->json('data'), 'id'));
        $this->assertSame(1, $response->json('meta.total'));
    }

    public function test_creates_a_warehouse_and_persists_it(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->postJson('/api/v1/warehouses', ['code' => 'WH-01', 'name' => '一号仓'])
            ->assertCreated()
            ->assertJsonPath('data.warehouse.code', 'WH-01');

        $this->assertDatabaseHas('warehouses', ['code' => 'WH-01', 'name' => '一号仓', 'is_active' => true]);
    }

    public function test_rejects_a_duplicate_warehouse_code_with_422(): void
    {
        Warehouse::factory()->create(['code' => 'WH-01']);
        Sanctum::actingAs($this->superAdmin());

        $this->postJson('/api/v1/warehouses', ['code' => 'WH-01', 'name' => '重复仓'])
            ->assertStatus(422)
            ->assertJsonPath('errors.code.0', 'The code has already been taken.');
    }

    public function test_disables_a_warehouse(): void
    {
        $warehouse = Warehouse::factory()->create();
        Sanctum::actingAs($this->superAdmin());

        $this->postJson("/api/v1/warehouses/{$warehouse->id}/disable")
            ->assertOk()
            ->assertJsonPath('data.warehouse.is_active', false);

        $this->assertFalse($warehouse->fresh()->is_active);
    }

    public function test_rejects_creating_a_location_in_an_unauthorized_warehouse(): void
    {
        $warehouse = Warehouse::factory()->create();
        Sanctum::actingAs($this->userWithPermissions(['basic.location.create'], []));

        $this->postJson('/api/v1/locations', ['warehouse_id' => $warehouse->id, 'code' => 'A-01-01'])
            ->assertForbidden();
    }

    public function test_location_import_creates_new_rows_and_skips_existing_ones(): void
    {
        $warehouse = Warehouse::factory()->create(['code' => 'WH-01']);
        $zone = Zone::factory()->for($warehouse)->create(['code' => 'A']);
        Location::factory()->for($warehouse)->create(['code' => 'A-01-01']);
        Sanctum::actingAs($this->superAdmin());

        $response = $this->postJson('/api/v1/locations/import', [
            'rows' => [
                ['warehouse_code' => 'WH-01', 'zone_code' => 'A', 'code' => 'A-01-01'],
                ['warehouse_code' => 'WH-01', 'zone_code' => 'A', 'code' => 'A-01-02'],
            ],
        ])->assertOk();

        $this->assertSame(1, $response->json('data.created'));
        $this->assertSame('库位已存在', $response->json('data.skipped.0.reason'));
        $this->assertDatabaseHas('locations', ['warehouse_id' => $warehouse->id, 'code' => 'A-01-02', 'zone_id' => $zone->id]);
    }

    public function test_location_import_rejects_an_unknown_warehouse_and_imports_nothing(): void
    {
        Sanctum::actingAs($this->superAdmin());

        $this->postJson('/api/v1/locations/import', [
            'rows' => [['warehouse_code' => 'NOPE', 'code' => 'A-01-01']],
        ])->assertStatus(422)->assertJsonPath('errors.rows.0.warehouse_code.0', '仓库不存在');

        $this->assertDatabaseCount('locations', 0);
    }

    public function test_item_import_skips_existing_skus_and_rejects_unknown_categories(): void
    {
        Item::factory()->create(['sku' => 'SKU-1']);
        ItemCategory::factory()->create(['name' => '原料']);
        Sanctum::actingAs($this->superAdmin());

        $response = $this->postJson('/api/v1/items/import', [
            'rows' => [
                ['sku' => 'SKU-1', 'name' => '已存在', 'unit' => '件'],
                ['sku' => 'SKU-2', 'name' => '新商品', 'unit' => '箱', 'category_name' => '原料'],
            ],
        ])->assertOk();

        $this->assertSame(1, $response->json('data.created'));
        $this->assertSame('SKU 已存在', $response->json('data.skipped.0.reason'));
        $this->assertDatabaseHas('items', ['sku' => 'SKU-2', 'unit' => '箱']);

        $this->postJson('/api/v1/items/import', [
            'rows' => [['sku' => 'SKU-3', 'name' => '缺分类', 'unit' => '件', 'category_name' => '不存在']],
        ])->assertStatus(422)->assertJsonPath('errors.rows.0.category_name.0', '商品分类不存在，请先创建');

        $this->assertDatabaseMissing('items', ['sku' => 'SKU-3']);
    }
}
