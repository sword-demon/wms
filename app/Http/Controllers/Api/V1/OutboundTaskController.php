<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OutboundTaskStatus;
use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\OutboundTaskManualItemResource;
use App\Http\Resources\OutboundTaskResource;
use App\Jobs\ShipOutboundTaskJob;
use App\Models\OutboundTask;
use App\Models\OutboundTaskEvent;
use App\Models\OutboundTaskManualItem;
use App\Services\OutboundPickingExecutionService;
use App\Services\OutboundTaskManualService;
use App\Services\OutboundTaskService;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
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
        'claimer',
        'reviewer',
        'shipper',
        'canceller',
        'events',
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

    public function claim(Request $request, OutboundTask $task, OutboundPickingExecutionService $execution): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $task->warehouse_id);
        $alreadyClaimed = $task->status === OutboundTaskStatus::InProgress
            && $task->claimed_by === $user->getKey();
        $claimed = $execution->claim($user, $task);

        if (! $alreadyClaimed) {
            $this->audit($request, 'outbound.task.claim', $claimed, [
                'task_no' => $claimed->task_no,
                'document_id' => $claimed->document_id,
            ]);
        }

        return ApiResponse::success([
            'task' => OutboundTaskResource::make($claimed->load(self::RELATIONS))->resolve($request),
        ], '出库任务已领取');
    }

    public function recordPick(Request $request, OutboundTask $task, OutboundPickingExecutionService $execution): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $task->warehouse_id);
        $validated = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ]);
        $key = trim((string) $validated['idempotency_key']);
        $replay = OutboundTaskEvent::query()->where('idempotency_key', $key)->exists();
        $updated = $execution->recordPick($user, $task, (string) $validated['quantity'], $key);

        if (! $replay) {
            $this->audit($request, 'outbound.task.pick', $updated, [
                'task_no' => $updated->task_no,
                'quantity' => (string) $validated['quantity'],
                'picked_quantity' => $updated->picked_quantity,
                'remaining_quantity' => $updated->remaining_quantity,
                'status' => $updated->status->value,
            ]);
        }

        return ApiResponse::success([
            'task' => OutboundTaskResource::make($updated->load(self::RELATIONS))->resolve($request),
        ], '拣货数量已记录');
    }

    public function reportShort(Request $request, OutboundTask $task, OutboundPickingExecutionService $execution): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $task->warehouse_id);
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['required', 'string', 'max:100'],
        ]);
        $key = trim((string) $validated['idempotency_key']);
        $replay = OutboundTaskEvent::query()->where('idempotency_key', $key)->exists();
        $updated = $execution->reportShort($user, $task, (string) $validated['reason'], $key);

        if (! $replay) {
            $this->audit($request, 'outbound.task.short', $updated, [
                'task_no' => $updated->task_no,
                'reason' => $updated->short_reason,
                'short_quantity' => $updated->short_quantity,
                'status' => $updated->status->value,
            ]);
        }

        return ApiResponse::success([
            'task' => OutboundTaskResource::make($updated->load(self::RELATIONS))->resolve($request),
        ], '短拣已登记');
    }

    public function review(Request $request, OutboundTask $task, OutboundPickingExecutionService $execution): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $task->warehouse_id);
        $alreadyReviewed = in_array($task->status, [OutboundTaskStatus::Reviewed, OutboundTaskStatus::Completed], true);
        $reviewed = $execution->review($user, $task);

        if (! $alreadyReviewed) {
            $this->audit($request, 'outbound.task.review', $reviewed, [
                'task_no' => $reviewed->task_no,
                'picked_quantity' => $reviewed->picked_quantity,
                'status' => $reviewed->status->value,
            ]);
        }

        return ApiResponse::success([
            'task' => OutboundTaskResource::make($reviewed->load(self::RELATIONS))->resolve($request),
        ], '出库任务已复核');
    }

    public function ship(Request $request, OutboundTask $task, OutboundPickingExecutionService $execution): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $task->warehouse_id);
        $validated = $request->validate([
            'queue' => ['nullable', 'boolean'],
        ]);

        if ($request->boolean('queue')) {
            if ($task->status === OutboundTaskStatus::Completed) {
                return ApiResponse::success(
                    ['queued' => false, 'task_id' => $task->getKey(), 'status' => 'completed'],
                    '出库任务已发货',
                );
            }

            if ($task->status === OutboundTaskStatus::Cancelled) {
                throw new BusinessRuleException('任务已取消，不能发货');
            }

            if (! in_array($task->status, [OutboundTaskStatus::Reviewed, OutboundTaskStatus::Exception], true)
                || $task->reviewed_at === null) {
                throw new BusinessRuleException('任务未完成复核，不能发货');
            }

            ShipOutboundTaskJob::dispatch($task->getKey(), $user->getKey());

            return ApiResponse::success(
                ['queued' => true, 'task_id' => $task->getKey()],
                '出库任务发货已进入队列',
                202,
            );
        }

        $alreadyShipped = $task->status === OutboundTaskStatus::Completed;
        $shipped = $execution->ship($user, $task);

        if (! $alreadyShipped) {
            $this->audit($request, 'outbound.task.ship', $shipped, [
                'task_no' => $shipped->task_no,
                'document_id' => $shipped->document_id,
                'quantity' => $shipped->picked_quantity,
            ]);
        }

        return ApiResponse::success([
            'task' => OutboundTaskResource::make($shipped->load(self::RELATIONS))->resolve($request),
        ], '出库任务已发货');
    }

    public function cancel(Request $request, OutboundTask $task, OutboundPickingExecutionService $execution): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $task->warehouse_id);
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $alreadyCancelled = $task->status === OutboundTaskStatus::Cancelled;
        $cancelled = $execution->cancel(
            $user,
            $task,
            isset($validated['reason']) ? (string) $validated['reason'] : null,
        );

        if (! $alreadyCancelled) {
            $this->audit($request, 'outbound.task.cancel', $cancelled, [
                'task_no' => $cancelled->task_no,
                'reason' => $cancelled->cancel_reason,
                'cancelled_quantity' => $cancelled->cancelled_quantity,
            ]);
        }

        return ApiResponse::success([
            'task' => OutboundTaskResource::make($cancelled->load(self::RELATIONS))->resolve($request),
        ], '出库任务已取消');
    }

    public function resumePick(Request $request, OutboundTask $task, OutboundPickingExecutionService $execution): JsonResponse
    {
        $user = $this->user($request);
        WarehouseAccess::assert($user, $task->warehouse_id);
        $resumed = $execution->resumePick($user, $task);

        $this->audit($request, 'outbound.task.resume_pick', $resumed, [
            'task_no' => $resumed->task_no,
            'remaining_quantity' => $resumed->remaining_quantity,
            'status' => $resumed->status->value,
        ]);

        return ApiResponse::success([
            'task' => OutboundTaskResource::make($resumed->load(self::RELATIONS))->resolve($request),
        ], '已恢复拣货');
    }

    public function manualQueue(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $validated = $request->validate([
            'warehouse_id' => ['nullable', 'integer', 'exists:warehouses,id'],
            'status' => ['nullable', 'string', 'in:open,resolved,all'],
        ]);
        $query = OutboundTaskManualItem::query()
            ->with(['task:id,task_no,status', 'warehouse:id,code,name', 'actor:id,name'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
        $allowed = $user->allowedWarehouseIds();

        if ($allowed !== null) {
            $query->where(function ($scope) use ($allowed, $user): void {
                $scope->whereIn('warehouse_id', $allowed)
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
            fn (OutboundTaskManualItem $item): array => OutboundTaskManualItemResource::make($item)->resolve($request),
        );
    }

    public function manualResolve(
        Request $request,
        OutboundTaskManualItem $item,
        OutboundTaskManualService $manual,
    ): JsonResponse {
        $user = $this->user($request);

        if ($item->warehouse_id !== null) {
            WarehouseAccess::assert($user, $item->warehouse_id);
        } elseif (! $user->isSuperAdmin() && $item->actor_id !== $user->getKey()) {
            throw new AuthorizationException('没有权限处理该人工条目');
        }

        $alreadyResolved = $item->status === 'resolved';
        $validated = $request->validate([
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $resolved = $manual->resolveItem(
            $user,
            $item,
            isset($validated['note']) ? (string) $validated['note'] : null,
        );
        $resolved->load(['task:id,task_no,status', 'warehouse:id,code,name', 'actor:id,name']);

        if (! $alreadyResolved) {
            $this->audit($request, 'outbound.task.resolve', $resolved, [
                'command' => $resolved->command,
                'resolution_note' => $resolved->resolution_note,
            ]);
        }

        return ApiResponse::success([
            'item' => OutboundTaskManualItemResource::make($resolved)->resolve($request),
        ], '人工处理条目已解决');
    }
}
