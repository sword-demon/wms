<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\BusinessRuleException;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\LocationResource;
use App\Models\Location;
use App\Models\Warehouse;
use App\Models\Zone;
use App\Support\ApiResponse;
use App\Support\SystemParams;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class LocationController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $query = Location::query()->with(['warehouse', 'zone'])->orderBy('warehouse_id')->orderBy('code');

        WarehouseAccess::apply($query, $this->user($request));

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->integer('warehouse_id'));
        }

        if ($request->filled('zone_id')) {
            $query->where('zone_id', $request->integer('zone_id'));
        }

        if ($request->filled('q')) {
            $query->where('code', 'like', '%'.$request->string('q')->toString().'%');
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (Location $location): array => LocationResource::make($location)->resolve($request),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'zone_id' => ['nullable', 'integer', Rule::exists('zones', 'id')],
            'code' => [
                'required', 'string', 'max:50',
                Rule::unique('locations', 'code')->where('warehouse_id', $request->integer('warehouse_id')),
            ],
        ]);

        WarehouseAccess::assert($this->user($request), (int) $data['warehouse_id']);

        $this->assertZoneBelongsToWarehouse($data['zone_id'] ?? null, (int) $data['warehouse_id']);

        $location = Location::query()->create($data);

        $this->audit($request, 'location.create', $location, $data);

        return ApiResponse::success(
            ['location' => LocationResource::make($location->load(['warehouse', 'zone']))->resolve($request)],
            '库位已创建',
            201,
        );
    }

    public function update(Request $request, Location $location): JsonResponse
    {
        $data = $request->validate([
            'zone_id' => ['nullable', 'integer', Rule::exists('zones', 'id')],
            'code' => [
                'required', 'string', 'max:50',
                Rule::unique('locations', 'code')->where('warehouse_id', $location->warehouse_id)->ignore($location->id),
            ],
        ]);

        WarehouseAccess::assert($this->user($request), $location->warehouse_id);

        $this->assertZoneBelongsToWarehouse($data['zone_id'] ?? null, $location->warehouse_id);

        $location->update($data);

        $this->audit($request, 'location.update', $location, $data);

        return ApiResponse::success(
            ['location' => LocationResource::make($location->load(['warehouse', 'zone']))->resolve($request)],
            '库位已更新',
        );
    }

    public function disable(Request $request, Location $location): JsonResponse
    {
        WarehouseAccess::assert($this->user($request), $location->warehouse_id);

        $location->update(['is_active' => false]);

        $this->audit($request, 'location.disable', $location);

        return ApiResponse::success(
            ['location' => LocationResource::make($location->load(['warehouse', 'zone']))->resolve($request)],
            '库位已停用',
        );
    }

    /**
     * 批量导入库位：只新增，已存在的"仓库 + 库位编码"跳过，不做更新。
     */
    public function import(Request $request): JsonResponse
    {
        $data = $request->validate([
            'rows' => ['required', 'array', 'min:1', 'max:'.SystemParams::get(SystemParams::IMPORT_MAX_ROWS)],
            'rows.*.warehouse_code' => ['required', 'string', 'max:50'],
            'rows.*.zone_code' => ['nullable', 'string', 'max:50'],
            'rows.*.code' => ['required', 'string', 'max:50'],
        ]);

        $user = $this->user($request);
        $errors = [];
        $skipped = [];
        $toCreate = [];
        $seen = [];

        foreach ($data['rows'] as $index => $row) {
            $warehouse = Warehouse::query()->where('code', trim((string) $row['warehouse_code']))->first();

            if ($warehouse === null) {
                $errors['rows'][$index]['warehouse_code'][] = '仓库不存在';

                continue;
            }

            if (! $user->canAccessWarehouse($warehouse->id)) {
                $errors['rows'][$index]['warehouse_code'][] = '没有该仓库的操作权限';

                continue;
            }

            $code = trim((string) $row['code']);
            $key = $warehouse->id.'|'.$code;

            if (isset($seen[$key])) {
                $errors['rows'][$index]['code'][] = '导入文件中库位编码重复';

                continue;
            }

            $seen[$key] = true;

            if (Location::query()->where('warehouse_id', $warehouse->id)->where('code', $code)->exists()) {
                $skipped[] = ['row' => $index + 1, 'code' => $code, 'reason' => '库位已存在'];

                continue;
            }

            $zoneId = null;

            if (! empty($row['zone_code'])) {
                $zoneId = Zone::query()
                    ->where('warehouse_id', $warehouse->id)
                    ->where('code', trim((string) $row['zone_code']))
                    ->value('id');

                if ($zoneId === null) {
                    $errors['rows'][$index]['zone_code'][] = '库区不存在或不属于该仓库';

                    continue;
                }
            }

            $toCreate[] = [
                'warehouse_id' => $warehouse->id,
                'zone_id' => $zoneId,
                'code' => $code,
                'is_active' => true,
            ];
        }

        if ($errors !== []) {
            throw new BusinessRuleException('导入数据有误，未导入任何库位', $errors);
        }

        DB::transaction(function () use ($toCreate): void {
            foreach ($toCreate as $row) {
                Location::query()->create($row);
            }
        });

        $this->audit($request, 'location.import', null, [
            'created' => count($toCreate),
            'skipped' => count($skipped),
        ]);

        return ApiResponse::success([
            'created' => count($toCreate),
            'skipped' => $skipped,
        ], '库位导入完成');
    }

    private function assertZoneBelongsToWarehouse(?int $zoneId, int $warehouseId): void
    {
        if ($zoneId === null) {
            return;
        }

        $belongs = Zone::query()
            ->whereKey($zoneId)
            ->where('warehouse_id', $warehouseId)
            ->exists();

        if (! $belongs) {
            throw new BusinessRuleException('库区不属于所选仓库');
        }
    }
}
