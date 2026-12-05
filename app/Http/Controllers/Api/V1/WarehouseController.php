<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\WarehouseResource;
use App\Models\Warehouse;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class WarehouseController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $query = Warehouse::query()->orderBy('code');

        WarehouseAccess::apply($query, $this->user($request), 'id');

        if ($request->filled('q')) {
            $keyword = '%'.$request->string('q')->toString().'%';
            $query->where(fn ($sub) => $sub->where('code', 'like', $keyword)->orWhere('name', 'like', $keyword));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (Warehouse $warehouse): array => WarehouseResource::make($warehouse)->resolve($request),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('warehouses', 'code')],
            'name' => ['required', 'string', 'max:100'],
        ]);

        $warehouse = Warehouse::query()->create($data);

        $this->audit($request, 'warehouse.create', $warehouse, $data);

        return ApiResponse::success(
            ['warehouse' => WarehouseResource::make($warehouse)->resolve($request)],
            '仓库已创建',
            201,
        );
    }

    public function update(Request $request, Warehouse $warehouse): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('warehouses', 'code')->ignore($warehouse->id)],
            'name' => ['required', 'string', 'max:100'],
        ]);

        $warehouse->update($data);

        $this->audit($request, 'warehouse.update', $warehouse, $data);

        return ApiResponse::success(
            ['warehouse' => WarehouseResource::make($warehouse)->resolve($request)],
            '仓库已更新',
        );
    }

    public function disable(Request $request, Warehouse $warehouse): JsonResponse
    {
        $warehouse->update(['is_active' => false]);

        $this->audit($request, 'warehouse.disable', $warehouse);

        return ApiResponse::success(
            ['warehouse' => WarehouseResource::make($warehouse)->resolve($request)],
            '仓库已停用',
        );
    }
}
