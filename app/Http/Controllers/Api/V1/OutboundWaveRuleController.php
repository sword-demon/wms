<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BusinessType;
use App\Enums\DocumentType;
use App\Enums\PickingStrategy;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\OutboundWaveRuleVersionResource;
use App\Models\OutboundWaveRuleVersion;
use App\Services\OutboundWaveRuleService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OutboundWaveRuleController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $rules = OutboundWaveRuleVersion::query()
            ->orderByDesc('version')
            ->get();

        return ApiResponse::success([
            'rule_versions' => $rules
                ->map(fn (OutboundWaveRuleVersion $rule): array => OutboundWaveRuleVersionResource::make($rule)->resolve($request))
                ->all(),
        ]);
    }

    public function store(Request $request, OutboundWaveRuleService $service): JsonResponse
    {
        $outboundBizTypes = array_map(
            static fn (BusinessType $type): string => $type->value,
            BusinessType::forDocumentType(DocumentType::Outbound),
        );
        $strategies = array_map(
            static fn (PickingStrategy $strategy): string => $strategy->value,
            PickingStrategy::cases(),
        );
        $validated = $request->validate([
            'rules' => [
                'required',
                'array:allowed_strategies,default_strategy,filters,max_lines_per_pick_list,max_tasks,max_total_quantity,window_hours',
            ],
            'rules.filters' => ['nullable', 'array:biz_types,partner_ids,priority_min,warehouse_ids'],
            'rules.filters.warehouse_ids' => ['nullable', 'array'],
            'rules.filters.warehouse_ids.*' => ['integer', 'min:1', 'distinct'],
            'rules.filters.biz_types' => ['nullable', 'array'],
            'rules.filters.biz_types.*' => ['string', 'distinct', Rule::in($outboundBizTypes)],
            'rules.filters.partner_ids' => ['nullable', 'array'],
            'rules.filters.partner_ids.*' => ['integer', 'min:1', 'distinct'],
            'rules.filters.priority_min' => ['nullable', 'integer', 'min:0', 'max:100'],
            'rules.window_hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'rules.max_tasks' => ['nullable', 'integer', 'min:1', 'max:500'],
            'rules.max_total_quantity' => ['nullable', 'numeric', 'gt:0', 'decimal:0,3'],
            'rules.allowed_strategies' => ['nullable', 'array', 'min:1'],
            'rules.allowed_strategies.*' => ['string', 'distinct', Rule::in($strategies)],
            'rules.default_strategy' => ['nullable', 'string', Rule::in($strategies)],
            'rules.max_lines_per_pick_list' => ['nullable', 'integer', 'min:1', 'max:500'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $rule = $service->publish(
            $this->user($request),
            $validated['rules'],
            $validated['note'] ?? null,
        );

        $this->audit($request, 'outbound.wave.rule.publish', $rule, [
            'version' => $rule->version,
            'strategy' => $rule->strategy,
            'note' => $rule->note,
        ]);

        return ApiResponse::success(
            ['rule_version' => OutboundWaveRuleVersionResource::make($rule)->resolve($request)],
            '出库波次规则版本已发布',
            201,
        );
    }
}
