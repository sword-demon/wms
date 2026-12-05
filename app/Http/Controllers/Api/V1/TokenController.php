<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TokenController extends Controller
{
    /**
     * 当前用户的令牌（登录设备）列表。
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentTokenId = $user->currentAccessToken()->id;

        $tokens = $user->tokens()
            ->orderByRaw('case when id = ? then 0 else 1 end', [$currentTokenId])
            ->orderByDesc('last_used_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($token): array => [
                'id' => $token->id,
                'name' => $token->name,
                'abilities' => $token->abilities,
                'is_current' => $token->id === $currentTokenId,
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
                'created_at' => $token->created_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return ApiResponse::success(['tokens' => $tokens]);
    }

    /**
     * 撤销指定令牌（踢下线）。
     */
    public function destroy(Request $request, int $token): JsonResponse
    {
        $user = $request->user();

        $deleted = $user->tokens()->whereKey($token)->delete();

        if ($deleted === 0) {
            return ApiResponse::error('令牌不存在或无权操作', 404);
        }

        app(AuditLogger::class)->recordForRequest($request, 'auth.token.revoke', null, ['token_id' => $token]);

        return ApiResponse::success(message: '设备已下线');
    }
}
