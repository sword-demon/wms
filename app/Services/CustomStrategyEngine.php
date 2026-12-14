<?php

namespace App\Services;

use App\Enums\StrategyType;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\StrategyRuntimeException;
use App\Support\Quantity;
use App\Support\StrategySchema;
use DateTimeInterface;

/**
 * 受限声明式策略校验器与解释器。
 *
 * 只解释白名单字段、固定运算符、排序、权重与阈值；不使用 eval，不拼接 SQL，
 * 不调用任意函数、反射、文件、网络或系统命令。
 */
class CustomStrategyEngine
{
    private const MAX_WEIGHT_ABS = 1000.0;

    /**
     * @param  array<string, mixed>  $rules
     * @return array{filters: array<string, mixed>|null, sorts: list<array{field: string, direction: string}>, weights: list<array{field: string, weight: float}>, thresholds: array<string, int|string>}
     */
    public function normalize(StrategyType $type, array $rules): array
    {
        $encoded = json_encode($rules);

        if ($encoded === false || strlen($encoded) > StrategySchema::MAX_RULES_BYTES) {
            $this->fail('策略规则超出大小预算');
        }

        $unknown = array_values(array_diff(array_keys($rules), ['filters', 'sorts', 'weights', 'thresholds']));

        if ($unknown !== []) {
            $this->fail('策略规则包含不支持的字段：'.implode(', ', array_map('strval', $unknown)));
        }

        $filters = $rules['filters'] ?? null;
        $normalizedFilters = null;

        if ($filters !== null) {
            if (! is_array($filters)) {
                $this->fail('筛选条件必须是对象');
            }

            $nodes = 0;
            $normalizedFilters = $this->normalizeNode($type, $filters, 1, $nodes);
        }

        $weights = $this->normalizeWeights($type, $rules['weights'] ?? []);
        $sorts = $this->normalizeSorts($type, $rules['sorts'] ?? [], $weights !== []);
        $thresholds = $this->normalizeThresholds($type, $rules['thresholds'] ?? []);

        return [
            'filters' => $normalizedFilters,
            'sorts' => $sorts,
            'weights' => $weights,
            'thresholds' => $thresholds,
        ];
    }

