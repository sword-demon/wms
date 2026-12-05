<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\ApiResponse;
use App\Support\AuditActions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditLogController extends Controller
{
    use ApiHelpers;

    /**
     * 审计日志查询：按操作人、动作、目标与时间范围筛选。
     */
    public function index(Request $request): JsonResponse
    {
        $query = AuditLog::query()
            ->with('user:id,name,email')
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->integer('user_id'));
        }

        if ($request->filled('action')) {
            $query->where('action', $request->string('action')->toString());
        }

        if ($request->filled('target_type')) {
            $query->where('target_type', $request->string('target_type')->toString());
        }

        if ($request->filled('target_id')) {
            $query->where('target_id', $request->integer('target_id'));
        }

        if ($request->filled('q')) {
            $query->where('action', 'like', '%'.$request->string('q')->toString().'%');
        }

        if ($request->filled('date_from')) {
            $query->where('created_at', '>=', $request->date('date_from')->startOfDay());
        }

        if ($request->filled('date_to')) {
            $query->where('created_at', '<=', $request->date('date_to')->endOfDay());
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated($paginator, fn (AuditLog $log): array => [
            'id' => $log->id,
            'user' => $log->user === null ? null : [
                'id' => $log->user->id,
                'name' => $log->user->name,
                'email' => $log->user->email,
            ],
            'action' => $log->action,
            'action_label' => AuditActions::label($log->action),
            'target_type' => $log->target_type,
            'target_id' => $log->target_id,
            'payload' => $log->payload,
            'ip' => $log->ip,
            'created_at' => $log->created_at->toIso8601String(),
        ]);
    }
}
