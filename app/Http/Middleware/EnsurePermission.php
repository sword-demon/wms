<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * 按权限码拦截接口；超级管理员拥有全部权限码。
 */
class EnsurePermission
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$codes): Response
    {
        $user = $request->user();

        if ($user === null) {
            return ApiResponse::error('未登录或登录已过期', 401);
        }

        foreach ($codes as $code) {
            if (($user->is_agent && in_array($code, [
                'agent.execution.run',
                'agent.command.view',
                'stock.transfer.plan.confirm',
            ], true))
                || $user->hasPermission($code)) {
                return $next($request);
            }
        }

        return ApiResponse::error('没有权限执行该操作', 403);
    }
}
