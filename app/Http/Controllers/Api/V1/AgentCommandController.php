<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AgentAction;
use App\Enums\AgentCommandStatus;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\AgentCommandResource;
use App\Models\AgentCommand;
use App\Services\AgentExecutionService;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AgentCommandController extends Controller
{
    use ApiHelpers;

    private const RELATIONS = [
        'agent',
        'triggeredBy',
        'warehouse',
        'latestManualItem',
    ];

    public function store(Request $request, AgentExecutionService $service): JsonResponse
    {
        $validated = $request->validate([
            'agent_id' => ['nullable', 'integer', Rule::exists('users', 'id')],
            'action' => ['required', 'string', Rule::enum(AgentAction::class)],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'payload' => ['nullable', 'array'],
            'idempotency_key' => ['required', 'string', 'max:100'],
            'queue' => ['nullable', 'boolean'],
        ]);
        $result = $service->submit($this->user($request), $validated);
        $command = $result['command']->load(self::RELATIONS);
        $replayed = $result['replayed'];
        $queued = $result['queued'];
        $status = $queued ? 202 : ($replayed ? 200 : 201);
        $message = match (true) {
            $queued => 'Agent 执行命令已进入队列',
            $replayed => 'Agent 执行命令幂等重放',
            default => 'Agent 执行命令已处理',
        };

        return ApiResponse::success([
            'command' => AgentCommandResource::make($command)->resolve($request),
            'replayed' => $replayed,
            'queued' => $queued,
        ], $message, $status);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'agent_id' => ['nullable', 'integer', 'min:1'],
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'action' => ['nullable', 'string', Rule::enum(AgentAction::class)],
            'status' => ['nullable', 'string', Rule::enum(AgentCommandStatus::class)],
            'error_code' => ['nullable', 'string', 'max:50'],
        ]);

        if ($user->is_agent) {
            if (isset($validated['agent_id']) && (int) $validated['agent_id'] !== $user->getKey()) {
                throw new AuthorizationException('Agent 只能查看自己的执行命令');
            }

            $validated['agent_id'] = $user->getKey();
        } elseif (! $user->hasPermission('agent.command.view')) {
            throw new AuthorizationException('没有权限查看 Agent 执行命令');
        }

        $query = AgentCommand::query()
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

        foreach (['agent_id', 'action', 'status', 'error_code'] as $filter) {
            if (isset($validated[$filter])) {
                $query->where($filter, $validated[$filter]);
            }
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (AgentCommand $command): array => AgentCommandResource::make($command)->resolve($request),
        );
    }

    public function show(Request $request, AgentCommand $command): JsonResponse
    {
        $user = $this->user($request);

        if ($user->is_agent && $command->agent_id !== $user->getKey()) {
            throw new AuthorizationException('Agent 只能查看自己的执行命令');
        }

        if (! $user->is_agent && ! $user->hasPermission('agent.command.view')) {
            throw new AuthorizationException('没有权限查看 Agent 执行命令');
        }

        WarehouseAccess::assert($user, $command->warehouse_id);

        return ApiResponse::success([
            'command' => AgentCommandResource::make($command->load(self::RELATIONS))->resolve($request),
        ]);
    }
}
