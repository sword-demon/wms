<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\OutboundTaskResource;
use App\Models\OutboundTask;
use App\Services\OutboundTaskService;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OutboundTaskController extends Controller
{
    use ApiHelpers;

    private const RELATIONS = [
        'warehouse',
        'document',
        'documentLine',
        'reservation',
        'item',
        'lot',
        'location.zone',
        'currentWave',
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $query = OutboundTask::query()
            ->with(self::RELATIONS)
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

        if ($request->filled('document_id')) {
            $query->where('document_id', $request->integer('document_id'));
        }

        if ($request->filled('current_wave_id')) {
            $query->where('current_wave_id', $request->integer('current_wave_id'));
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (OutboundTask $task): array => OutboundTaskResource::make($task)->resolve($request),
        );
    }

    public function show(Request $request, OutboundTask $task): JsonResponse
    {
        WarehouseAccess::assert($this->user($request), $task->warehouse_id);

        return ApiResponse::success([
            'task' => OutboundTaskResource::make($task->load(self::RELATIONS))->resolve($request),
        ]);
    }

    public function store(Request $request, OutboundTaskService $service): JsonResponse
    {
        $validated = $request->validate([
            'document_line_id' => ['required', 'integer', 'exists:document_lines,id'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:100'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);
        $task = $service->createFromDocumentLine(
            $this->user($request),
            (int) $validated['document_line_id'],
            (int) ($validated['priority'] ?? 0),
            isset($validated['idempotency_key']) ? (string) $validated['idempotency_key'] : null,
        );
        $task->load(self::RELATIONS);

        if ($task->wasRecentlyCreated) {
            $this->audit($request, 'outbound.task.create', $task, [
                'task_no' => $task->task_no,
                'document_line_id' => $task->document_line_id,
                'planned_quantity' => $task->planned_quantity,
                'priority' => $task->priority,
            ]);
        }

        return ApiResponse::success(
            ['task' => OutboundTaskResource::make($task)->resolve($request)],
            '出库任务已创建',
            201,
        );
    }

    public function generate(Request $request, OutboundTaskService $service): JsonResponse
    {
        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
        ]);
        $result = $service->generateFromReservations(
            $this->user($request),
            (int) $validated['warehouse_id'],
        );
        $tasks = [];

        foreach ($result['tasks'] as $task) {
            $tasks[] = OutboundTaskResource::make($task->load(self::RELATIONS))->resolve($request);
        }

        if ($result['tasks']->isNotEmpty()) {
            $this->audit($request, 'outbound.task.generate', null, [
                'warehouse_id' => (int) $validated['warehouse_id'],
                'created_task_ids' => $result['tasks']->map(static fn (OutboundTask $task): int => (int) $task->getKey())->all(),
                'created_count' => $result['tasks']->count(),
                'skipped' => $result['skipped'],
            ]);
        }

        return ApiResponse::success([
            'tasks' => $tasks,
            'created_count' => count($tasks),
            'skipped' => $result['skipped'],
        ], '出库任务已生成', $tasks === [] ? 200 : 201);
    }
}
