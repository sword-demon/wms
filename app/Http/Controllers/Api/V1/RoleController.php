<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\RoleResource;
use App\Models\Role;
use App\Support\ApiResponse;
use App\Support\Permissions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RoleController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $query = Role::query()->with('permissions')->orderBy('id');

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (Role $role): array => RoleResource::make($role)->resolve($request),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('roles', 'code')],
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in(Permissions::all())],
        ]);

        $role = DB::transaction(function () use ($data): Role {
            $role = Role::query()->create([
                'code' => $data['code'],
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'is_super' => false,
            ]);

            $this->syncPermissions($role, $data['permissions']);

            return $role;
        });

        $this->audit($request, 'role.create', $role, [
            'code' => $role->code,
            'permissions' => count($data['permissions']),
        ]);

        return ApiResponse::success(
            ['role' => RoleResource::make($role->load('permissions'))->resolve($request)],
            '角色已创建',
            201,
        );
    }

    public function update(Request $request, Role $role): JsonResponse
    {
        if ($role->is_super) {
            throw new BusinessRuleException('超级管理员角色内置，不能修改');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'description' => ['nullable', 'string', 'max:255'],
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in(Permissions::all())],
        ]);

        DB::transaction(function () use ($role, $data): void {
            $role->update([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
            ]);

            $this->syncPermissions($role, $data['permissions']);
        });

        $this->audit($request, 'role.update', $role, [
            'code' => $role->code,
            'permissions' => count($data['permissions']),
        ]);

        return ApiResponse::success(
            ['role' => RoleResource::make($role->load('permissions'))->resolve($request)],
            '角色已更新',
        );
    }

    /**
     * 权限码清单：角色配置界面用它渲染勾选树。
     */
    public function permissions(): JsonResponse
    {
        return ApiResponse::success(['groups' => Permissions::groups()]);
    }

    /**
     * @param  list<string>  $codes
     */
    private function syncPermissions(Role $role, array $codes): void
    {
        $role->permissions()->delete();

        foreach (array_unique($codes) as $code) {
            $role->permissions()->create(['permission_code' => $code]);
        }
    }
}
