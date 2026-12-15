<?php

namespace App\Services;

use App\Enums\BusinessType;
use App\Enums\DocumentType;
use App\Exceptions\BusinessRuleException;
use App\Models\InboundTaskRuleVersion;
use App\Models\User;
use App\Support\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * 入库任务聚合规则的校验与不可变版本发布。
 */
class InboundTaskRuleService
{
    public const STRATEGY = 'inbound_aggregation';

    /**
     * 允许参与分组字段白名单；warehouse_id 始终是硬边界，无需显式列出。
     *
     * @var list<string>
     */
    public const ALLOWED_FIELDS = [
        'biz_type',
        'partner_id',
        'item_category_id',
        'item_id',
        'lot_id',
        'location_id',
        'document_id',
        'document_line_id',
    ];

    /**
     * @var list<string>
     */
    private const ALLOWED_KEYS = [
        'group_by',
        'eligible_biz_types',
        'max_source_age_hours',
        'max_planned_quantity',
    ];

    /**
     * @return array<string, mixed>
     */
    public function defaultRules(): array
    {
        return [
            'group_by' => ['biz_type', 'partner_id', 'item_id', 'lot_id', 'location_id'],
            'eligible_biz_types' => array_map(
                static fn (BusinessType $type): string => $type->value,
                BusinessType::forDocumentType(DocumentType::Inbound),
            ),
            'max_source_age_hours' => null,
            'max_planned_quantity' => null,
        ];
    }

    /**
     * 校验并归一化规则；未知字段、非法枚举值与越界值都会被拒绝。
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public function normalize(array $rules): array
    {
        $unknown = array_values(array_diff(array_keys($rules), self::ALLOWED_KEYS));

        if ($unknown !== []) {
            throw new BusinessRuleException('规则包含不支持的字段', [
                'rules' => ['不支持的规则字段：'.implode(', ', $unknown)],
            ]);
        }

        $rawGroupBy = $rules['group_by'] ?? null;

        if (! is_array($rawGroupBy) || $rawGroupBy === []) {
            throw new BusinessRuleException('必须指定至少一个聚合字段', [
                'rules' => ['group_by 至少需要一个受支持的字段'],
            ]);
        }

        $groupBy = [];

        foreach ($rawGroupBy as $field) {
            if (! is_string($field) || ! in_array($field, self::ALLOWED_FIELDS, true)) {
                throw new BusinessRuleException('聚合字段不受支持', [
                    'rules' => ['group_by 包含不支持的字段：'.(is_scalar($field) ? (string) $field : '')],
                ]);
            }

            if (! in_array($field, $groupBy, true)) {
                $groupBy[] = $field;
            }
        }

        $allowedBizTypes = array_map(
            static fn (BusinessType $type): string => $type->value,
            BusinessType::forDocumentType(DocumentType::Inbound),
        );
        $rawEligible = $rules['eligible_biz_types'] ?? $allowedBizTypes;

        if (! is_array($rawEligible) || $rawEligible === []) {
            throw new BusinessRuleException('必须指定至少一个允许的入库业务类型', [
                'rules' => ['eligible_biz_types 至少需要一个合法的入库业务类型'],
            ]);
        }

        $eligible = [];

        foreach ($rawEligible as $bizType) {
            if (! is_string($bizType) || ! in_array($bizType, $allowedBizTypes, true)) {
                throw new BusinessRuleException('入库业务类型不受支持', [
                    'rules' => ['eligible_biz_types 包含不支持的入库业务类型：'.(is_scalar($bizType) ? (string) $bizType : '')],
                ]);
            }

            if (! in_array($bizType, $eligible, true)) {
                $eligible[] = $bizType;
            }
        }

        $rawMaxAge = $rules['max_source_age_hours'] ?? null;
        $maxAge = null;

        if ($rawMaxAge !== null) {
            if (is_int($rawMaxAge) || (is_string($rawMaxAge) && ctype_digit($rawMaxAge))) {
                $maxAge = (int) $rawMaxAge;
            }

            if ($maxAge === null || $maxAge < 1 || $maxAge > 8760) {
                throw new BusinessRuleException('聚合时间窗口取值无效', [
                    'rules' => ['max_source_age_hours 允许范围 1 ~ 8760 小时'],
                ]);
            }
        }

        $rawMaxQuantity = $rules['max_planned_quantity'] ?? null;
        $maxQuantity = null;

        if ($rawMaxQuantity !== null) {
            if (! is_string($rawMaxQuantity) && ! is_int($rawMaxQuantity) && ! is_float($rawMaxQuantity)) {
                throw new BusinessRuleException('任务计划数量上限取值无效', [
                    'rules' => ['max_planned_quantity 必须是大于 0 的数量'],
                ]);
            }

            $maxQuantity = Quantity::normalize($rawMaxQuantity);

            if (! Quantity::isPositive($maxQuantity)) {
                throw new BusinessRuleException('任务计划数量上限取值无效', [
                    'rules' => ['max_planned_quantity 必须是大于 0 的数量'],
                ]);
            }
        }

        return [
            'group_by' => $groupBy,
            'eligible_biz_types' => $eligible,
            'max_source_age_hours' => $maxAge,
            'max_planned_quantity' => $maxQuantity,
        ];
    }

    /**
     * 发布新的不可变规则版本。
     *
     * @param  array<string, mixed>  $rules
     */
    public function publish(User $actor, array $rules, ?string $note = null): InboundTaskRuleVersion
    {
        if (! $actor->hasPermission('inbound.task.rule.manage')) {
            throw new AuthorizationException('没有权限发布入库任务聚合规则');
        }

        $normalized = $this->normalize($rules);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return DB::transaction(function () use ($actor, $normalized, $note): InboundTaskRuleVersion {
                    $latest = InboundTaskRuleVersion::query()
                        ->where('strategy', self::STRATEGY)
                        ->orderByDesc('version')
                        ->lockForUpdate()
                        ->first();
                    $version = $latest === null ? 1 : $latest->version + 1;

                    return InboundTaskRuleVersion::query()->create([
                        'strategy' => self::STRATEGY,
                        'version' => $version,
                        'status' => 'published',
                        'rules' => $normalized,
                        'note' => $note,
                        'created_by' => $actor->getKey(),
                        'published_by' => $actor->getKey(),
                        'published_at' => now(),
                    ]);
                });
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === 3) {
                    throw $exception;
                }
            }
        }

        throw new BusinessRuleException('聚合规则版本发布冲突，请重试');
    }

    public function latestPublished(): InboundTaskRuleVersion
    {
        $rule = InboundTaskRuleVersion::query()
            ->where('strategy', self::STRATEGY)
            ->where('status', 'published')
            ->orderByDesc('version')
            ->first();

        if ($rule === null) {
            throw new BusinessRuleException('尚未发布入库任务聚合规则');
        }

        return $rule;
    }

    public function resolve(?int $ruleVersionId): InboundTaskRuleVersion
    {
        if ($ruleVersionId === null) {
            return $this->latestPublished();
        }

        $rule = InboundTaskRuleVersion::query()
            ->whereKey($ruleVersionId)
            ->where('strategy', self::STRATEGY)
            ->where('status', 'published')
            ->first();

        if ($rule === null) {
            throw new BusinessRuleException('入库任务聚合规则版本不存在或未发布');
        }

        return $rule;
    }
}
