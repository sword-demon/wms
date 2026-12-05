<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\ZoneResource;
use App\Models\Zone;
use App\Support\ApiResponse;
use App\Support\WarehouseAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ZoneController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $query = Zone::query()->with('warehouse')->orderBy('warehouse_id')->orderBy('code');

        WarehouseAccess::apply($query, $this->user($request));

        if ($request->filled('warehouse_id')) {
            $query->where('warehouse_id', $request->integer('warehouse_id'));
        }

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
            fn (Zone $zone): array => ZoneResource::make($zone)->resolve($request),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'code' => [
                'required', 'string', 'max:50',
                Rule::unique('zones', 'code')->where('warehouse_id', $request->integer('warehouse_id')),
            ],
            'name' => ['required', 'string', 'max:100'],
        ]);

        WarehouseAccess::assert($this->user($request), (int) $data['warehouse_id']);

        $zone = Zone::query()->create($data);

        $this->audit($request, 'zone.create', $zone, $data);

        return ApiResponse::success(
            ['zone' => ZoneResource::make($zone->load('warehouse'))->resolve($request)],
            '库区已创建',
            201,
        );
    }

    public function update(Request $request, Zone $zone): JsonResponse
    {
        $data = $request->validate([
            'code' => [
                'required', 'string', 'max:50',
                Rule::unique('zones', 'code')->where('warehouse_id', $zone->warehouse_id)->ignore($zone->id),
            ],
            'name' => ['required', 'string', 'max:100'],
        ]);

        WarehouseAccess::assert($this->user($request), $zone->warehouse_id);

        $zone->update($data);

        $this->audit($request, 'zone.update', $zone, $data);

        return ApiResponse::success(
            ['zone' => ZoneResource::make($zone->load('warehouse'))->resolve($request)],
            '库区已更新',
        );
    }

    public function disable(Request $request, Zone $zone): JsonResponse
    {
        WarehouseAccess::assert($this->user($request), $zone->warehouse_id);

        $zone->update(['is_active' => false]);

        $this->audit($request, 'zone.disable', $zone);

        return ApiResponse::success(
            ['zone' => ZoneResource::make($zone->load('warehouse'))->resolve($request)],
            '库区已停用',
        );
    }
}
