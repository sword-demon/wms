<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\StrategyType;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Services\CustomStrategyService;
use App\Services\LocationRecommendationService;
use App\Support\ApiResponse;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LocationRecommendationController extends Controller
{
    use ApiHelpers;

    public function index(
        Request $request,
        LocationRecommendationService $recommendations,
        CustomStrategyService $strategies,
    ): JsonResponse {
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
        $defaultStrategy = $mode === 'outbound'
            ? 'available_quantity_then_location_code'
            : 'location_code';
        $candidates = [];

        foreach ($rows as $location) {
            $available = $location->getAttribute('available_quantity');
            $candidates[] = [
                'location_id' => (int) $location->id,
                'location_code' => (string) $location->code,
                'zone_id' => $location->zone_id === null ? null : (int) $location->zone_id,
                'available_quantity' => $available === null ? null : Quantity::normalize((string) $available),
                'is_active' => (bool) $location->is_active,
            ];
        }

        $decision = $strategies->runtimeDecision(StrategyType::Recommendation, [
            'warehouse_id' => $warehouseId,
            'mode' => $mode === 'outbound' ? 'location_outbound' : 'location_inbound',
            'item_id' => isset($validated['item_id']) ? (int) $validated['item_id'] : null,
            'requested_quantity' => isset($validated['quantity'])
                ? Quantity::normalize((string) $validated['quantity'])
                : null,
        ], $candidates);
        $recommendedRows = [];

        foreach ($decision['selected'] as $selected) {
            $candidate = $selected['candidate'];
            $row = [
                'location_id' => $candidate['location_id'],
                'location_code' => $candidate['location_code'],
                'available_quantity' => $candidate['available_quantity'],
                'excluded_reason' => null,
                'filtering_policy' => $defaultExcludedReason,
                'strategy' => $decision['used_default']
                    ? $defaultStrategy
                    : 'custom_strategy_v'.$decision['strategy_version_id'],
            ];

            if ($selected['score'] !== null) {
                $row['score'] = $selected['score'];
            }

            $recommendedRows[] = $row;
        }

        $excluded = [];

        foreach ($decision['excluded'] as $item) {
            $excluded[] = [
                'location_id' => $item['candidate']['location_id'] ?? null,
                'location_code' => $item['candidate']['location_code'] ?? null,
                'reason' => $item['reason'],
            ];
        }

        return ApiResponse::success([
            'rows' => $recommendedRows,
            'excluded' => $excluded,
            'strategy' => $decision['used_default']
                ? $defaultStrategy
                : 'custom_strategy_v'.$decision['strategy_version_id'],
            'strategy_version_id' => $decision['strategy_version_id'],
            'used_default' => $decision['used_default'],
            'fallback_reason' => $decision['fallback_reason'],
            'duration_ms' => $decision['duration_ms'],
        ]);
    }
}
