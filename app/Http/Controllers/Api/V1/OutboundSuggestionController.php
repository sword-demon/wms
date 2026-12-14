<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Support\ApiResponse;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OutboundSuggestionController extends Controller
{
    use ApiHelpers;

    /**
     * 出库建议：按"近效期优先 → 入库时间优先"给出批次顺序与建议出库数量。
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $warehouseId = $request->integer('warehouse_id');

        if ($warehouseId === 0) {
            throw new BusinessRuleException('必须指定仓库');
        }

        WarehouseAccess::assert($user, $warehouseId);

        $requested = $request->filled('quantity')
            ? Quantity::normalize($request->string('quantity')->toString())
            : null;

        if ($requested !== null && ! Quantity::isPositive($requested)) {
            throw new BusinessRuleException('需求数量必须大于 0');
        }

        $inboundAt = DB::table('stock_transactions as st')
            ->selectRaw('MIN(st.created_at)')
            ->whereColumn('st.warehouse_id', 'stock_balances.warehouse_id')
            ->whereColumn('st.location_id', 'stock_balances.location_id')
            ->whereColumn('st.item_id', 'stock_balances.item_id')
            ->whereColumn('st.lot_id', 'stock_balances.lot_id')
            ->where('st.quantity_change', '>', 0);

        $query = StockBalance::query()
            ->select('stock_balances.*')
            ->selectSub($inboundAt, 'inbound_at')
            ->join('lots', 'lots.id', '=', 'stock_balances.lot_id')
            ->join('items', 'items.id', '=', 'stock_balances.item_id')
            ->join('locations', 'locations.id', '=', 'stock_balances.location_id')
            ->with(['item', 'lot', 'location'])
            ->where('stock_balances.warehouse_id', $warehouseId)
            ->where('stock_balances.quantity', '>', 0)
            ->orderByRaw('lots.expiry_date is null, lots.expiry_date')
            ->orderBy('inbound_at')
            ->orderBy('stock_balances.id');

        if ($request->filled('item_id')) {
            $query->where('stock_balances.item_id', $request->integer('item_id'));
        }

        if ($request->filled('q')) {
            $keyword = '%'.$request->string('q')->toString().'%';
            $query->where(fn ($sub) => $sub
                ->where('items.sku', 'like', $keyword)
                ->orWhere('items.name', 'like', $keyword));
        }

        $reserved = StockReservation::query()
            ->selectRaw('warehouse_id, location_id, item_id, lot_id, SUM(quantity) as reserved_quantity')
            ->where('warehouse_id', $warehouseId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->groupBy('warehouse_id', 'location_id', 'item_id', 'lot_id');
        $query->leftJoinSub($reserved, 'active_reservations', function ($join): void {
            $join->on('active_reservations.warehouse_id', '=', 'stock_balances.warehouse_id')
                ->on('active_reservations.location_id', '=', 'stock_balances.location_id')
                ->on('active_reservations.item_id', '=', 'stock_balances.item_id')
                ->on('active_reservations.lot_id', '=', 'stock_balances.lot_id');
        })
            ->where('locations.is_active', true)
            ->whereRaw('stock_balances.quantity > COALESCE(active_reservations.reserved_quantity, 0)')
            ->addSelect(DB::raw('(stock_balances.quantity - COALESCE(active_reservations.reserved_quantity, 0)) as available_quantity'));

        $rows = $query->limit(200)->get();
        $remaining = $requested;

        $suggestions = $rows->map(function (StockBalance $balance) use (&$remaining): array {
            $available = Quantity::normalize((string) $balance->getAttribute('available_quantity'));
            $suggested = $remaining === null
                ? $available
                : (Quantity::compare($available, $remaining) <= 0 ? $available : $remaining);

            if ($remaining !== null) {
                $remaining = Quantity::sub($remaining, $suggested);

                if (Quantity::isNegative($remaining)) {
                    $remaining = '0.000';
                }
            }

            return [
                'stock_balance_id' => $balance->id,
                'item_id' => $balance->item_id,
                'item_sku' => $balance->item->sku,
                'item_name' => $balance->item->name,
                'lot_id' => $balance->lot_id,
                'lot_no' => $balance->lot->lot_no,
                'expiry_date' => $balance->lot->expiry_date?->toDateString(),
                'location_id' => $balance->location_id,
                'location_code' => $balance->location->code,
                'available_quantity' => $available,
                'suggested_quantity' => $suggested,
                'inbound_at' => $balance->getAttribute('inbound_at'),
            ];
        });

        return ApiResponse::success([
            'strategy' => 'near_expiry_then_inbound_time',
            'explanation' => '按近效期优先、入库时间优先排序；停用库位、无库存及可用量为零的候选已过滤。',
            'requested_quantity' => $requested,
            'shortage' => $remaining,
            'rows' => $suggestions->all(),
        ]);
    }
}
