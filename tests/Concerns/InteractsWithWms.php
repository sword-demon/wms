<?php

namespace Tests\Concerns;

use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\InboundTaskRuleVersion;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\Role;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InboundTaskRuleService;

trait InteractsWithWms
{
    /**
     * @param  list<string>  $permissions
     * @param  list<int>  $warehouseIds
     */
    protected function userWithPermissions(array $permissions, array $warehouseIds = []): User
    {
        $role = Role::factory()->create();

        foreach ($permissions as $code) {
            $role->permissions()->create(['permission_code' => $code]);
        }

        $user = User::factory()->withRole($role)->create();
        $user->warehouses()->sync($warehouseIds);

        return $user;
    }

    protected function superAdmin(): User
    {
        return User::factory()->superAdmin()->create();
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    protected function publishInboundTaskRule(array $rules = [], ?User $actor = null): InboundTaskRuleVersion
    {
        $service = app(InboundTaskRuleService::class);

        return $service->publish(
            $actor ?? $this->superAdmin(),
            array_replace($service->defaultRules(), $rules),
        );
    }

    /**
     * @param  array<string, mixed>  $documentAttributes
     */
    protected function approvedInboundLine(
        Warehouse $warehouse,
        Item $item,
        Lot $lot,
        Location $location,
        string $quantity = '10.000',
        array $documentAttributes = [],
    ): DocumentLine {
        $document = Document::factory()->inbound()->approved()->create(array_replace([
            'warehouse_id' => $warehouse->id,
        ], $documentAttributes));

        return DocumentLine::factory()->for($document)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => $quantity,
        ]);
    }
}
