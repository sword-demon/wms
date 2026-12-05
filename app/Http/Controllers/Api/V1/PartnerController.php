<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PartnerType;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\PartnerResource;
use App\Models\Partner;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class PartnerController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $query = Partner::query()->orderBy('code');

        if ($request->filled('q')) {
            $keyword = '%'.$request->string('q')->toString().'%';
            $query->where(fn ($sub) => $sub->where('code', 'like', $keyword)->orWhere('name', 'like', $keyword));
        }

        if ($request->filled('type')) {
            $query->where('type', $request->string('type')->toString());
        }

        if ($request->has('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }

        $paginator = $query->paginate($this->perPage($request));

        return ApiResponse::paginated(
            $paginator,
            fn (Partner $partner): array => PartnerResource::make($partner)->resolve($request),
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('partners', 'code')],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::enum(PartnerType::class)],
            'contact' => ['nullable', 'string', 'max:100'],
        ]);

        $partner = Partner::query()->create($data);

        $this->audit($request, 'partner.create', $partner, $data);

        return ApiResponse::success(
            ['partner' => PartnerResource::make($partner)->resolve($request)],
            '往来单位已创建',
            201,
        );
    }

    public function update(Request $request, Partner $partner): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:50', Rule::unique('partners', 'code')->ignore($partner->id)],
            'name' => ['required', 'string', 'max:150'],
            'type' => ['required', Rule::enum(PartnerType::class)],
            'contact' => ['nullable', 'string', 'max:100'],
        ]);

        $partner->update($data);

        $this->audit($request, 'partner.update', $partner, $data);

        return ApiResponse::success(
            ['partner' => PartnerResource::make($partner)->resolve($request)],
            '往来单位已更新',
        );
    }

    public function disable(Request $request, Partner $partner): JsonResponse
    {
        $partner->update(['is_active' => false]);

        $this->audit($request, 'partner.disable', $partner);

        return ApiResponse::success(
            ['partner' => PartnerResource::make($partner)->resolve($request)],
            '往来单位已停用',
        );
    }
}
