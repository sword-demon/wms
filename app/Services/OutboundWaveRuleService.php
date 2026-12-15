<?php

namespace App\Services;

use App\Enums\BusinessType;
use App\Enums\DocumentType;
use App\Enums\PickingStrategy;
use App\Exceptions\BusinessRuleException;
use App\Models\OutboundWaveRuleVersion;
use App\Models\User;
use App\Support\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * 出库波次规则的校验与不可变版本发布。
 */
class OutboundWaveRuleService
{
    public const STRATEGY = 'outbound_wave';

    /**
     * @var list<string>
     */
    private const ALLOWED_KEYS = [
        'filters',
        'window_hours',
        'max_tasks',
        'max_total_quantity',
        'allowed_strategies',
        'default_strategy',
        'max_lines_per_pick_list',
    ];

    /**
     * @var list<string>
     */
    private const ALLOWED_FILTER_KEYS = ['warehouse_ids', 'biz_types', 'partner_ids', 'priority_min'];

    /**
     * @return array<string, mixed>
     */
    public function defaultRules(): array
    {
        return [
            'filters' => [
                'warehouse_ids' => [],
                'biz_types' => [],
                'partner_ids' => [],
                'priority_min' => null,
            ],
            'window_hours' => null,
            'max_tasks' => null,
            'max_total_quantity' => null,
            'allowed_strategies' => ['by_order', 'aggregate'],
            'default_strategy' => 'by_order',
            'max_lines_per_pick_list' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public function normalize(array $rules): array
    {
        $unknown = array_values(array_diff(array_keys($rules), self::ALLOWED_KEYS));

        if ($unknown !== []) {
            throw new BusinessRuleException('波次规则包含不支持的字段', [
                'rules' => ['不支持的规则字段：'.implode(', ', $unknown)],
            ]);
        }

        $rawFilters = $rules['filters'] ?? [];

        if (! is_array($rawFilters)) {
            throw new BusinessRuleException('波次筛选条件格式无效', [
                'rules' => ['filters 必须为对象'],
            ]);
        }

        $unknownFilters = array_values(array_diff(array_keys($rawFilters), self::ALLOWED_FILTER_KEYS));

        if ($unknownFilters !== []) {
            throw new BusinessRuleException('波次筛选条件包含不支持的字段', [
                'rules' => ['filters 包含不支持的字段：'.implode(', ', $unknownFilters)],
            ]);
        }

        $allowedBizTypes = array_map(
            static fn (BusinessType $type): string => $type->value,
            BusinessType::forDocumentType(DocumentType::Outbound),
        );
        $rawBizTypes = $rawFilters['biz_types'] ?? [];

        if (! is_array($rawBizTypes)) {
            throw new BusinessRuleException('波次业务类型筛选无效', [
                'rules' => ['filters.biz_types 必须是数组'],
            ]);
        }

        $bizTypes = [];

        foreach ($rawBizTypes as $bizType) {
            if (! is_string($bizType) || ! in_array($bizType, $allowedBizTypes, true)) {
                throw new BusinessRuleException('波次业务类型不受支持', [
                    'rules' => ['filters.biz_types 包含不支持的出库业务类型：'.(is_scalar($bizType) ? (string) $bizType : '')],
                ]);
            }

            if (! in_array($bizType, $bizTypes, true)) {
                $bizTypes[] = $bizType;
            }
        }

        $rawPartnerIds = $rawFilters['partner_ids'] ?? [];

        if (! is_array($rawPartnerIds)) {
            throw new BusinessRuleException('波次往来单位筛选无效', [
                'rules' => ['filters.partner_ids 必须是整数数组'],
            ]);
        }

        $partnerIds = [];

        foreach ($rawPartnerIds as $partnerId) {
            if (! is_int($partnerId) && ! (is_string($partnerId) && ctype_digit($partnerId))) {
                throw new BusinessRuleException('波次往来单位筛选无效', [
                    'rules' => ['filters.partner_ids 必须是正整数'],
                ]);
            }

            $id = (int) $partnerId;

            if ($id <= 0) {
                throw new BusinessRuleException('波次往来单位筛选无效', [
                    'rules' => ['filters.partner_ids 必须是正整数'],
                ]);
            }

            if (! in_array($id, $partnerIds, true)) {
                $partnerIds[] = $id;
            }
        }

        $rawWarehouseIds = $rawFilters['warehouse_ids'] ?? [];

        if (! is_array($rawWarehouseIds)) {
            throw new BusinessRuleException('波次仓库筛选无效', [
                'rules' => ['filters.warehouse_ids 必须是整数数组'],
            ]);
        }

        $warehouseIds = [];

        foreach ($rawWarehouseIds as $warehouseId) {
            if (! is_int($warehouseId) && ! (is_string($warehouseId) && ctype_digit($warehouseId))) {
                throw new BusinessRuleException('波次仓库筛选无效', [
                    'rules' => ['filters.warehouse_ids 必须是正整数'],
                ]);
            }

            $id = (int) $warehouseId;

            if ($id <= 0) {
                throw new BusinessRuleException('波次仓库筛选无效', [
                    'rules' => ['filters.warehouse_ids 必须是正整数'],
                ]);
            }

            if (! in_array($id, $warehouseIds, true)) {
                $warehouseIds[] = $id;
            }
        }

        $rawPriorityMin = $rawFilters['priority_min'] ?? null;
        $priorityMin = null;

        if ($rawPriorityMin !== null) {
            if (! is_int($rawPriorityMin) && ! (is_string($rawPriorityMin) && ctype_digit($rawPriorityMin))) {
                throw new BusinessRuleException('优先级筛选取值无效', [
                    'rules' => ['filters.priority_min 允许范围 0 ~ 100'],
                ]);
            }

            $priorityMin = (int) $rawPriorityMin;

            if ($priorityMin < 0 || $priorityMin > 100) {
                throw new BusinessRuleException('优先级筛选取值无效', [
                    'rules' => ['filters.priority_min 允许范围 0 ~ 100'],
                ]);
            }
        }

        $windowHours = $this->nullableInt($rules['window_hours'] ?? null, 1, 8760, 'window_hours');
        $maxTasks = $this->nullableInt($rules['max_tasks'] ?? null, 1, 500, 'max_tasks');
        $maxLinesPerPickList = $this->nullableInt(
            $rules['max_lines_per_pick_list'] ?? null,
            1,
            500,
            'max_lines_per_pick_list',
        );
        $rawMaxTotalQuantity = $rules['max_total_quantity'] ?? null;
        $maxTotalQuantity = null;

        if ($rawMaxTotalQuantity !== null) {
            if (! is_string($rawMaxTotalQuantity) && ! is_int($rawMaxTotalQuantity) && ! is_float($rawMaxTotalQuantity)) {
                throw new BusinessRuleException('波次总数量上限取值无效', [
                    'rules' => ['max_total_quantity 必须是大于 0 的数量'],
                ]);
            }

            $maxTotalQuantity = Quantity::normalize($rawMaxTotalQuantity);

            if (! Quantity::isPositive($maxTotalQuantity)) {
                throw new BusinessRuleException('波次总数量上限取值无效', [
                    'rules' => ['max_total_quantity 必须是大于 0 的数量'],
                ]);
            }
        }

        $strategyValues = array_map(static fn (PickingStrategy $strategy): string => $strategy->value, PickingStrategy::cases());
        $rawStrategies = $rules['allowed_strategies'] ?? $strategyValues;

        if (! is_array($rawStrategies) || $rawStrategies === []) {
            throw new BusinessRuleException('必须指定至少一种允许的拣货策略', [
                'rules' => ['allowed_strategies 至少需要一种合法策略'],
            ]);
        }

        $allowedStrategies = [];

        foreach ($rawStrategies as $strategy) {
            if (! is_string($strategy) || ! in_array($strategy, $strategyValues, true)) {
                throw new BusinessRuleException('拣货策略不受支持', [
                    'rules' => ['allowed_strategies 包含不支持的策略：'.(is_scalar($strategy) ? (string) $strategy : '')],
                ]);
            }

            if (! in_array($strategy, $allowedStrategies, true)) {
                $allowedStrategies[] = $strategy;
            }
        }

        $defaultStrategy = $rules['default_strategy'] ?? $allowedStrategies[0];

        if (! is_string($defaultStrategy) || ! in_array($defaultStrategy, $allowedStrategies, true)) {
            throw new BusinessRuleException('默认拣货策略必须属于允许的策略', [
                'rules' => ['default_strategy 必须出现在 allowed_strategies 中'],
            ]);
        }

        return [
            'filters' => [
                'warehouse_ids' => $warehouseIds,
                'biz_types' => $bizTypes,
                'partner_ids' => $partnerIds,
                'priority_min' => $priorityMin,
            ],
            'window_hours' => $windowHours,
            'max_tasks' => $maxTasks,
            'max_total_quantity' => $maxTotalQuantity,
            'allowed_strategies' => $allowedStrategies,
            'default_strategy' => $defaultStrategy,
            'max_lines_per_pick_list' => $maxLinesPerPickList,
        ];
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public function publish(User $actor, array $rules, ?string $note = null): OutboundWaveRuleVersion
    {
        if (! $actor->hasPermission('outbound.wave.rule.manage')) {
            throw new AuthorizationException('没有权限发布出库波次规则');
        }

        $normalized = $this->normalize($rules);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return DB::transaction(function () use ($actor, $normalized, $note): OutboundWaveRuleVersion {
                    $latest = OutboundWaveRuleVersion::query()
                        ->where('strategy', self::STRATEGY)
                        ->orderByDesc('version')
                        ->lockForUpdate()
                        ->first();
                    $version = $latest === null ? 1 : $latest->version + 1;

                    return OutboundWaveRuleVersion::query()->create([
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

        throw new BusinessRuleException('波次规则版本发布冲突，请重试');
    }

    public function latestPublished(): OutboundWaveRuleVersion
    {
        $rule = OutboundWaveRuleVersion::query()
            ->where('strategy', self::STRATEGY)
            ->where('status', 'published')
            ->orderByDesc('version')
            ->first();

        if ($rule === null) {
            throw new BusinessRuleException('尚未发布出库波次规则');
        }

        return $rule;
    }

    public function resolve(?int $ruleVersionId): OutboundWaveRuleVersion
    {
        if ($ruleVersionId === null) {
            return $this->latestPublished();
        }

        $rule = OutboundWaveRuleVersion::query()
            ->whereKey($ruleVersionId)
            ->where('strategy', self::STRATEGY)
            ->where('status', 'published')
            ->first();

        if ($rule === null) {
            throw new BusinessRuleException('出库波次规则版本不存在或未发布');
        }

        return $rule;
    }

    private function nullableInt(mixed $value, int $min, int $max, string $field): ?int
    {
        if ($value === null) {
            return null;
        }

        if (! is_int($value) && ! (is_string($value) && ctype_digit($value))) {
            throw new BusinessRuleException('波次规则边界取值无效', [
                'rules' => [$field.' 允许范围 '.$min.' ~ '.$max],
            ]);
        }

        $int = (int) $value;

        if ($int < $min || $int > $max) {
            throw new BusinessRuleException('波次规则边界取值无效', [
                'rules' => [$field.' 允许范围 '.$min.' ~ '.$max],
            ]);
        }

        return $int;
    }
}
