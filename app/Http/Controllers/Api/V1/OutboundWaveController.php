<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OutboundWaveDecisionType;
use App\Enums\OutboundWaveStatus;
use App\Enums\PickingStrategy;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\OutboundWaveDecisionResource;
use App\Http\Resources\OutboundWaveResource;
use App\Http\Resources\OutboundWaveRuleVersionResource;
use App\Models\OutboundTask;
use App\Models\OutboundWave;
use App\Services\OutboundPickingService;
use App\Services\OutboundWaveService;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OutboundWaveController extends Controller
{
    use ApiHelpers;

    private const RELATIONS = [
        'warehouse',
        'ruleVersion',
        'creator',
        'releaser',
        'canceller',
        'taskLinks.task.document',
        'taskLinks.task.item',
        'taskLinks.task.lot',
        'taskLinks.task.location.zone',
        'decisions.actor',
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $query = OutboundWave::query()
            ->with(['warehouse', 'ruleVersion', 'creator', 'releaser', 'canceller'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        WarehouseAccess::apply($query, $user);

        if ($request->filled('warehouse_id')) {
            $warehouseId = $request->integer('warehouse_id');
            WarehouseAccess::assert($user, $warehouseId);
            $query->where('warehouse_id', $warehouseId);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->string('status')->toString());
        }

        if ($request->filled('picking_strategy')) {
            $query->where('picking_strategy', $request->string('picking_strategy')->toString());
        }

        if ($request->filled('rule_version_id')) {
            $query->where('rule_version_id', $request->integer('rule_version_id'));
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (OutboundWave $wave): array => OutboundWaveResource::make($wave)->resolve($request),
        );
    }

    public function preview(Request $request, OutboundWaveService $service): JsonResponse
    {
        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'rule_version_id' => ['nullable', 'integer', 'exists:outbound_wave_rule_versions,id'],
        ]);
        $result = $service->preview(
            $this->user($request),
            (int) $validated['warehouse_id'],
            isset($validated['rule_version_id']) ? (int) $validated['rule_version_id'] : null,
        );
        $rule = $result['rule_version'];

        return ApiResponse::success([
            'rule_version' => OutboundWaveRuleVersionResource::make($rule)->resolve($request),
            'allowed_strategies' => $rule->rules['allowed_strategies'] ?? [],
            'default_strategy' => $rule->rules['default_strategy'] ?? null,
            'selected' => $result['selected']
                ->map(fn (OutboundTask $task): array => $this->taskSummary($task))
                ->all(),
            'excluded' => array_map(fn (array $excluded): array => $this->taskSummary($excluded['task'])
                + ['reason' => $excluded['reason']], $result['excluded']),
            'strategy_version_id' => $result['strategy_version_id'] ?? null,
            'strategy_used_default' => $result['strategy_used_default'],
            'strategy_fallback_reason' => $result['strategy_fallback_reason'] ?? null,
        ]);
    }

    public function store(Request $request, OutboundWaveService $service): JsonResponse
    {
        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'rule_version_id' => ['nullable', 'integer', 'exists:outbound_wave_rule_versions,id'],
            'picking_strategy' => [
                'nullable',
                'string',
                Rule::in(array_map(static fn (PickingStrategy $strategy): string => $strategy->value, PickingStrategy::cases())),
            ],
            'idempotency_key' => ['required', 'string', 'max:100'],
            'remark' => ['nullable', 'string', 'max:500'],
        ]);
        $wave = $service->create($this->user($request), $validated);
        $wave->load(self::RELATIONS);

        if ($wave->wasRecentlyCreated) {
            $this->audit($request, 'outbound.wave.create', $wave, [
                'wave_no' => $wave->wave_no,
                'warehouse_id' => $wave->warehouse_id,
                'rule_version_id' => $wave->rule_version_id,
                'strategy_version_id' => $wave->strategy_version_id,
                'picking_strategy' => $wave->picking_strategy->value,
                'task_count' => $wave->task_count,
                'planned_quantity' => $wave->planned_quantity,
            ]);
        }

        return ApiResponse::success(
            ['wave' => OutboundWaveResource::make($wave)->resolve($request)],
            '出库波次已创建',
            201,
        );
    }

    public function show(Request $request, OutboundWave $wave): JsonResponse
    {
        WarehouseAccess::assert($this->user($request), $wave->warehouse_id);

        return ApiResponse::success([
            'wave' => OutboundWaveResource::make($wave->load(self::RELATIONS))->resolve($request),
        ]);
    }

    public function release(Request $request, OutboundWave $wave, OutboundWaveService $service): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $wave->warehouse_id);
        $alreadyReleased = $wave->status === OutboundWaveStatus::Released;
        $released = $service->release($user, $wave);

        if (! $alreadyReleased) {
            $this->audit($request, 'outbound.wave.release', $released, [
                'wave_no' => $released->wave_no,
                'task_count' => $released->task_count,
                'planned_quantity' => $released->planned_quantity,
                'released_at' => $released->released_at?->toIso8601String(),
            ]);
        }

        return ApiResponse::success(
            ['wave' => OutboundWaveResource::make($released->load(self::RELATIONS))->resolve($request)],
            '出库波次已释放',
        );
    }

    public function cancel(Request $request, OutboundWave $wave, OutboundWaveService $service): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $wave->warehouse_id);
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $alreadyCancelled = $wave->status === OutboundWaveStatus::Cancelled;
        $cancelled = $service->cancel(
            $user,
            $wave,
            isset($validated['reason']) ? (string) $validated['reason'] : null,
        );

        if (! $alreadyCancelled) {
            $this->audit($request, 'outbound.wave.cancel', $cancelled, [
                'wave_no' => $cancelled->wave_no,
                'reason' => $cancelled->cancel_reason,
                'planned_quantity' => $cancelled->planned_quantity,
            ]);
        }

        return ApiResponse::success(
            ['wave' => OutboundWaveResource::make($cancelled->load(self::RELATIONS))->resolve($request)],
            '出库波次已取消',
        );
    }

    public function pickingPlan(Request $request, OutboundWave $wave, OutboundPickingService $service): JsonResponse
    {
        WarehouseAccess::assert($this->user($request), $wave->warehouse_id);
        $validated = $request->validate([
            'strategy' => [
                'nullable',
                'string',
                Rule::in(array_map(static fn (PickingStrategy $strategy): string => $strategy->value, PickingStrategy::cases())),
            ],
        ]);
        $plan = $service->plan(
            $wave,
            isset($validated['strategy']) ? (string) $validated['strategy'] : null,
        );

        return ApiResponse::success(array_merge([
            'wave' => OutboundWaveResource::make($wave->load(self::RELATIONS))->resolve($request),
        ], $plan));
    }

    public function override(Request $request, OutboundWave $wave, OutboundPickingService $service): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $wave->warehouse_id);
        $validated = $request->validate([
            'type' => [
                'required',
                'string',
                Rule::in(array_map(
                    static fn (OutboundWaveDecisionType $type): string => $type->value,
                    OutboundWaveDecisionType::cases(),
                )),
            ],
            'selected' => ['required', 'array', 'min:1'],
            'selected.*' => ['integer', 'distinct'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $decision = $service->override(
            $user,
            $wave,
            (string) $validated['type'],
            $validated['selected'],
            (string) $validated['reason'],
        );
        $decision->load('actor');

        $this->audit($request, 'outbound.wave.override', $decision, [
            'outbound_wave_id' => $wave->id,
            'wave_no' => $wave->wave_no,
            'decision_type' => $decision->decision_type->value,
            'override_reason' => $decision->override_reason,
        ]);

        return ApiResponse::success(
            ['decision' => OutboundWaveDecisionResource::make($decision)->resolve($request)],
            '人工覆盖已记录',
            201,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function taskSummary(OutboundTask $task): array
    {
        return [
            'task_id' => $task->getKey(),
            'task_no' => $task->task_no,
            'warehouse_id' => $task->warehouse_id,
            'document_id' => $task->document_id,
            'document_no' => $task->document?->doc_no,
            'document_line_id' => $task->document_line_id,
            'priority' => $task->priority,
            'planned_quantity' => $task->planned_quantity,
            'status' => $task->status->value,
            'created_at' => $task->created_at?->toIso8601String(),
        ];
    }
}
