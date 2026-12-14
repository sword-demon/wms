<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\InboundTaskStatus;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\InboundTaskManualItemResource;
use App\Http\Resources\InboundTaskResource;
use App\Http\Resources\InboundTaskRuleVersionResource;
use App\Jobs\PlanInboundTasksJob;
use App\Models\InboundTask;
use App\Models\InboundTaskEvent;
use App\Models\InboundTaskManualItem;
use App\Services\InboundTaskService;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InboundTaskController extends Controller
{
    use ApiHelpers;

    private const RELATIONS = [
        'warehouse',
        'ruleVersion',
        'assignee',
        'sources.document',
        'sources.documentLine',
        'sources.item',
        'sources.lot',
        'sources.location',
        'events',
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $query = InboundTask::query()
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

        if ($request->filled('assigned_to')) {
            $query->where('assigned_to', $request->integer('assigned_to'));
        }

        if ($request->filled('origin')) {
            $query->where('origin', $request->string('origin')->toString());
        }

        if ($request->filled('rule_version_id')) {
            $query->where('rule_version_id', $request->integer('rule_version_id'));
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (InboundTask $task): array => InboundTaskResource::make($task)->resolve($request),
        );
    }

    public function show(Request $request, InboundTask $task): JsonResponse
    {
        WarehouseAccess::assert($this->user($request), $task->warehouse_id);

        return ApiResponse::success([
            'task' => InboundTaskResource::make($task->load(self::RELATIONS))->resolve($request),
        ]);
    }

    public function aggregate(Request $request, InboundTaskService $service): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'rule_version_id' => ['nullable', 'integer', 'exists:inbound_task_rule_versions,id'],
            'queue' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);
        $warehouseId = isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;
        $ruleVersionId = isset($validated['rule_version_id']) ? (int) $validated['rule_version_id'] : null;
        $idempotencyKey = isset($validated['idempotency_key'])
            ? trim((string) $validated['idempotency_key'])
            : null;
        $idempotencyKey = $idempotencyKey === '' ? null : $idempotencyKey;

        if ($warehouseId !== null) {
            WarehouseAccess::assert($user, $warehouseId);
        }

        if ($request->boolean('queue')) {
            PlanInboundTasksJob::dispatch(
                $user->getKey(),
                $warehouseId,
                $ruleVersionId,
                $idempotencyKey,
            );

            return ApiResponse::success(
                ['queued' => true, 'warehouse_id' => $warehouseId, 'rule_version_id' => $ruleVersionId],
                '入库任务聚合已进入队列',
                202,
            );
        }

        $result = $service->aggregate($user, $warehouseId, $ruleVersionId, $idempotencyKey);
        $tasks = [];

        foreach ($result['tasks'] as $task) {
            $task->load(self::RELATIONS);

            if (! $result['replayed']) {
                $this->audit($request, 'inbound.task.aggregate', $task, [
                    'task_no' => $task->task_no,
                    'rule_version_id' => $task->rule_version_id,
                    'strategy_version_id' => $task->strategy_version_id,
                    'origin' => $task->origin->value,
                    'planned_quantity' => $task->planned_quantity,
                ]);
            }

            $tasks[] = InboundTaskResource::make($task)->resolve($request);
        }

        return ApiResponse::success([
            'tasks' => $tasks,
            'rule_version' => InboundTaskRuleVersionResource::make($result['rule_version'])->resolve($request),
            'eligible_lines' => $result['eligible_lines'],
            'skipped_lines' => $result['skipped_lines'],
            'created_count' => count($tasks),
            'replayed' => $result['replayed'],
            'strategy_version_id' => $result['strategy_version_id'] ?? null,
            'strategy_used_default' => $result['strategy_used_default'],
            'strategy_fallback_reason' => $result['strategy_fallback_reason'] ?? null,
        ], '入库任务聚合完成', ($tasks !== [] && ! $result['replayed']) ? 201 : 200);
    }

    public function store(Request $request, InboundTaskService $service): JsonResponse
    {
        $validated = $request->validate([
            'warehouse_id' => ['required', 'integer', 'exists:warehouses,id'],
            'rule_version_id' => ['nullable', 'integer', 'exists:inbound_task_rule_versions,id'],
            'idempotency_key' => ['required', 'string', 'max:100'],
            'remark' => ['nullable', 'string', 'max:500'],
            'sources' => ['required', 'array', 'min:1'],
            'sources.*.document_line_id' => ['required', 'integer', 'distinct', 'exists:document_lines,id'],
            'sources.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
        ]);
        $validated['idempotency_key'] = trim($validated['idempotency_key']);
        $replayed = InboundTask::query()
            ->where('idempotency_key', $validated['idempotency_key'])
            ->exists();
        $task = $service->createSplit($this->user($request), $validated);
        $task->load(self::RELATIONS);

        if (! $replayed) {
            $this->audit($request, 'inbound.task.create', $task, [
                'task_no' => $task->task_no,
                'origin' => $task->origin->value,
                'planned_quantity' => $task->planned_quantity,
                'sources' => $task->sources->count(),
                'idempotency_key' => $task->idempotency_key,
            ]);
        }

        return ApiResponse::success(
            ['task' => InboundTaskResource::make($task)->resolve($request)],
            '入库任务已创建',
            201,
        );
    }

    public function assign(Request $request, InboundTask $task, InboundTaskService $service): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $task->warehouse_id);
        $validated = $request->validate([
            'user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        $wasAssigned = $task->assigned_to !== null;
        $assigned = $service->assign(
            $user,
            $task,
            isset($validated['user_id']) ? (int) $validated['user_id'] : null,
        );

        if (! $wasAssigned) {
            $this->audit($request, 'inbound.task.assign', $assigned, [
                'task_no' => $assigned->task_no,
                'assignee_id' => $assigned->assigned_to,
                'method' => isset($validated['user_id']) ? 'explicit' : 'load_balanced',
            ]);
        }

        return ApiResponse::success(
            ['task' => InboundTaskResource::make($assigned->load(self::RELATIONS))->resolve($request)],
            '入库任务已分配',
        );
    }

    public function progress(Request $request, InboundTask $task, InboundTaskService $service): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $task->warehouse_id);
        $validated = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ]);
        $key = trim((string) $validated['idempotency_key']);
        $replay = InboundTaskEvent::query()
            ->where('idempotency_key', $key)
            ->exists();
        $updated = $service->progress(
            $user,
            $task,
            (string) $validated['quantity'],
            $key,
        );

        if (! $replay) {
            $this->audit($request, 'inbound.task.progress', $updated, [
                'task_no' => $updated->task_no,
                'quantity' => (string) $validated['quantity'],
                'status' => $updated->status->value,
                'completed_quantity' => $updated->completed_quantity,
                'remaining_quantity' => $updated->remaining_quantity,
            ]);
        }

        return ApiResponse::success(
            ['task' => InboundTaskResource::make($updated->load(self::RELATIONS))->resolve($request)],
            '任务进度已登记',
        );
    }

    public function cancel(Request $request, InboundTask $task, InboundTaskService $service): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $task->warehouse_id);
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);
        $wasCancelled = $task->status === InboundTaskStatus::Cancelled;
        $key = isset($validated['idempotency_key'])
            ? trim((string) $validated['idempotency_key'])
            : null;
        $key = $key === '' ? null : $key;
        $cancelled = $service->cancel(
            $user,
            $task,
            isset($validated['reason']) ? (string) $validated['reason'] : null,
            $key,
        );

        if (! $wasCancelled) {
            $this->audit($request, 'inbound.task.cancel', $cancelled, [
                'task_no' => $cancelled->task_no,
                'reason' => $cancelled->cancel_reason,
                'cancelled_quantity' => $cancelled->cancelled_quantity,
                'completed_quantity' => $cancelled->completed_quantity,
            ]);
        }

        return ApiResponse::success(
            ['task' => InboundTaskResource::make($cancelled->load(self::RELATIONS))->resolve($request)],
            '入库任务已取消',
        );
    }

    public function suggestions(Request $request, InboundTaskService $service): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'rule_version_id' => ['nullable', 'integer', 'exists:inbound_task_rule_versions,id'],
        ]);
        $warehouseId = isset($validated['warehouse_id']) ? (int) $validated['warehouse_id'] : null;
        $ruleVersionId = isset($validated['rule_version_id']) ? (int) $validated['rule_version_id'] : null;

        if ($warehouseId !== null) {
            WarehouseAccess::assert($user, $warehouseId);
        }

        $suggestion = $service->suggest($user, $warehouseId, $ruleVersionId);

        return ApiResponse::success([
            'executed' => false,
            'rule_version' => InboundTaskRuleVersionResource::make($suggestion['rule_version'])->resolve($request),
            'proposed_tasks' => $suggestion['proposed_tasks'],
            'assignment_suggestions' => $suggestion['assignment_suggestions'],
            'strategy_version_id' => $suggestion['strategy_version_id'] ?? null,
            'strategy_used_default' => $suggestion['strategy_used_default'],
            'strategy_fallback_reason' => $suggestion['strategy_fallback_reason'] ?? null,
        ], '入库任务与分配建议');
    }

    public function manualQueue(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'status' => ['nullable', 'string', 'in:open,resolved,all'],
        ]);
        $query = InboundTaskManualItem::query()
            ->with(['task:id,task_no,status', 'warehouse:id,code,name', 'actor:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        $allowedWarehouseIds = $user->allowedWarehouseIds();

        if ($allowedWarehouseIds !== null) {
            $query->where(function ($scope) use ($allowedWarehouseIds, $user): void {
                $scope->whereIn('warehouse_id', $allowedWarehouseIds)
                    ->orWhere(function ($owned) use ($user): void {
                        $owned->whereNull('warehouse_id')->where('actor_id', $user->getKey());
                    });
            });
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

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (InboundTaskManualItem $item): array => InboundTaskManualItemResource::make($item)->resolve($request),
        );
    }
}
