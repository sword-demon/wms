<?php

namespace App\Support;

use App\Enums\StrategyType;

/**
 * 各类受限声明式策略的字段、上下文、阈值与预算白名单。
 *
 * 规则只允许读取这里显式声明的候选字段与决策上下文；解释器不执行任何
 * PHP、SQL、模板、反射、文件、网络或系统命令。
 */
final class StrategySchema
{
    public const MAX_DEPTH = 5;

    public const MAX_CONDITIONS = 50;

    public const MAX_GROUP_CHILDREN = 20;

    public const MAX_SORTS = 10;

    public const MAX_WEIGHTS = 10;

    public const MAX_THRESHOLDS = 10;

    public const MAX_IN_VALUES = 100;

    public const MAX_RULES_BYTES = 32768;

    public const MAX_CANDIDATES = 1000;

    public const MAX_DURATION_MS = 100.0;

    /**
     * @return array<string, array{type: string, sortable: bool, weightable: bool}>
     */
    public static function fields(StrategyType $type): array
    {
        return match ($type) {
            StrategyType::Recommendation => self::recommendationFields(),
            StrategyType::InboundAggregation => self::inboundFields(),
            StrategyType::OutboundWave => self::waveFields(),
            StrategyType::CrossWarehousePlanning => self::transferFields(),
        };
    }

    /**
     * @return array<string, array{type: string, sortable: bool, weightable: bool}>
     */
    public static function contextFields(StrategyType $type): array
    {
        $integer = ['type' => 'integer', 'sortable' => false, 'weightable' => false];
        $number = ['type' => 'number', 'sortable' => false, 'weightable' => false];
        $string = ['type' => 'string', 'sortable' => false, 'weightable' => false];

        return match ($type) {
            StrategyType::Recommendation => [
                'warehouse_id' => $integer,
                'mode' => $string,
                'item_id' => $integer,
                'requested_quantity' => $number,
            ],
            StrategyType::InboundAggregation => [
                'warehouse_id' => $integer,
            ],
            StrategyType::OutboundWave => [
                'warehouse_id' => $integer,
                'rule_version_id' => $integer,
                'picking_strategy' => $string,
            ],
            StrategyType::CrossWarehousePlanning => [
                'target_warehouse_id' => $integer,
                'item_id' => $integer,
                'requested_quantity' => $number,
                'policy_version_id' => $integer,
            ],
        };
    }

    /**
     * @return array<string, array{type: string, min: int|float, max: int|float}>
     */
    public static function thresholds(StrategyType $type): array
    {
        $candidateLimit = match ($type) {
            StrategyType::Recommendation => 200,
            StrategyType::InboundAggregation, StrategyType::OutboundWave => 500,
            StrategyType::CrossWarehousePlanning => 100,
        };

        return match ($type) {
            StrategyType::Recommendation => [
                'max_candidates' => ['type' => 'integer', 'min' => 1, 'max' => $candidateLimit],
            ],
            StrategyType::InboundAggregation, StrategyType::OutboundWave => [
                'max_candidates' => ['type' => 'integer', 'min' => 1, 'max' => $candidateLimit],
                'max_tasks' => ['type' => 'integer', 'min' => 1, 'max' => 500],
                'max_total_quantity' => ['type' => 'number', 'min' => 0.001, 'max' => 1000000000],
            ],
            StrategyType::CrossWarehousePlanning => [
                'max_candidates' => ['type' => 'integer', 'min' => 1, 'max' => $candidateLimit],
                'max_sources_per_item' => ['type' => 'integer', 'min' => 1, 'max' => 100],
            ],
        };
    }

    /**
     * @return array{filters: null, sorts: list<array{field: string, direction: string}>, weights: list<array{field: string, weight: float}>, thresholds: array<string, int|string>}
     */
    public static function defaultRules(): array
    {
        return [
            'filters' => null,
            'sorts' => [],
            'weights' => [],
            'thresholds' => [],
        ];
    }

