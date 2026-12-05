<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\StockTransactionResource;
use App\Models\StockTransaction;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockLedgerController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $query = StockTransaction::query()
            ->with(['warehouse', 'location', 'item', 'lot', 'document', 'operator'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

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

        if ($request->filled('document_id')) {
            $query->where('document_id', $request->integer('document_id'));
        }

        if ($request->filled('date_from')) {
            $query->where('created_at', '>=', $request->date('date_from')->startOfDay());
        }

        if ($request->filled('date_to')) {
            $query->where('created_at', '<=', $request->date('date_to')->endOfDay());
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (StockTransaction $transaction): array => StockTransactionResource::make($transaction)->resolve($request),
        );
    }
}
