<?php

namespace Tests\Concerns;

use App\Models\Document;
use App\Models\DocumentLine;
use App\Models\InboundTaskRuleVersion;
use App\Models\Item;
use App\Models\Location;
use App\Models\Lot;
use App\Models\OutboundWaveRuleVersion;
use App\Models\Role;
use App\Models\StockReservation;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InboundTaskRuleService;
use App\Services\OutboundWaveRuleService;
use App\Services\StockReservationService;
use App\Services\StockService;
use Illuminate\Support\Str;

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
     * @param  list<string>  $extraPermissions
     */
    protected function outboundActor(Warehouse $warehouse, array $extraPermissions = []): User
    {
        $permissions = array_values(array_unique(array_merge([
            'outbound.task.view',
            'outbound.task.create',
            'outbound.wave.view',
            'outbound.wave.create',
            'outbound.wave.release',
            'outbound.wave.cancel',
            'outbound.wave.override',
        ], $extraPermissions)));

        return $this->userWithPermissions($permissions, [$warehouse->id]);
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

    /**
     * @param  array<string, mixed>  $rules
     */
    protected function publishOutboundWaveRule(array $rules = [], ?User $actor = null): OutboundWaveRuleVersion
    {
        $service = app(OutboundWaveRuleService::class);

        return $service->publish(
            $actor ?? $this->superAdmin(),
            array_replace($service->defaultRules(), $rules),
        );
    }

    /**
     * 创建草稿出库单明细、对应库存以及有效预占，供出库任务/波次测试使用。
     *
     * @param  array<string, mixed>  $documentAttributes
     * @return array{document: Document, line: DocumentLine, reservation: StockReservation}
     */
    protected function reservedOutboundLine(
        Warehouse $warehouse,
        Item $item,
        Lot $lot,
        Location $location,
        string $quantity,
        User $actor,
        array $documentAttributes = [],
        ?string $reservationKey = null,
    ): array {
        $document = Document::factory()->outbound()->create(array_replace([
            'warehouse_id' => $warehouse->id,
        ], $documentAttributes));
        $line = DocumentLine::factory()->for($document)->create([
            'item_id' => $item->id,
            'lot_id' => $lot->id,
            'location_id' => $location->id,
            'quantity' => $quantity,
        ]);
        app(StockService::class)->change(
            $warehouse->id,
            $location->id,
            $item->id,
            $lot->id,
            $quantity,
        );
        $reservation = app(StockReservationService::class)->create(
            $actor,
            $line->id,
            $quantity,
            $reservationKey ?? 'res-'.Str::uuid()->toString(),
        );

        return ['document' => $document, 'line' => $line, 'reservation' => $reservation];
    }
}