    /**
     * @return list<string>
     */
    public static function operators(string $fieldType): array
    {
        return match ($fieldType) {
            'number', 'integer', 'date' => ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'in', 'not_in'],
            'string' => ['eq', 'neq', 'in', 'not_in', 'contains', 'starts_with', 'ends_with'],
            'boolean' => ['eq', 'neq', 'in', 'not_in'],
            default => [],
        };
    }

    /**
     * @return array<string, mixed>
     */
    public static function describe(StrategyType $type): array
    {
        $fields = [];

        foreach (self::fields($type) as $name => $spec) {
            $fields[] = ['name' => $name, ...$spec];
        }

        $contextFields = [];

        foreach (self::contextFields($type) as $name => $spec) {
            $contextFields[] = ['name' => $name, 'type' => $spec['type']];
        }

        $thresholds = [];

        foreach (self::thresholds($type) as $name => $spec) {
            $thresholds[] = ['name' => $name, ...$spec];
        }

        return [
            'type' => $type->value,
            'label' => $type->label(),
            'fields' => $fields,
            'context_fields' => $contextFields,
            'thresholds' => $thresholds,
            'operators' => [
                'number' => self::operators('number'),
                'integer' => self::operators('integer'),
                'date' => self::operators('date'),
                'string' => self::operators('string'),
                'boolean' => self::operators('boolean'),
            ],
            'default_rules' => self::defaultRules(),
            'limits' => [
                'max_depth' => self::MAX_DEPTH,
                'max_conditions' => self::MAX_CONDITIONS,
                'max_group_children' => self::MAX_GROUP_CHILDREN,
                'max_sorts' => self::MAX_SORTS,
                'max_weights' => self::MAX_WEIGHTS,
                'max_thresholds' => self::MAX_THRESHOLDS,
                'max_in_values' => self::MAX_IN_VALUES,
                'max_rules_bytes' => self::MAX_RULES_BYTES,
                'max_candidates' => self::MAX_CANDIDATES,
                'max_duration_ms' => self::MAX_DURATION_MS,
            ],
        ];
    }

    /**
     * @return array<string, array{type: string, sortable: bool, weightable: bool}>
     */
    private static function recommendationFields(): array
    {
        return [
            'available_quantity' => self::numberField(),
            'on_hand_quantity' => self::numberField(),
            'reserved_quantity' => self::numberField(),
            'location_id' => self::integerField(),
            'location_code' => self::stringField(),
            'zone_id' => self::integerField(),
            'stock_balance_id' => self::integerField(),
            'item_id' => self::integerField(),
            'item_sku' => self::stringField(),
            'item_name' => self::stringField(),
            'lot_id' => self::integerField(),
            'lot_no' => self::stringField(),
            'expiry_date' => self::dateField(),
            'inbound_at' => self::dateField(),
            'is_active' => self::booleanField(),
        ];
    }

    /**
     * @return array<string, array{type: string, sortable: bool, weightable: bool}>
     */
    private static function inboundFields(): array
    {
        return [
            'warehouse_id' => self::integerField(),
            'planned_quantity' => self::numberField(),
            'source_count' => self::integerField(),
            'group_key' => self::stringField(),
            'biz_type' => self::stringField(),
            'partner_id' => self::integerField(),
            'item_category_id' => self::integerField(),
            'item_id' => self::integerField(),
            'lot_id' => self::integerField(),
            'location_id' => self::integerField(),
            'document_id' => self::integerField(),
            'document_line_id' => self::integerField(),
        ];
    }

    /**
     * @return array<string, array{type: string, sortable: bool, weightable: bool}>
     */
    private static function waveFields(): array
    {
        return [
            'task_id' => self::integerField(),
            'warehouse_id' => self::integerField(),
            'priority' => self::integerField(),
            'planned_quantity' => self::numberField(),
            'item_id' => self::integerField(),
            'lot_id' => self::integerField(),
            'location_id' => self::integerField(),
            'document_id' => self::integerField(),
            'biz_type' => self::stringField(),
            'partner_id' => self::integerField(),
            'age_hours' => self::numberField(),
            'current_wave_id' => self::integerField(),
        ];
    }

    /**
     * @return array<string, array{type: string, sortable: bool, weightable: bool}>
     */
    private static function transferFields(): array
    {
        return [
            'source_warehouse_id' => self::integerField(),
            'on_hand_quantity' => self::numberField(),
            'active_reserved_quantity' => self::numberField(),
            'in_transit_outbound_quantity' => self::numberField(),
            'safety_stock_quantity' => self::numberField(),
            'available_quantity' => self::numberField(),
            'distance_km' => self::numberField(),
            'cost_per_unit' => self::numberField(),
            'score' => self::numberField(),
            'eligible' => self::booleanField(),
        ];
    }

    /**
     * @return array{type: string, sortable: bool, weightable: bool}
     */
    private static function numberField(): array
    {
        return ['type' => 'number', 'sortable' => true, 'weightable' => true];
    }

    /**
     * @return array{type: string, sortable: bool, weightable: bool}
     */
    private static function integerField(): array
    {
        return ['type' => 'integer', 'sortable' => true, 'weightable' => true];
    }

    /**
     * @return array{type: string, sortable: bool, weightable: bool}
     */
    private static function stringField(): array
    {
        return ['type' => 'string', 'sortable' => true, 'weightable' => false];
    }

    /**
     * @return array{type: string, sortable: bool, weightable: bool}
     */
    private static function dateField(): array
    {
        return ['type' => 'date', 'sortable' => true, 'weightable' => false];
    }

    /**
     * @return array{type: string, sortable: bool, weightable: bool}
     */
    private static function booleanField(): array
    {
        return ['type' => 'boolean', 'sortable' => true, 'weightable' => false];
    }
}
