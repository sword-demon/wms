<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TransferPlanStatus;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\TransferPlanPolicyVersionResource;
use App\Http\Resources\TransferPlanResource;
use App\Models\TransferPlan;
use App\Models\User;
use App\Services\TransferPlanService;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;

class TransferPlanController extends Controller
{
    use ApiHelpers;

    private const RELATIONS = [
        'policyVersion',
        'creator',
        'confirmer',
        'documents',
        'adjustments',
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $plans = TransferPlan::query()
            ->with(self::RELATIONS)
            ->orderByDesc('id')
            ->get()
            ->filter(fn (TransferPlan $plan): bool => $this->canViewPlan($user, $plan))
            ->values();
        $perPage = $this->perPage($request);
        $page = max(1, $request->integer('page', 1));
        $paginator = new LengthAwarePaginator(
            $plans->forPage($page, $perPage)->values(),
            $plans->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return ApiResponse::paginated(
            $paginator,
            fn (TransferPlan $plan): array => TransferPlanResource::make($plan)->resolve($request),
        );
    }

    public function preview(Request $request, TransferPlanService $service): JsonResponse
    {
        $validated = $request->validate($this->planRules());
        $preview = $service->preview($this->user($request), $validated);

        return ApiResponse::success([
            'policy_version' => TransferPlanPolicyVersionResource::make($preview['policy_version'])->resolve($request),
            'result' => $preview['result'],
        ], '跨仓调度建议已生成');
    }

    public function store(Request $request, TransferPlanService $service): JsonResponse
    {
        $validated = $request->validate([
            ...$this->planRules(),
            'idempotency_key' => ['required', 'string', 'max:100'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);
        $plan = $service->create($this->user($request), $validated);
        $created = $plan->wasRecentlyCreated;

        if ($created) {
            $this->audit($request, 'stock.transfer.plan.create', $plan, [
                'plan_no' => $plan->plan_no,
                'summary' => $plan->result['summary'] ?? null,
                'demand_count' => count($plan->result['demands'] ?? []),
            ]);
        }

        return ApiResponse::success(
            ['plan' => TransferPlanResource::make($plan->load(self::RELATIONS))->resolve($request)],
            $created ? '跨仓调度计划已生成' : '跨仓调度计划幂等重放',
            $created ? 201 : 200,
        );
    }

    public function show(Request $request, TransferPlan $plan): JsonResponse
    {
        if (! $this->canViewPlan($this->user($request), $plan)) {
            throw new AuthorizationException('无权查看该跨仓计划');
        }

        return ApiResponse::success([
            'plan' => TransferPlanResource::make($plan->load(self::RELATIONS))->resolve($request),
        ]);
    }

    public function adjust(Request $request, TransferPlan $plan, TransferPlanService $service): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'demands' => ['required', 'array', 'min:1', 'max:100'],
            'demands.*.target_warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'demands.*.item_id' => ['required', 'integer', Rule::exists('items', 'id')],
            'demands.*.allocations' => ['required', 'array', 'max:100'],
            'demands.*.allocations.*.source_warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'demands.*.allocations.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);
        $adjusted = $service->adjust($this->user($request), $plan, $validated);
        $latestAdjustment = $adjusted->adjustments()->reorder()->orderByDesc('id')->first();

        $this->audit($request, 'stock.transfer.plan.adjust', $adjusted, [
            'plan_no' => $adjusted->plan_no,
            'reason' => $validated['reason'],
            'adjustment_count' => $adjusted->adjustments()->count(),
            'summary' => $adjusted->result['summary'] ?? null,
            'adjustment_id' => $latestAdjustment?->getKey(),
            'original_result' => $latestAdjustment?->original_result,
            'adjusted_result' => $latestAdjustment?->adjusted_result,
        ]);

        return ApiResponse::success([
            'plan' => TransferPlanResource::make($adjusted->load(self::RELATIONS))->resolve($request),
        ], '跨仓调度计划已人工调整');
    }

    public function confirm(Request $request, TransferPlan $plan, TransferPlanService $service): JsonResponse
    {
        $wasConfirmed = $plan->status === TransferPlanStatus::Confirmed;
        $confirmed = $service->confirm($this->user($request), $plan);
        $documents = $confirmed->documents()->get();

        if (! $wasConfirmed) {
            foreach ($documents as $document) {
                $this->audit($request, 'document.transfer.create', $document, [
                    'doc_no' => $document->doc_no,
                    'plan_id' => $confirmed->getKey(),
                    'plan_no' => $confirmed->plan_no,
                ]);
            }

            $this->audit($request, 'stock.transfer.plan.confirm', $confirmed, [
                'plan_no' => $confirmed->plan_no,
                'document_ids' => $documents->pluck('id')->all(),
                'summary' => $confirmed->result['summary'] ?? null,
            ]);
        }

        return ApiResponse::success([
            'plan' => TransferPlanResource::make($confirmed->load(self::RELATIONS))->resolve($request),
        ], $wasConfirmed ? '跨仓计划已确认，调拨单已存在' : '跨仓计划已确认，调拨单已生成');
    }

    /**
     * @return array<string, mixed>
     */
    private function planRules(): array
    {
        return [
            'demands' => ['required', 'array', 'min:1', 'max:100'],
            'demands.*.target_warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'demands.*.item_id' => ['required', 'integer', Rule::exists('items', 'id')],
            'demands.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'demands.*.to_location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')],
            'policy_version_id' => [
                'nullable',
                'integer',
                Rule::exists('transfer_plan_policy_versions', 'id')->where('status', 'published'),
            ],
        ];
    }

    private function canViewPlan(User $user, TransferPlan $plan): bool
    {
        $allowed = $user->allowedWarehouseIds();

        if ($allowed === null) {
            return true;
        }

        $warehouseIds = [];
        $demands = $plan->result['demands'] ?? [];

        if (! is_array($demands)) {
            return false;
        }

        foreach ($demands as $demand) {
            if (! is_array($demand)) {
                continue;
            }

            $warehouseIds[] = (int) ($demand['target_warehouse_id'] ?? 0);
            $allocations = $demand['allocations'] ?? [];

            if (is_array($allocations)) {
                foreach ($allocations as $allocation) {
                    if (is_array($allocation)) {
                        $warehouseIds[] = (int) ($allocation['source_warehouse_id'] ?? 0);
                    }
                }
            }
        }

        $warehouseIds = array_values(array_unique(array_filter($warehouseIds)));

        if ($warehouseIds === []) {
            return $plan->created_by === $user->getKey();
        }

        foreach ($warehouseIds as $warehouseId) {
            if (! in_array($warehouseId, $allowed, true)) {
                return false;
            }
        }

        return true;
    }
}
