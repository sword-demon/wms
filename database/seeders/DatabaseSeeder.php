<?php

namespace Database\Seeders;

use App\Enums\PartnerType;
use App\Models\Document;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Location;
use App\Models\Partner;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Services\OpeningStockService;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * 演示账号：admin@example.com / password（超级管理员）、keeper@example.com / password（仓管员）。
     */
    public function run(): void
    {
        $superRole = Role::query()->updateOrCreate(
            ['code' => 'super-admin'],
            ['name' => '超级管理员', 'description' => '内置角色，拥有全部权限并绕过仓库授权', 'is_super' => true],
        );

        $keeperRole = Role::query()->updateOrCreate(
            ['code' => 'warehouse-keeper'],
            ['name' => '仓管员', 'description' => '负责日常收发存与移库调拨', 'is_super' => false],
        );

        $this->syncPermissions($keeperRole, [
            'basic.warehouse.view',
            'basic.location.view',
            'basic.item.view',
            'basic.category.view',
            'basic.partner.view',
            'inbound.order.view',
            'inbound.order.create',
            'inbound.order.update',
            'inbound.order.approve',
            'inbound.order.void',
            'inbound.task.view',
            'inbound.task.create',
            'inbound.task.assign',
            'inbound.task.execute',
            'inbound.task.cancel',
            'outbound.order.view',
            'outbound.order.create',
            'outbound.order.update',
            'outbound.order.approve',
            'outbound.order.void',
            'outbound.task.view',
            'outbound.task.create',
            'outbound.wave.view',
            'outbound.wave.create',
            'outbound.wave.release',
            'outbound.wave.cancel',
            'outbound.wave.override',
            'outbound.picking.claim',
            'outbound.picking.execute',
            'outbound.picking.review',
            'outbound.picking.ship',
            'outbound.picking.cancel',
            'outbound.picking.manage',
            'stock.balance.view',
            'stock.ledger.view',
            'stock.move.view',
            'stock.move.create',
            'stock.move.update',
            'stock.move.approve',
            'stock.move.void',
            'stock.transfer.view',
            'stock.transfer.create',
            'stock.transfer.approve',
            'stock.transfer.void',
            'stock.transfer.plan.view',
            'stock.transfer.plan.create',
            'stock.transfer.plan.confirm',
            'stock.transfer.plan.adjust',
            'stock.opening.import',
            'stocktake.order.view',
            'stocktake.order.create',
            'stocktake.order.update',
            'stocktake.order.approve',
            'stocktake.order.void',
            'agent.decision.view',
            'agent.decision.run',
            'agent.decision.override',
            'agent.execution.run',
            'agent.command.view',
            'agent.manual.view',
            'agent.manual.resolve',
            'report.balance.view',
            'report.inbound.view',
            'report.outbound.view',
            'report.stocktake.view',
        ]);

        $admin = User::query()->updateOrCreate(
            ['email' => 'admin@example.com'],
            [
                'name' => '管理员',
                'password' => 'password',
                'email_verified_at' => now(),
                'role_id' => $superRole->id,
                'is_active' => true,
            ],
        );

        $east = Warehouse::query()->updateOrCreate(['code' => 'WH-01'], ['name' => '华东一仓', 'is_active' => true]);
        $south = Warehouse::query()->updateOrCreate(['code' => 'WH-02'], ['name' => '华南二仓', 'is_active' => true]);

        $zoneA = Zone::query()->updateOrCreate(['warehouse_id' => $east->id, 'code' => 'A'], ['name' => 'A 区', 'is_active' => true]);
        $zoneB = Zone::query()->updateOrCreate(['warehouse_id' => $east->id, 'code' => 'B'], ['name' => 'B 区', 'is_active' => true]);
        Zone::query()->updateOrCreate(['warehouse_id' => $south->id, 'code' => 'A'], ['name' => 'A 区', 'is_active' => true]);

        $locations = [];

        foreach ([['A-01-01', $zoneA], ['A-01-02', $zoneA], ['B-02-01', $zoneB]] as [$code, $zone]) {
            $locations[$code] = Location::query()->updateOrCreate(
                ['warehouse_id' => $east->id, 'code' => $code],
                ['zone_id' => $zone->id, 'is_active' => true],
            );
        }

        $southLocation = Location::query()->updateOrCreate(
            ['warehouse_id' => $south->id, 'code' => 'A-01-01'],
            ['zone_id' => Zone::query()->where('warehouse_id', $south->id)->where('code', 'A')->value('id'), 'is_active' => true],
        );

        $raw = ItemCategory::query()->updateOrCreate(['name' => '原料'], ['is_active' => true]);
        $finished = ItemCategory::query()->updateOrCreate(['name' => '成品'], ['is_active' => true]);

        Item::query()->updateOrCreate(['sku' => 'RM-1001'], ['name' => '不锈钢板 2mm', 'category_id' => $raw->id, 'unit' => '张', 'is_expiry_managed' => false, 'is_active' => true]);
        Item::query()->updateOrCreate(['sku' => 'RM-1002'], ['name' => '食品级添加剂', 'category_id' => $raw->id, 'unit' => '公斤', 'is_expiry_managed' => true, 'is_active' => true]);
        Item::query()->updateOrCreate(['sku' => 'FG-2001'], ['name' => '包装箱 A 型', 'category_id' => $finished->id, 'unit' => '个', 'is_expiry_managed' => false, 'is_active' => true]);

        Partner::query()->updateOrCreate(['code' => 'SUP-001'], ['name' => '示例供应商', 'type' => PartnerType::Supplier, 'contact' => '13800000000', 'is_active' => true]);
        Partner::query()->updateOrCreate(['code' => 'CUS-001'], ['name' => '示例客户', 'type' => PartnerType::Customer, 'contact' => '13900000000', 'is_active' => true]);
        Partner::query()->updateOrCreate(['code' => 'DEP-001'], ['name' => '生产一部', 'type' => PartnerType::Department, 'contact' => null, 'is_active' => true]);

        $keeper = User::query()->updateOrCreate(
            ['email' => 'keeper@example.com'],
            [
                'name' => '仓管员',
                'password' => 'password',
                'email_verified_at' => now(),
                'role_id' => $keeperRole->id,
                'is_active' => true,
            ],
        );

        $keeper->warehouses()->sync([$east->id, $south->id]);

        // 期初库存只在空库时导入，重复执行种子不会把库存翻倍。
        if (Document::query()->count() === 0) {
            app(OpeningStockService::class)->import($admin, [
                ['warehouse_code' => 'WH-01', 'location_code' => 'A-01-01', 'item_sku' => 'RM-1001', 'lot_no' => 'LOT-2026-01', 'quantity' => '120'],
                ['warehouse_code' => 'WH-01', 'location_code' => 'A-01-02', 'item_sku' => 'RM-1002', 'lot_no' => 'LOT-2026-02', 'production_date' => '2026-10-01', 'expiry_date' => '2027-04-01', 'quantity' => '35.5'],
                ['warehouse_code' => 'WH-01', 'location_code' => 'B-02-01', 'item_sku' => 'FG-2001', 'lot_no' => 'LOT-2026-03', 'quantity' => '500'],
                ['warehouse_code' => 'WH-02', 'location_code' => 'A-01-01', 'item_sku' => 'FG-2001', 'lot_no' => 'LOT-2026-03', 'quantity' => '80'],
            ]);
        }

        unset($locations, $southLocation);
    }

    /**
     * @param  list<string>  $codes
     */
    private function syncPermissions(Role $role, array $codes): void
    {
        $role->permissions()->delete();

        foreach ($codes as $code) {
            $role->permissions()->create(['permission_code' => $code]);
        }
    }
}
