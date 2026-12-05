<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\ItemResource;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Support\ApiResponse;
use App\Support\SystemParams;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ItemController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $query = Item::query()->with('category')->orderBy('sku');

        if ($request->filled('q')) {
            $keyword = '%'.$request->string('q')->toString().'%';
            $query->where(fn ($sub) => $sub
                ->where('sku', 'like', $keyword)
                ->orWhere('name', 'like', $keyword)
                ->orWhere('barcode', 'like', $keyword));
        }

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->integer('category_id'));
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (Item $item): array => ItemResource::make($item)->resolve($request),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sku' => ['required', 'string', 'max:50', Rule::unique('items', 'sku')],
            'name' => ['required', 'string', 'max:150'],
            'category_id' => ['nullable', 'integer', Rule::exists('item_categories', 'id')],
            'barcode' => ['nullable', 'string', 'max:50', Rule::unique('items', 'barcode')],
            'unit' => ['required', 'string', 'max:20'],
            'is_expiry_managed' => ['required', 'boolean'],
        ]);

        $item = Item::query()->create($data);

        $this->audit($request, 'item.create', $item, $data);

        return ApiResponse::success(
            ['item' => ItemResource::make($item->load('category'))->resolve($request)],
            '商品已创建',
            201,
        );
    }

    public function update(Request $request, Item $item): JsonResponse
    {
        $data = $request->validate([
            'sku' => ['required', 'string', 'max:50', Rule::unique('items', 'sku')->ignore($item->id)],
            'name' => ['required', 'string', 'max:150'],
            'category_id' => ['nullable', 'integer', Rule::exists('item_categories', 'id')],
            'barcode' => ['nullable', 'string', 'max:50', Rule::unique('items', 'barcode')->ignore($item->id)],
            'unit' => ['required', 'string', 'max:20'],
            'is_expiry_managed' => ['required', 'boolean'],
        ]);

        $item->update($data);

        $this->audit($request, 'item.update', $item, $data);

        return ApiResponse::success(
            ['item' => ItemResource::make($item->load('category'))->resolve($request)],
            '商品已更新',
        );
    }

    public function disable(Request $request, Item $item): JsonResponse
    {
        $item->update(['is_active' => false]);

        $this->audit($request, 'item.disable', $item);

        return ApiResponse::success(
            ['item' => ItemResource::make($item->load('category'))->resolve($request)],
            '商品已停用',
        );
    }

    /**
     * 批量导入商品：只新增，已存在的 SKU 跳过，不做更新。
     */
    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:'.SystemParams::get(SystemParams::IMPORT_MAX_ROWS)],
            'rows.*.sku' => ['required', 'string', 'max:50'],
            'rows.*.name' => ['required', 'string', 'max:150'],
            'rows.*.category_name' => ['nullable', 'string', 'max:100'],
            'rows.*.barcode' => ['nullable', 'string', 'max:50'],
            'rows.*.unit' => ['required', 'string', 'max:20'],
            'rows.*.is_expiry_managed' => ['nullable', 'boolean'],
        ]);

        $errors = [];
        $skipped = [];
        $toCreate = [];
        $seen = [];

        foreach ($data['rows'] as $index => $row) {
            $sku = trim((string) $row['sku']);

            if (isset($seen[$sku])) {
                $errors['rows'][$index]['sku'][] = '导入文件中 SKU 重复';

                continue;
            }

            $seen[$sku] = true;

            if (Item::query()->where('sku', $sku)->exists()) {
                $skipped[] = ['row' => $index + 1, 'sku' => $sku, 'reason' => 'SKU 已存在'];

                continue;
            }

            $barcode = $row['barcode'] ?? null;

            if ($barcode !== null && Item::query()->where('barcode', $barcode)->exists()) {
                $errors['rows'][$index]['barcode'][] = '条码已被其它商品使用';

                continue;
            }

            $categoryId = null;

            if (! empty($row['category_name'])) {
                $categoryId = ItemCategory::query()->where('name', $row['category_name'])->value('id');

                if ($categoryId === null) {
                    $errors['rows'][$index]['category_name'][] = '商品分类不存在，请先创建';

                    continue;
                }
            }

            $toCreate[] = [
                'sku' => $sku,
                'name' => (string) $row['name'],
                'category_id' => $categoryId,
                'barcode' => $barcode,
                'unit' => (string) $row['unit'],
                'is_expiry_managed' => (bool) ($row['is_expiry_managed'] ?? false),
                'is_active' => true,
            ];
        }

        if ($errors !== []) {
            throw new BusinessRuleException('导入数据有误，未导入任何商品', $errors);
        }

        DB::transaction(function () use ($toCreate): void {
            foreach ($toCreate as $row) {
                Item::query()->create($row);
            }
        });

        $this->audit($request, 'item.import', null, [
            'created' => count($toCreate),
            'skipped' => count($skipped),
        ]);

        return ApiResponse::success([
            'created' => count($toCreate),
            'skipped' => $skipped,
        ], '商品导入完成');
    }
}
