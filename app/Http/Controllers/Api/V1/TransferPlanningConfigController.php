<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\SafetyStockResource;
use App\Http\Resources\TransferPlanPolicyVersionResource;
use App\Http\Resources\TransferRouteResource;
use App\Models\SafetyStock;
use App\Models\TransferPlanPolicyVersion;
use App\Models\TransferRoute;
use App\Services\TransferPlanPolicyService;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TransferPlanningConfigController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $allowed = $user->allowedWarehouseIds();
        $safetyQuery = SafetyStock::query()->with(['warehouse', 'item'])->orderBy('warehouse_id')->orderBy('item_id');
        $routeQuery = TransferRoute::query()
            ->with(['sourceWarehouse', 'targetWarehouse'])
            ->orderBy('source_warehouse_id')
            ->orderBy('target_warehouse_id');

        if ($request->filled('warehouse_id')) {
            $warehouseId = $request->integer('warehouse_id');
            WarehouseAccess::assert($user, $warehouseId);
            $safetyQuery->where('warehouse_id', $warehouseId);
            $routeQuery->where(fn ($query) => $query
                ->where('source_warehouse_id', $warehouseId)
                ->orWhere('target_warehouse_id', $warehouseId));
        } elseif ($allowed !== null) {
            $safetyQuery->whereIn('warehouse_id', $allowed);
            $routeQuery->whereIn('source_warehouse_id', $allowed)->whereIn('target_warehouse_id', $allowed);
        }

        $policies = TransferPlanPolicyVersion::query()
            ->where('strategy', TransferPlanPolicyService::STRATEGY)
            ->orderByDesc('version')
            ->get();

        return ApiResponse::success([
            'safety_stocks' => $safetyQuery->get()
                ->map(fn (SafetyStock $stock): array => SafetyStockResource::make($stock)->resolve($request))
                ->all(),
            'routes' => $routeQuery->get()
                ->map(fn (TransferRoute $route): array => TransferRouteResource::make($route)->resolve($request))
                ->all(),
            'policy_versions' => $policies
                ->map(fn (TransferPlanPolicyVersion $policy): array => TransferPlanPolicyVersionResource::make($policy)->resolve($request))
                ->all(),
        ]);
    }

    public function upsertSafetyStock(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'item_id' => ['required', 'integer', Rule::exists('items', 'id')],
            'quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
        ]);
        $user = $this->user($request);
        WarehouseAccess::assert($user, (int) $validated['warehouse_id']);
        $stock = SafetyStock::query()->updateOrCreate(
            [
                'warehouse_id' => (int) $validated['warehouse_id'],
                'item_id' => (int) $validated['item_id'],
            ],
            ['quantity' => $validated['quantity']],
        );
        $stock->load(['warehouse', 'item']);

        $this->audit($request, 'stock.safety_stock.update', $stock, [
            'warehouse_id' => $stock->warehouse_id,
            'item_id' => $stock->item_id,
            'quantity' => $stock->quantity,
        ]);

        return ApiResponse::success(
            ['safety_stock' => SafetyStockResource::make($stock)->resolve($request)],
            '安全库存已保存',
        );
    }

    public function upsertRoute(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'source_warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'target_warehouse_id' => [
                'required',
                'integer',
                Rule::exists('warehouses', 'id'),
                'different:source_warehouse_id',
            ],
            'distance_km' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
            'cost_per_unit' => ['required', 'numeric', 'min:0', 'decimal:0,3'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $user = $this->user($request);
        WarehouseAccess::assert($user, (int) $validated['source_warehouse_id']);
        WarehouseAccess::assert($user, (int) $validated['target_warehouse_id']);
        $route = TransferRoute::query()->updateOrCreate(
            [
                'source_warehouse_id' => (int) $validated['source_warehouse_id'],
                'target_warehouse_id' => (int) $validated['target_warehouse_id'],
            ],
            [
                'distance_km' => $validated['distance_km'],
                'cost_per_unit' => $validated['cost_per_unit'],
                'is_active' => $request->has('is_active') ? $request->boolean('is_active') : true,
            ],
        );
        $route->load(['sourceWarehouse', 'targetWarehouse']);

        $this->audit($request, 'stock.transfer.route.update', $route, [
            'source_warehouse_id' => $route->source_warehouse_id,
            'target_warehouse_id' => $route->target_warehouse_id,
            'distance_km' => $route->distance_km,
            'cost_per_unit' => $route->cost_per_unit,
            'is_active' => $route->is_active,
        ]);

        return ApiResponse::success(
            ['route' => TransferRouteResource::make($route)->resolve($request)],
            '跨仓路线已保存',
        );
    }

    public function publishPolicy(Request $request, TransferPlanPolicyService $service): JsonResponse
    {
        $validated = $request->validate([
            'rules' => [
                'required',
                'array:cost_weight,distance_weight,max_sources_per_item',
            ],
            'rules.cost_weight' => ['nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'rules.distance_weight' => ['nullable', 'numeric', 'min:0', 'decimal:0,3'],
            'rules.max_sources_per_item' => ['nullable', 'integer', 'min:1', 'max:100'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $policy = $service->publish(
            $this->user($request),
            $validated['rules'],
            $validated['note'] ?? null,
        );

        $this->audit($request, 'stock.transfer.plan_policy.publish', $policy, [
            'version' => $policy->version,
            'rules' => $policy->rules,
            'note' => $policy->note,
        ]);

        return ApiResponse::success(
            ['policy_version' => TransferPlanPolicyVersionResource::make($policy)->resolve($request)],
            '跨仓规划策略版本已发布',
            201,
        );
    }
}
