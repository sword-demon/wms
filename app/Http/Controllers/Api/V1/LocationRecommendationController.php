<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Services\LocationRecommendationService;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LocationRecommendationController extends Controller
{
    use ApiHelpers;

    public function index(Request $request, LocationRecommendationService $recommendations): JsonResponse
    {
        $warehouseId = $request->integer('warehouse_id');

        if ($warehouseId === 0) {
            throw new BusinessRuleException('必须指定仓库');
        }

        WarehouseAccess::assert($this->user($request), $warehouseId);
        $validated = $request->validate([
            'mode' => ['nullable', 'in:inbound,outbound'],
            'item_id' => ['nullable', 'integer', 'exists:items,id'],
            'quantity' => ['nullable', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);
        $mode = $validated['mode'] ?? 'inbound';
        $rows = $mode === 'outbound' && isset($validated['item_id'])
            ? $recommendations->outbound($warehouseId, (int) $validated['item_id'], (string) ($validated['quantity'] ?? '0.001'))
            : $recommendations->inbound($warehouseId);
        $defaultExcludedReason = $mode === 'outbound'
            ? '候选商品/批次没有达到请求数量的可分配量，或对应库位已停用'
            : null;

        return ApiResponse::success([
            'rows' => $rows->map(fn ($location): array => [
                'location_id' => $location->id,
                'location_code' => $location->code,
                'available_quantity' => $location->getAttribute('available_quantity'),
                'excluded_reason' => null,
                'filtering_policy' => $defaultExcludedReason,
                'strategy' => $mode === 'outbound' ? 'available_quantity_then_location_code' : 'location_code',
            ])->all(),
        ]);
    }
}
