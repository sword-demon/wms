<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\UpdatePasswordRequest;
use App\Http\Requests\Api\V1\UpdateProfileRequest;
use App\Http\Resources\UserResource;
use App\Services\AuditLogger;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Hash;

class ProfileController extends Controller
{
    /**
     * 更新个人资料。
     */
    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();
        $validated = $request->validated();

        if ($validated['email'] !== $user->email) {
            $user->email_verified_at = null;
        }

        $user->fill($validated)->save();

        app(AuditLogger::class)->recordForRequest($request, 'profile.update', $user, $validated);

        return ApiResponse::success([
            'user' => UserResource::make($user->refresh())->resolve($request),
        ], '个人资料已更新');
    }

    /**
     * 修改密码，修改后撤销除当前设备外的所有令牌。
     */
    public function updatePassword(UpdatePasswordRequest $request): JsonResponse
    {
        $user = $request->user();
        $user->forceFill([
            'password' => Hash::make($request->string('password')->toString()),
        ])->save();

        $currentTokenId = $user->currentAccessToken()->id;

        $user->tokens()->where('id', '!=', $currentTokenId)->delete();

        app(AuditLogger::class)->recordForRequest($request, 'profile.password', $user);

        return ApiResponse::success(message: '密码已修改，其他设备已下线');
    }
}
