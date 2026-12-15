<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\BusinessType;
use App\Enums\DocumentType;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\InboundTaskRuleVersionResource;
use App\Models\InboundTaskRuleVersion;
use App\Services\InboundTaskRuleService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InboundTaskRuleController extends Controller
{
    use ApiHelpers;

    public function index(Request $request): JsonResponse
    {
        $rules = InboundTaskRuleVersion::query()
            ->orderByDesc('version')
            ->get();

        return ApiResponse::success([
            'rule_versions' => $rules
                ->map(fn (InboundTaskRuleVersion $rule): array => InboundTaskRuleVersionResource::make($rule)->resolve($request))
                ->all(),
        ]);
    }

    public function store(Request $request, InboundTaskRuleService $service): JsonResponse
    {
        $inboundBizTypes = array_map(
            static fn (BusinessType $type): string => $type->value,
            BusinessType::forDocumentType(DocumentType::Inbound),
        );
        $validated = $request->validate([
            'rules' => ['required', 'array:group_by,eligible_biz_types,max_source_age_hours,max_planned_quantity'],
            'rules.group_by' => ['required', 'array', 'min:1'],
            'rules.group_by.*' => ['string', 'distinct', Rule::in(InboundTaskRuleService::ALLOWED_FIELDS)],
            'rules.eligible_biz_types' => ['nullable', 'array', 'min:1'],
            'rules.eligible_biz_types.*' => ['string', 'distinct', Rule::in($inboundBizTypes)],
            'rules.max_source_age_hours' => ['nullable', 'integer', 'min:1', 'max:8760'],
            'rules.max_planned_quantity' => ['nullable', 'numeric', 'gt:0', 'decimal:0,3'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $rule = $service->publish(
            $this->user($request),
            $validated['rules'],
            $validated['note'] ?? null,
        );

        $this->audit($request, 'inbound.task.rule.publish', $rule, [
            'strategy' => $rule->strategy,
            'version' => $rule->version,
            'note' => $rule->note,
        ]);

        return ApiResponse::success(
            ['rule_version' => InboundTaskRuleVersionResource::make($rule)->resolve($request)],
            '入库任务聚合规则版本已发布',
            201,
        );
    }
}
