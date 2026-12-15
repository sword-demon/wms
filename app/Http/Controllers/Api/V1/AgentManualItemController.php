<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\AgentManualItemResource;
use App\Models\AgentManualItem;
use App\Services\AgentManualService;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AgentManualItemController extends Controller
{
    use ApiHelpers;

    private const RELATIONS = [
        'command',
        'decision',
        'agent',
        'triggeredBy',
        'warehouse',
        'resolver',
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'min:1'],
            'status' => ['nullable', 'string', 'in:open,resolved,all'],
            'agent_id' => ['nullable', 'integer', 'min:1'],
            'action' => ['nullable', 'string', 'max:80'],
            'error_code' => ['nullable', 'string', 'max:50'],
        ]);
        $query = AgentManualItem::query()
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

        $status = $validated['status'] ?? 'open';

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        foreach (['agent_id', 'action', 'error_code'] as $filter) {
            if (isset($validated[$filter])) {
                $query->where($filter, $validated[$filter]);
            }
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (AgentManualItem $item): array => AgentManualItemResource::make($item)->resolve($request),
        );
    }

    public function show(Request $request, AgentManualItem $manualItem): JsonResponse
    {
        $user = $this->user($request);

        if ($manualItem->warehouse_id !== null) {
            WarehouseAccess::assert($user, $manualItem->warehouse_id);
        }

        return ApiResponse::success([
            'manual_item' => AgentManualItemResource::make($manualItem->load(self::RELATIONS))->resolve($request),
        ]);
    }

    public function resolve(
        Request $request,
        AgentManualItem $manualItem,
        AgentManualService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $wasResolved = $manualItem->status === 'resolved';
        $resolved = $service->resolve($this->user($request), $manualItem, $validated['note'] ?? null);

        if (! $wasResolved) {
            $this->audit($request, 'agent.manual_item.resolve', $resolved, [
                'agent_command_id' => $resolved->agent_command_id,
                'action' => $resolved->action,
                'warehouse_id' => $resolved->warehouse_id,
                'resolution_note' => $resolved->resolution_note,
            ]);
        }

        return ApiResponse::success([
            'manual_item' => AgentManualItemResource::make($resolved->load(self::RELATIONS))->resolve($request),
        ], 'Agent 人工处理项已处理');
    }
}
