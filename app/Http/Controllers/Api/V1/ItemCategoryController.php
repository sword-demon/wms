<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\ItemCategoryResource;
use App\Models\ItemCategory;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ItemCategoryController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $query = ItemCategory::query()->orderBy('name');

        if ($request->filled('q')) {
            $query->where('name', 'like', '%'.$request->string('q')->toString().'%');
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (ItemCategory $category): array => ItemCategoryResource::make($category)->resolve($request),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('item_categories', 'name')],
        ]);

        $category = ItemCategory::query()->create($data);

        $this->audit($request, 'item_category.create', $category, $data);

        return ApiResponse::success(
            ['category' => ItemCategoryResource::make($category)->resolve($request)],
            '商品分类已创建',
            201,
        );
    }

    public function update(Request $request, ItemCategory $itemCategory): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('item_categories', 'name')->ignore($itemCategory->id)],
        ]);

        $itemCategory->update($data);

        $this->audit($request, 'item_category.update', $itemCategory, $data);

        return ApiResponse::success(
            ['category' => ItemCategoryResource::make($itemCategory)->resolve($request)],
            '商品分类已更新',
        );
    }

    public function disable(Request $request, ItemCategory $itemCategory): JsonResponse
    {
        $itemCategory->update(['is_active' => false]);

        $this->audit($request, 'item_category.disable', $itemCategory);

        return ApiResponse::success(
            ['category' => ItemCategoryResource::make($itemCategory)->resolve($request)],
            '商品分类已停用',
        );
    }
}
