<?php

namespace App\Services;

use App\Models\Location;
use App\Models\StockReservation;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class LocationRecommendationService
{
    /** @return Collection<int, Location> */
    public function inbound(int $warehouseId): Collection
    {
        return Location::query()
            ->where('warehouse_id', $warehouseId)
            ->where('is_active', true)
            ->orderBy('code')
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, Location> */
    public function outbound(int $warehouseId, int $itemId, string $quantity): Collection
    {
        return Location::query()
            ->select('locations.*')
            ->selectRaw('SUM(stock_balances.quantity - COALESCE(active_reservations.reserved_quantity, 0)) as available_quantity')
            ->join('stock_balances', 'stock_balances.location_id', '=', 'locations.id')
            ->join('lots', 'lots.id', '=', 'stock_balances.lot_id')
            ->leftJoinSub($this->activeReservations($warehouseId), 'active_reservations', function ($join): void {
                $join->on('active_reservations.warehouse_id', '=', 'stock_balances.warehouse_id')
                    ->on('active_reservations.location_id', '=', 'stock_balances.location_id')
                    ->on('active_reservations.item_id', '=', 'stock_balances.item_id')
                    ->on('active_reservations.lot_id', '=', 'stock_balances.lot_id');
            })
            ->where('locations.warehouse_id', $warehouseId)
            ->where('locations.is_active', true)
            ->where('stock_balances.item_id', $itemId)
            ->whereRaw('stock_balances.quantity > COALESCE(active_reservations.reserved_quantity, 0)')
            ->groupBy('locations.id')
            ->havingRaw('SUM(stock_balances.quantity - COALESCE(active_reservations.reserved_quantity, 0)) >= ?', [$quantity])
            ->orderBy('locations.code')
            ->orderBy('locations.id')
            ->get();
    }

    /** @return Builder<StockReservation> */
    private function activeReservations(int $warehouseId): Builder
    {
        return StockReservation::query()
            ->selectRaw('warehouse_id, location_id, item_id, lot_id, SUM(quantity) as reserved_quantity')
            ->where('warehouse_id', $warehouseId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->groupBy('warehouse_id', 'location_id', 'item_id', 'lot_id');
    }
}
