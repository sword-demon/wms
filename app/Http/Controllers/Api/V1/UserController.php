<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\Role;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $query = User::query()->with(['role.permissions', 'warehouses'])->orderBy('id');

        if ($request->filled('q')) {
            $keyword = '%'.$request->string('q')->toString().'%';
            $query->where(fn ($sub) => $sub->where('name', 'like', $keyword)->orWhere('email', 'like', $keyword));
        }

        if ($request->filled('role_id')) {
            $query->where('role_id', $request->integer('role_id'));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (User $user): array => UserResource::make($user)->resolve($request),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')],
            'password' => ['required', 'string', Password::defaults()],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')],
            'warehouse_ids' => ['present', 'array'],
            'warehouse_ids.*' => ['integer', Rule::exists('warehouses', 'id')],
            'is_agent' => ['sometimes', 'boolean'],
        ]);

        $this->assertCanAssignRole($request, (int) $data['role_id']);

        $user = DB::transaction(function () use ($data): User {
            $user = User::query()->create([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => $data['password'],
                'role_id' => $data['role_id'],
                'is_active' => true,
                'is_agent' => (bool) ($data['is_agent'] ?? false),
                'email_verified_at' => now(),
            ]);

            $user->warehouses()->sync($data['warehouse_ids']);

            return $user;
        });

        $this->audit($request, 'user.create', $user, $data);

        return ApiResponse::success(
            ['user' => UserResource::make($user->load(['role.permissions', 'warehouses']))->resolve($request)],
            '用户已创建',
            201,
        );
    }

    public function update(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'email' => ['required', 'email', 'max:150', Rule::unique('users', 'email')->ignore($user->id)],
            'role_id' => ['required', 'integer', Rule::exists('roles', 'id')],
            'warehouse_ids' => ['present', 'array'],
            'warehouse_ids.*' => ['integer', Rule::exists('warehouses', 'id')],
            'is_agent' => ['sometimes', 'boolean'],
        ]);

        $this->assertCanAssignRole($request, (int) $data['role_id']);

        DB::transaction(function () use ($user, $data): void {
            $user->update([
                'name' => $data['name'],
                'email' => $data['email'],
                'role_id' => $data['role_id'],
                'is_agent' => (bool) ($data['is_agent'] ?? $user->is_agent),
            ]);

            $user->warehouses()->sync($data['warehouse_ids']);
        });

        $this->audit($request, 'user.update', $user, $data);

        return ApiResponse::success(
            ['user' => UserResource::make($user->load(['role.permissions', 'warehouses']))->resolve($request)],
            '用户已更新',
        );
    }

    /**
     * 停用用户，同时撤销其全部令牌。
     */
    public function disable(Request $request, User $user): JsonResponse
    {
        if ($user->is($this->user($request))) {
            throw new BusinessRuleException('不能停用当前登录的账号');
        }

        DB::transaction(function () use ($user): void {
            $user->update(['is_active' => false]);
            $user->tokens()->delete();
        });

        $this->audit($request, 'user.disable', $user);

        return ApiResponse::success(
            ['user' => UserResource::make($user->load(['role.permissions', 'warehouses']))->resolve($request)],
            '用户已停用，令牌已全部撤销',
        );
    }

    public function resetPassword(Request $request, User $user): JsonResponse
    {
        $data = $request->validate([
            'password' => ['required', 'string', Password::defaults()],
        ]);

        DB::transaction(function () use ($user, $data): void {
            $user->update(['password' => $data['password']]);
            $user->tokens()->delete();
        });

        $this->audit($request, 'user.reset_password', $user);

        return ApiResponse::success(message: '密码已重置，该用户的令牌已全部撤销');
    }

    private function assertCanAssignRole(Request $request, int $roleId): void
    {
        $role = Role::query()->findOrFail($roleId);

        if ($role->is_super && ! $this->user($request)->isSuperAdmin()) {
            throw new AuthorizationException('只有超级管理员可以分配超级管理员角色');
        }
    }
}
