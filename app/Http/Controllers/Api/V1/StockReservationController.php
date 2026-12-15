<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Models\DocumentLine;
use App\Models\StockReservation;
use App\Services\StockReservationService;
use App\Support\ApiResponse;
use App\Support\DocumentPermissions;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class StockReservationController extends Controller
{
    use ApiHelpers;

    public function store(Request $request, StockReservationService $service): JsonResponse
    {
        $validated = $request->validate([
            'document_line_id' => ['required', 'integer', 'exists:document_lines,id'],
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ]);
        $line = DocumentLine::query()->with('document')->whereKey($validated['document_line_id'])->firstOrFail();
        DocumentPermissions::assert($this->user($request), $line->document->doc_type, 'update');

        $reservation = $service->create(
            $this->user($request),
            (int) $validated['document_line_id'],
            (string) $validated['quantity'],
            $validated['idempotency_key'],
        );
        $this->audit($request, 'stock.reservation.create', $reservation, [
            'document_line_id' => $reservation->document_line_id,
            'document_id' => $reservation->document_id,
            'quantity' => $reservation->quantity,
            'status' => $reservation->status,
        ]);

        return ApiResponse::success(['reservation' => $reservation], '库存预占已创建', 201);
    }

    public function index(Request $request): JsonResponse
    {
        $warehouseId = $request->integer('warehouse_id');

        if ($warehouseId === 0) {
            return ApiResponse::error('必须指定仓库', 422);
        }

        WarehouseAccess::assert($this->user($request), $warehouseId);

        $rows = StockReservation::query()
            ->where('warehouse_id', $warehouseId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->get(['location_id', 'item_id', 'lot_id', 'quantity']);

        return ApiResponse::success(['reservations' => $rows]);
    }
}
