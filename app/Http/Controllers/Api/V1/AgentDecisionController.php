<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AgentDecisionStatus;
use App\Enums\StrategyType;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\AgentDecisionResource;
use App\Models\AgentDecision;
use App\Services\AgentDecisionService;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AgentDecisionController extends Controller
{
    use ApiHelpers;

    private const RELATIONS = [
        'warehouse',
        'triggeredBy',
        'agent',
        'strategyVersion',
        'overriddenBy',
    ];

    public function store(Request $request, AgentDecisionService $service): JsonResponse
    {
        $validated = $request->validate([
            'scenario' => ['required', 'string', Rule::enum(StrategyType::class)],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'parameters' => ['nullable', 'array'],
            'agent_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);
        $result = $service->generate($this->user($request), $validated);
        $decision = $result['decision']->load(self::RELATIONS);
        $replayed = $result['replayed'];

        if (! $replayed) {
            $this->audit($request, 'agent.decision.generate', $decision, [
                'scenario' => $decision->scenario->value,
                'warehouse_id' => $decision->warehouse_id,
                'status' => $decision->status->value,
                'error_code' => $decision->error_code,
                'provider' => $decision->provider,
                'model' => $decision->model,
                'prompt_version' => $decision->prompt_version,
                'strategy_version_id' => $decision->strategy_version_id,
                'attempts' => $decision->attempts,
            ]);
        }

        return ApiResponse::success([
            'decision' => AgentDecisionResource::make($decision)->resolve($request),
            'replayed' => $replayed,
        ], $replayed ? 'Agent 建议幂等重放' : 'Agent 建议已生成', $replayed ? 200 : 201);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'scenario' => ['nullable', 'string', Rule::enum(StrategyType::class)],
            'status' => ['nullable', 'string', Rule::enum(AgentDecisionStatus::class)],
            'agent_id' => ['nullable', 'integer', 'min:1'],
            'triggered_by' => ['nullable', 'integer', 'min:1'],
            'model' => ['nullable', 'string', 'max:100'],
            'prompt_version' => ['nullable', 'string', 'max:50'],
            'strategy_version_id' => ['nullable', 'integer', 'min:1'],
            'error_code' => ['nullable', 'string', 'max:50'],
            'overridden' => ['nullable', 'boolean'],
        ]);
        $query = AgentDecision::query()
            ->with(self::RELATIONS)
            ->orderByDesc('id');
        $allowed = $user->allowedWarehouseIds();

        if ($allowed !== null) {
            $query->whereIn('warehouse_id', $allowed);
        }

        if (isset($validated['warehouse_id'])) {
            $warehouseId = (int) $validated['warehouse_id'];
            WarehouseAccess::assert($user, $warehouseId);
            $query->where('warehouse_id', $warehouseId);
        }

        foreach (['scenario', 'status', 'agent_id', 'triggered_by', 'model', 'prompt_version', 'strategy_version_id', 'error_code'] as $filter) {
            if (isset($validated[$filter])) {
                $query->where($filter, $validated[$filter]);
            }
        }

        if (array_key_exists('overridden', $validated) && $validated['overridden'] !== null) {
            $validated['overridden']
                ? $query->whereNotNull('overridden_at')
                : $query->whereNull('overridden_at');
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (AgentDecision $decision): array => AgentDecisionResource::make($decision)->resolve($request),
        );
    }

    public function show(Request $request, AgentDecision $decision): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $decision->warehouse_id);

        return ApiResponse::success([
            'decision' => AgentDecisionResource::make($decision->load(self::RELATIONS))->resolve($request),
        ]);
    }

    public function override(
        Request $request,
        AgentDecision $decision,
        AgentDecisionService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'selected' => ['present', 'array', 'max:100'],
            'reason' => ['required', 'string', 'max:500'],
        ]);
        $user = $this->user($request);
        WarehouseAccess::assert($user, $decision->warehouse_id);
        $overridden = $service->override($user, $decision, $validated);

        $this->audit($request, 'agent.decision.override', $overridden, [
            'scenario' => $overridden->scenario->value,
            'warehouse_id' => $overridden->warehouse_id,
            'reason' => $validated['reason'],
            'selected' => $validated['selected'],
            'overridden_by' => $user->getKey(),
        ]);

        return ApiResponse::success([
            'decision' => AgentDecisionResource::make($overridden->load(self::RELATIONS))->resolve($request),
        ], 'Agent 建议人工覆盖已记录');
    }
}
