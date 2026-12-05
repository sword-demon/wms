<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\StockBalanceResource;
use App\Models\StockBalance;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockBalanceController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $query = StockBalance::query()
            ->with(['warehouse', 'location', 'item', 'lot'])
            ->orderBy('warehouse_id')
            ->orderBy('location_id')
            ->orderBy('item_id')
            ->orderBy('lot_id');

        WarehouseAccess::apply($query, $this->user($request));

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->integer('warehouse_id'));
        }

        if ($request->filled('location_id')) {
            $query->where('location_id', $request->integer('location_id'));
        }

        if ($request->filled('item_id')) {
            $query->where('item_id', $request->integer('item_id'));
        }

        if ($request->filled('lot_id')) {
            $query->where('lot_id', $request->integer('lot_id'));
        }

        if ($request->filled('q')) {
            $keyword = '%'.$request->string('q')->toString().'%';
            $query->whereHas('item', fn ($sub) => $sub
                ->where('sku', 'like', $keyword)
                ->orWhere('name', 'like', $keyword));
        }

        if ($request->boolean('hide_zero', true)) {
            $query->where('quantity', '>', 0);
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (StockBalance $balance): array => StockBalanceResource::make($balance)->resolve($request),
        );
    }
}