    /**
     * @param  array<string, mixed>  $normalizedRules
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $candidates
     * @return array{selected: list<array{index: int, candidate: array<string, mixed>, score: float|null}>, excluded: list<array{index: int, candidate: array<string, mixed>, reason: string}>, thresholds: array<string, int|string>, duration_ms: float, evaluated_count: int, matched_count: int}
     */
    public function evaluate(StrategyType $type, array $normalizedRules, array $context, array $candidates): array
    {
        $startedAt = hrtime(true);

        if (count($candidates) > StrategySchema::MAX_CANDIDATES) {
            throw new StrategyRuntimeException('候选数量超出策略计算预算');
        }

        $selected = [];
        $excluded = [];
        $weights = $normalizedRules['weights'] ?? [];
        $sorts = $normalizedRules['sorts'] ?? [];
        $filters = $normalizedRules['filters'] ?? null;

        foreach ($candidates as $index => $candidate) {
            $this->assertBudget($startedAt);

            if ($filters !== null) {
                [$matches, $reason] = $this->matchNode($type, $filters, $candidate, $context);

                if (! $matches) {
                    $excluded[] = [
                        'index' => (int) $index,
                        'candidate' => $candidate,
                        'reason' => $reason ?? '未通过筛选条件',
                    ];

                    continue;
                }
            }

            $score = null;

            if ($weights !== []) {
                $score = 0.0;

                foreach ($weights as $weight) {
                    $value = $this->candidateValue($candidate, $weight['field']);

                    if ($value === null) {
                        continue;
                    }

                    if (! is_numeric($value)) {
                        throw new StrategyRuntimeException('权重字段 '.$weight['field'].' 不是数值');
                    }

                    $score += (float) $value * (float) $weight['weight'];
                }
            }

            $selected[] = [
                'index' => (int) $index,
                'candidate' => $candidate,
                'score' => $score,
            ];
        }

        $matchedCount = count($selected);
        $weightsActive = $weights !== [];

        usort($selected, function (array $left, array $right) use ($type, $sorts, $weightsActive): int {
            if ($weightsActive) {
                $scoreCompare = ((float) ($right['score'] ?? 0.0)) <=> ((float) ($left['score'] ?? 0.0));

                if ($scoreCompare !== 0) {
                    return $scoreCompare;
                }
            }

            foreach ($sorts as $sort) {
                if ($sort['field'] === 'score') {
                    $compare = ((float) ($left['score'] ?? 0.0)) <=> ((float) ($right['score'] ?? 0.0));
                } else {
                    $compare = $this->compareField(
                        $type,
                        $sort['field'],
                        $left['candidate'],
                        $right['candidate'],
                    );
                }

                if ($compare !== 0) {
                    return $sort['direction'] === 'desc' ? -$compare : $compare;
                }
            }

            return $left['index'] <=> $right['index'];
        });

        $thresholds = $normalizedRules['thresholds'] ?? [];
        $limit = null;
        $limitKey = null;

        foreach (['max_candidates', 'max_tasks', 'max_sources_per_item'] as $key) {
            if (! isset($thresholds[$key])) {
                continue;
            }

            $value = (int) $thresholds[$key];

            if ($limit === null || $value < $limit) {
                $limit = $value;
                $limitKey = $key;
            }
        }

        if ($limit !== null && count($selected) > $limit) {
            $overflow = array_slice($selected, $limit);
            $selected = array_slice($selected, 0, $limit);

            foreach ($overflow as $item) {
                $excluded[] = [
                    'index' => $item['index'],
                    'candidate' => $item['candidate'],
                    'reason' => '超出阈值 '.$limitKey,
                ];
            }
        }

        if (isset($thresholds['max_total_quantity'])
            && in_array($type, [StrategyType::InboundAggregation, StrategyType::OutboundWave], true)) {
            $max = Quantity::normalize((string) $thresholds['max_total_quantity']);
            $total = '0.000';
            $kept = [];

            foreach ($selected as $item) {
                $this->assertBudget($startedAt);
                $rawQuantity = $this->candidateValue($item['candidate'], 'planned_quantity');

                if ($rawQuantity === null || ! is_numeric($rawQuantity)) {
                    throw new StrategyRuntimeException('候选计划数量无效');
                }

                $quantity = Quantity::normalize((string) $rawQuantity);
                $candidateTotal = Quantity::add($total, $quantity);

                if (Quantity::compare($candidateTotal, $max) > 0) {
                    $excluded[] = [
                        'index' => $item['index'],
                        'candidate' => $item['candidate'],
                        'reason' => '超出总数量阈值 max_total_quantity',
                    ];

                    continue;
                }

                $total = $candidateTotal;
                $kept[] = $item;
            }

            $selected = $kept;
        }

        $selectedIndexes = array_map(static fn (array $item): int => (int) $item['index'], $selected);
        $excludedIndexes = array_map(static fn (array $item): int => (int) $item['index'], $excluded);

        if (count($selectedIndexes) !== count(array_unique($selectedIndexes))
            || count($excludedIndexes) !== count(array_unique($excludedIndexes))) {
            throw new StrategyRuntimeException('策略输出候选存在重复');
        }

        $allIndexes = array_merge($selectedIndexes, $excludedIndexes);
        $expectedIndexes = $candidates === [] ? [] : range(0, count($candidates) - 1);
        sort($allIndexes);

        if ($allIndexes !== $expectedIndexes) {
            throw new StrategyRuntimeException('策略输出候选与输入不一致');
        }

        foreach ($selected as &$item) {
            $item['score'] = $item['score'] === null ? null : round((float) $item['score'], 6);
        }

        unset($item);

        return [
            'selected' => $selected,
            'excluded' => $excluded,
            'thresholds' => $thresholds,
            'duration_ms' => round((hrtime(true) - $startedAt) / 1000000, 3),
            'evaluated_count' => count($candidates),
            'matched_count' => $matchedCount,
        ];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array{filters: array<string, mixed>|null, sorts: list<array{field: string, direction: string}>, weights: list<array{field: string, weight: float}>, thresholds: array<string, int|string>}
     */
    public function normalizeForPublished(StrategyType $type, array $rules): array
    {
        return $this->normalize($type, $rules);
    }

    /**
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function normalizeNode(StrategyType $type, array $node, int $depth, int &$nodes): array
    {
        if ($depth > StrategySchema::MAX_DEPTH) {
            $this->fail('筛选条件嵌套深度超出预算');
        }

        $nodes++;

        if ($nodes > StrategySchema::MAX_CONDITIONS) {
            $this->fail('筛选条件数量超出复杂度预算');
        }

        $hasAll = array_key_exists('all', $node);
        $hasAny = array_key_exists('any', $node);

        if ($hasAll || $hasAny) {
            $keys = array_keys($node);

            if (count($keys) !== 1 || ($hasAll && $hasAny)) {
                $this->fail('条件组只能包含 all 或 any 之一');
            }

            $groupKey = $hasAll ? 'all' : 'any';
            $children = $node[$groupKey];

            if (! is_array($children) || ! array_is_list($children) || $children === []) {
                $this->fail('条件组必须是非空条件数组');
            }

            if (count($children) > StrategySchema::MAX_GROUP_CHILDREN) {
                $this->fail('条件组子条件数量超出预算');
            }

            $normalizedChildren = [];

            foreach ($children as $child) {
                if (! is_array($child)) {
                    $this->fail('条件格式无效');
                }

                $normalizedChildren[] = $this->normalizeNode($type, $child, $depth + 1, $nodes);
            }

            return [$groupKey => $normalizedChildren];
        }

        $keys = array_keys($node);
        $required = ['field', 'operator', 'value'];
        sort($required);
        $actual = array_map('strval', $keys);
        sort($actual);

        if ($actual !== $required) {
            $this->fail('条件必须只包含 field、operator、value');
        }

        $field = $node['field'];
        $operator = $node['operator'];
        $value = $node['value'];

        if (! is_string($field) || $field === '') {
            $this->fail('条件字段必须是字符串');
        }

        $spec = $this->fieldSpec($type, $field, true);

        if ($spec === null) {
            $this->fail('条件引用了不支持的字段：'.$field);
        }

        if (! is_string($operator) || ! in_array($operator, StrategySchema::operators($spec['type']), true)) {
            $this->fail('条件使用了不支持的操作符：'.(is_scalar($operator) ? (string) $operator : ''));
        }

        return [
            'field' => $field,
            'operator' => $operator,
            'value' => $this->normalizeConditionValue($spec['type'], $operator, $value),
        ];
    }

    private function normalizeConditionValue(string $fieldType, string $operator, mixed $value): mixed
    {
        if (in_array($operator, ['in', 'not_in'], true)) {
            if (! is_array($value) || ! array_is_list($value) || $value === []) {
                $this->fail('操作符 '.$operator.' 需要非空数组值');
            }

            if (count($value) > StrategySchema::MAX_IN_VALUES) {
                $this->fail('条件值数组超出预算');
            }

            return array_map(fn (mixed $item): mixed => $this->normalizeScalarValue($fieldType, $item), $value);
        }

        return $this->normalizeScalarValue($fieldType, $value);
    }

    private function normalizeScalarValue(string $fieldType, mixed $value): mixed
    {
        if ($fieldType === 'boolean') {
            if (! is_bool($value)) {
                $this->fail('布尔字段条件值必须是布尔值');
            }

            return $value;
        }

        if ($fieldType === 'integer') {
            if (is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1)) {
                return (int) $value;
            }

            $this->fail('整数条件值必须是整数');
        }

        if ($fieldType === 'number') {
            if ((! is_int($value) && ! is_float($value) && ! is_string($value)) || ! is_numeric((string) $value)) {
                $this->fail('数值条件值必须是数字');
            }

            return Quantity::normalize((string) $value);
        }

        if (! is_string($value)) {
            $this->fail('字符串/日期条件值必须是字符串');
        }

        if (strlen($value) > 200) {
            $this->fail('条件值长度超出限制');
        }

        if ($fieldType === 'date' && preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}:\d{2})?$/', $value) !== 1) {
            $this->fail('日期条件值格式无效');
        }

        return $value;
    }

    /**
     * @return list<array{field: string, direction: string}>
     */
    private function normalizeSorts(StrategyType $type, mixed $rawSorts, bool $hasWeights): array
    {
        if (! is_array($rawSorts) || ! array_is_list($rawSorts)) {
            $this->fail('排序规则必须是数组');
        }

        if (count($rawSorts) > StrategySchema::MAX_SORTS) {
            $this->fail('排序字段数量超出预算');
        }

        $sorts = [];

        foreach ($rawSorts as $rawSort) {
            if (! is_array($rawSort)) {
                $this->fail('排序项必须只包含 field、direction');
            }

            $sortKeys = array_map('strval', array_keys($rawSort));
            sort($sortKeys);

            if ($sortKeys !== ['direction', 'field']) {
                $this->fail('排序项必须只包含 field、direction');
            }

            $field = $rawSort['field'];
            $direction = $rawSort['direction'];

            if (! is_string($field) || $field === '') {
                $this->fail('排序字段必须是字符串');
            }

            if ($field === 'score') {
                if (! $hasWeights) {
                    $this->fail('未配置权重时不能按 score 排序');
                }
            } else {
                $spec = $this->fieldSpec($type, $field, false);

                if ($spec === null || ! $spec['sortable']) {
                    $this->fail('排序字段不受支持：'.$field);
                }
            }

            if (! in_array($direction, ['asc', 'desc'], true)) {
                $this->fail('排序方向只能是 asc 或 desc');
            }

            $sorts[] = ['field' => $field, 'direction' => $direction];
        }

        $fields = array_column($sorts, 'field');

        if (count($fields) !== count(array_unique($fields))) {
            $this->fail('排序字段不能重复');
        }

        return $sorts;
    }

    /**
     * @return list<array{field: string, weight: float}>
     */
    private function normalizeWeights(StrategyType $type, mixed $rawWeights): array
    {
        if (! is_array($rawWeights) || ! array_is_list($rawWeights)) {
            $this->fail('权重规则必须是数组');
        }

        if (count($rawWeights) > StrategySchema::MAX_WEIGHTS) {
            $this->fail('权重字段数量超出预算');
        }

        $weights = [];
        $usedFields = [];

        foreach ($rawWeights as $rawWeight) {
            if (! is_array($rawWeight)) {
                $this->fail('权重项必须只包含 field、weight');
            }

            $weightKeys = array_map('strval', array_keys($rawWeight));
            sort($weightKeys);

            if ($weightKeys !== ['field', 'weight']) {
                $this->fail('权重项必须只包含 field、weight');
            }

            $field = $rawWeight['field'];
            $weight = $rawWeight['weight'];

            if (! is_string($field) || $field === '') {
                $this->fail('权重字段必须是字符串');
            }

            $spec = $this->fieldSpec($type, $field, false);

            if ($spec === null || ! $spec['weightable']) {
                $this->fail('权重字段不受支持或不是数值字段：'.$field);
            }

            if (in_array($field, $usedFields, true)) {
                $this->fail('权重字段不能重复：'.$field);
            }

            if ((! is_int($weight) && ! is_float($weight) && ! is_string($weight))
                || ! is_numeric((string) $weight)
                || ! is_finite((float) $weight)
                || abs((float) $weight) > self::MAX_WEIGHT_ABS) {
                $this->fail('权重必须是 -1000 到 1000 之间的数值');
            }

            $usedFields[] = $field;
            $weights[] = ['field' => $field, 'weight' => (float) $weight];
        }

        return $weights;
    }

    /**
     * @return array<string, int|string>
     */
    private function normalizeThresholds(StrategyType $type, mixed $rawThresholds): array
    {
        if (! is_array($rawThresholds)) {
            $this->fail('阈值配置必须是对象');
        }

        if (count($rawThresholds) > StrategySchema::MAX_THRESHOLDS) {
            $this->fail('阈值数量超出预算');
        }

        $definitions = StrategySchema::thresholds($type);
        $unknown = array_values(array_diff(array_keys($rawThresholds), array_keys($definitions)));

        if ($unknown !== []) {
            $this->fail('阈值字段不受支持：'.implode(', ', array_map('strval', $unknown)));
        }

        $thresholds = [];

        foreach ($rawThresholds as $key => $rawValue) {
            $definition = $definitions[$key];

            if ((! is_int($rawValue) && ! is_float($rawValue) && ! is_string($rawValue))
                || ! is_numeric((string) $rawValue)) {
                $this->fail('阈值 '.$key.' 必须是数值');
            }

            if ($definition['type'] === 'integer') {
                if (! is_int($rawValue) && ! (is_string($rawValue) && preg_match('/^\d+$/', $rawValue) === 1)) {
                    $this->fail('阈值 '.$key.' 必须是整数');
                }

                $value = (int) $rawValue;

                if ($value < (int) $definition['min'] || $value > (int) $definition['max']) {
                    $this->fail('阈值 '.$key.' 超出允许范围');
                }

                $thresholds[$key] = $value;
            } else {
                $value = Quantity::normalize((string) $rawValue);
                $floatValue = (float) $value;

                if ($floatValue < (float) $definition['min'] || $floatValue > (float) $definition['max']) {
                    $this->fail('阈值 '.$key.' 超出允许范围');
                }

                $thresholds[$key] = $value;
            }
        }

        return $thresholds;
    }

    /**
     * @param  array<string, mixed>  $node
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $context
     * @return array{0: bool, 1: string|null}
     */
    private function matchNode(StrategyType $type, array $node, array $candidate, array $context): array
    {
        if (array_key_exists('all', $node) || array_key_exists('any', $node)) {
            $isAll = array_key_exists('all', $node);
            $children = $node[$isAll ? 'all' : 'any'];
            $lastReason = null;

            foreach ($children as $child) {
                [$matches, $reason] = $this->matchNode($type, $child, $candidate, $context);

                if ($isAll && ! $matches) {
                    return [false, $reason];
                }

                if (! $isAll && $matches) {
                    return [true, null];
                }

                $lastReason = $reason ?? $lastReason;
            }

            return $isAll ? [true, null] : [false, '任意条件均不满足'.($lastReason === null ? '' : '（'.$lastReason.'）')];
        }

        $field = (string) $node['field'];
        $operator = (string) $node['operator'];
        $expected = $node['value'];
        $spec = $this->fieldSpec($type, $field, true);

        if ($spec === null) {
            throw new StrategyRuntimeException('条件引用了不支持的字段：'.$field);
        }

        $actual = $this->rawFieldValue($field, $candidate, $context);

        if ($actual === null) {
            return [false, '字段 '.$field.' 为空或缺失'];
        }

        $actual = $this->normalizeRuntimeValue($actual);
        $fieldType = $spec['type'];
        $matches = match ($fieldType) {
            'number', 'integer' => $this->compareNumber($actual, $operator, $expected),
            'boolean' => $this->compareBoolean($actual, $operator, $expected),
            default => $this->compareString((string) $actual, $operator, $expected),
        };

        return $matches
            ? [true, null]
            : [false, '字段 '.$field.' 不满足 '.$operator.' 条件'];
    }

    private function compareNumber(mixed $actual, string $operator, mixed $expected): bool
    {
        if (! is_numeric((string) $actual)) {
            throw new StrategyRuntimeException('候选数值字段无效');
        }

        $left = (float) $actual;

        return match ($operator) {
            'eq' => abs($left - (float) $expected) < 0.0000001,
            'neq' => abs($left - (float) $expected) >= 0.0000001,
            'gt' => $left > (float) $expected,
            'gte' => $left >= (float) $expected,
            'lt' => $left < (float) $expected,
            'lte' => $left <= (float) $expected,
            'in' => $this->numericIn($left, $expected),
            'not_in' => ! $this->numericIn($left, $expected),
            default => false,
        };
    }

    /**
     * @param  array<int, mixed>  $values
     */
    private function numericIn(float $left, array $values): bool
    {
        foreach ($values as $value) {
            if (abs($left - (float) $value) < 0.0000001) {
                return true;
            }
        }

        return false;
    }

    private function compareBoolean(mixed $actual, string $operator, mixed $expected): bool
    {
        if (! is_bool($actual)) {
            if ($actual === 0 || $actual === 1 || $actual === '0' || $actual === '1') {
                $actual = (bool) $actual;
            } else {
                throw new StrategyRuntimeException('候选布尔字段无效');
            }
        }

        return match ($operator) {
            'eq' => $actual === $expected,
            'neq' => $actual !== $expected,
            'in' => is_array($expected) && in_array($actual, $expected, true),
            'not_in' => is_array($expected) && ! in_array($actual, $expected, true),
            default => false,
        };
    }

    private function compareString(string $actual, string $operator, mixed $expected): bool
    {
        if (in_array($operator, ['in', 'not_in'], true)) {
            $in = is_array($expected) && in_array($actual, $expected, true);

            return $operator === 'in' ? $in : ! $in;
        }

        $expectedString = (string) $expected;

        return match ($operator) {
            'eq' => $actual === $expectedString,
            'neq' => $actual !== $expectedString,
            'gt' => strcmp($actual, $expectedString) > 0,
            'gte' => strcmp($actual, $expectedString) >= 0,
            'lt' => strcmp($actual, $expectedString) < 0,
            'lte' => strcmp($actual, $expectedString) <= 0,
            'contains' => str_contains($actual, $expectedString),
            'starts_with' => str_starts_with($actual, $expectedString),
            'ends_with' => str_ends_with($actual, $expectedString),
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    private function compareField(StrategyType $type, string $field, array $left, array $right): int
    {
        $leftValue = $this->candidateValue($left, $field);
        $rightValue = $this->candidateValue($right, $field);

        if ($leftValue === null && $rightValue === null) {
            return 0;
        }

        if ($leftValue === null) {
            return 1;
        }

        if ($rightValue === null) {
            return -1;
        }

        $spec = $this->fieldSpec($type, $field, false);

        if ($spec === null) {
            throw new StrategyRuntimeException('排序引用了不支持的字段：'.$field);
        }

        if (in_array($spec['type'], ['number', 'integer'], true)) {
            if (! is_numeric((string) $leftValue) || ! is_numeric((string) $rightValue)) {
                throw new StrategyRuntimeException('候选数值字段无效');
            }

            return ((float) $leftValue) <=> ((float) $rightValue);
        }

        if ($spec['type'] === 'boolean') {
            return ((int) (bool) $leftValue) <=> ((int) (bool) $rightValue);
        }

        return strcmp((string) $leftValue, (string) $rightValue);
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function candidateValue(array $candidate, string $field): mixed
    {
        return $this->normalizeRuntimeValue($candidate[$field] ?? null);
    }

    /**
     * @param  array<string, mixed>  $candidate
     * @param  array<string, mixed>  $context
     */
    private function rawFieldValue(string $field, array $candidate, array $context): mixed
    {
        if (str_starts_with($field, 'context.')) {
            return $context[substr($field, 8)] ?? null;
        }

        return $candidate[$field] ?? null;
    }

    private function normalizeRuntimeValue(mixed $value): mixed
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }

        if (is_array($value) || is_object($value) || is_resource($value)) {
            throw new StrategyRuntimeException('候选或上下文字段必须是标量');
        }

        return $value;
    }

    /**
     * @return array{type: string, sortable: bool, weightable: bool}|null
     */
    private function fieldSpec(StrategyType $type, string $field, bool $allowContext): ?array
    {
        if (str_starts_with($field, 'context.')) {
            if (! $allowContext) {
                return null;
            }

            $name = substr($field, 8);
            $spec = StrategySchema::contextFields($type)[$name] ?? null;

            return $spec === null ? null : ['type' => $spec['type'], 'sortable' => false, 'weightable' => false];
        }

        return StrategySchema::fields($type)[$field] ?? null;
    }

    private function assertBudget(int $startedAt): void
    {
        if ((hrtime(true) - $startedAt) / 1000000 > StrategySchema::MAX_DURATION_MS) {
            throw new StrategyRuntimeException('策略执行超出耗时预算');
        }
    }

    private function fail(string $message): never
    {
        throw new BusinessRuleException($message, ['rules' => [$message]]);
    }
}
