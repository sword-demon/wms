<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\AgentAction;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\AgentAuthorizationResource;
use App\Models\AgentAuthorization;
use App\Services\AgentAuthorizationService;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AgentAuthorizationController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $allowed = $user->allowedWarehouseIds();
        $query = AgentAuthorization::query()
            ->with(['user', 'warehouse'])
            ->orderByDesc('id');

        if ($request->filled('warehouse_id')) {
            $warehouseId = $request->integer('warehouse_id');
            WarehouseAccess::assert($user, $warehouseId);
            $query->where('warehouse_id', $warehouseId);
        } elseif ($allowed !== null) {
            $query->whereIn('warehouse_id', $allowed);
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        $rows = $query->get();

        return ApiResponse::success([
            'authorizations' => $rows
                ->map(fn (AgentAuthorization $authorization): array => AgentAuthorizationResource::make($authorization)->resolve($request))
                ->all(),
        ]);
    }

    public function store(Request $request, AgentAuthorizationService $service): JsonResponse
    {
        $actions = array_map(static fn (AgentAction $action): string => $action->value, AgentAction::cases());
        $validated = $request->validate([
            'user_id' => ['required', 'integer', Rule::exists('users', 'id')],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'action' => ['required', 'string', Rule::in($actions)],
            'max_quantity' => ['nullable', 'numeric', 'min:0', 'decimal:0,3'],
        ]);
        $user = $this->user($request);
        WarehouseAccess::assert($user, (int) $validated['warehouse_id']);
        $authorization = $service->grant($user, $validated);
        $authorization->load(['user', 'warehouse']);

        $this->audit($request, 'system.agent_authorization.grant', $authorization, [
            'agent_id' => $authorization->user_id,
            'warehouse_id' => $authorization->warehouse_id,
            'action' => $authorization->action,
            'max_quantity' => $authorization->max_quantity,
        ]);

        return ApiResponse::success(
            ['authorization' => AgentAuthorizationResource::make($authorization)->resolve($request)],
            'Agent 授权已保存',
            201,
        );
    }

    public function revoke(Request $request, AgentAuthorization $authorization, AgentAuthorizationService $service): JsonResponse
    {
        $wasActive = $authorization->is_active;
        $user = $this->user($request);
        WarehouseAccess::assert($user, $authorization->warehouse_id);
        $revoked = $service->revoke($user, $authorization);
        $revoked->load(['user', 'warehouse']);

        if ($wasActive) {
            $this->audit($request, 'system.agent_authorization.revoke', $revoked, [
                'agent_id' => $revoked->user_id,
                'warehouse_id' => $revoked->warehouse_id,
                'action' => $revoked->action,
            ]);
        }

        return ApiResponse::success(
            ['authorization' => AgentAuthorizationResource::make($revoked)->resolve($request)],
            'Agent 授权已撤销',
        );
    }
}
