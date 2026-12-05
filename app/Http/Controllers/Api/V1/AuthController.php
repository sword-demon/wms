<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    /**
     * 登录并签发访问令牌。
     */
    public function login(LoginRequest $request, AuditLogger $audit): JsonResponse
    {
        $email = $request->string('email')->toString();
        $password = $request->string('password')->toString();

        $user = User::query()->where('email', $email)->first();

        if (! $user || ! Hash::check($password, $user->password)) {
            $audit->record(null, 'auth.login_failed', null, ['email' => $email, 'reason' => 'credentials'], $request);

            return ApiResponse::error('邮箱或密码错误', 401);
        }

        if (! $user->is_active) {
            $audit->record($user, 'auth.login_failed', $user, ['email' => $email, 'reason' => 'inactive'], $request);

            return ApiResponse::error('账号已被停用', 403);
        }

        $expiration = config('sanctum.expiration');
        $expiresAt = $expiration === null ? null : now()->addMinutes((int) $expiration);

        $token = $user->createToken(
            $request->string('device_name')->toString(),
            ['*'],
            $expiresAt,
        );

        $audit->record($user, 'auth.login', $user, ['device_name' => $request->string('device_name')->toString()], $request);

        return ApiResponse::success([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt?->toIso8601String(),
            'user' => UserResource::make($user->load(['role.permissions', 'warehouses']))->resolve($request),
        ], '登录成功');
    }

    /**
     * 获取当前登录用户。
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();
        $currentToken = $user->currentAccessToken();

        return ApiResponse::success([
            'user' => UserResource::make($user->load(['role.permissions', 'warehouses']))->resolve($request),
            'token' => [
                'id' => $currentToken->id,
                'name' => $currentToken->name,
                'abilities' => $currentToken->abilities,
                'last_used_at' => $currentToken->last_used_at?->toIso8601String(),
                'expires_at' => $currentToken->expires_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * 退出当前设备（撤销当前令牌）。
     */
    public function logout(Request $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        $request->user()->currentAccessToken()->delete();

        $audit->recordForRequest($request, 'auth.logout', $user instanceof User ? $user : null);

        return ApiResponse::success(message: '已退出登录');
    }

    /**
     * 退出所有设备（撤销该用户全部令牌）。
     */
    public function logoutAll(Request $request, AuditLogger $audit): JsonResponse
    {
        $user = $request->user();
        $request->user()->tokens()->delete();

        $audit->recordForRequest($request, 'auth.logout_all', $user instanceof User ? $user : null);

        return ApiResponse::success(message: '已退出所有设备');
    }
}
