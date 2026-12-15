<?php

namespace App\Services;

use App\Enums\StrategyType;
use App\Exceptions\AgentOutputValidationException;
use App\Support\Quantity;

/**
 * 模型结构化输出的独立校验：schema 形状、白名单字段、候选合法性、数量约束。
 * 不信任模型在 JSON schema 之外保证的任何内容。
 */
class AgentAdviceValidator
{
    /**
     * @param  array<string, mixed>  $output
     * @param  array<string, mixed>  $context
     * @param  array<string, mixed>|null  $originalContext
     * @return array{summary: string, recommendations: list<array<string, mixed>>, data_limits: list<string>}
     */
    public function validate(
        StrategyType $scenario,
        array $output,
        array $context,
        ?array $originalContext = null,
    ): array {
        $allowedTopLevel = ['summary', 'recommendations', 'data_limits'];
        $unknownTopLevel = array_diff(array_keys($output), $allowedTopLevel);

        if ($unknownTopLevel !== []) {
            $this->fail('invalid_output', '模型输出包含 schema 之外的顶层字段：'.implode(', ', array_map('strval', $unknownTopLevel)));
        }

        foreach ($allowedTopLevel as $key) {
            if (! array_key_exists($key, $output)) {
                $this->fail('invalid_output', '模型输出缺少字段：'.$key);
            }
        }

        $summary = $output['summary'];

        if (! is_string($summary) || trim($summary) === '' || mb_strlen($summary) > 2000) {
            $this->fail('invalid_output', 'summary 必须是 1~2000 字的非空字符串');
        }

        $dataLimits = $this->validateDataLimits($output['data_limits']);
        $rawRecommendations = $output['recommendations'];

        if (! is_array($rawRecommendations) || ! array_is_list($rawRecommendations)) {
            $this->fail('invalid_output', 'recommendations 必须是数组');
        }

        $candidateMap = [];

        foreach ($context['candidates'] ?? [] as $candidate) {
            if (is_array($candidate) && isset($candidate['candidate_key'])) {
                $candidateMap[(string) $candidate['candidate_key']] = $candidate;
            }
        }

        $originalCandidateMap = [];

        foreach ($originalContext['candidates'] ?? [] as $candidate) {
            if (is_array($candidate) && isset($candidate['candidate_key'])) {
                $originalCandidateMap[(string) $candidate['candidate_key']] = $candidate;
            }
        }

        if (count($rawRecommendations) > count($candidateMap) || count($rawRecommendations) > 100) {
            $this->fail('invalid_output', 'recommendations 数量超过当前候选范围');
        }

        $parameters = is_array($context['parameters'] ?? null) ? $context['parameters'] : [];
        $mode = is_string($parameters['mode'] ?? null) ? $parameters['mode'] : null;
        $requestedQuantity = is_string($parameters['quantity'] ?? null)
            && Quantity::isPositive($parameters['quantity'])
            ? $parameters['quantity']
            : null;
        $allowedItemKeys = $scenario === StrategyType::CrossWarehousePlanning
            ? ['candidate_key', 'reason', 'quantity', 'source_warehouse_id', 'target_warehouse_id', 'item_id']
            : ['candidate_key', 'reason', 'quantity'];
        $normalizedRecommendations = [];
        $seenKeys = [];
        $outboundSuggestedTotal = '0.000';
        $demandTotals = [];
        $sourceTotals = [];
        $sourceMaxAvailable = [];

        foreach ($rawRecommendations as $index => $rawRecommendation) {
            if (! is_array($rawRecommendation)) {
                $this->fail('invalid_output', 'recommendations.'.$index.' 必须是对象');
            }

            $unknownKeys = array_diff(array_keys($rawRecommendation), $allowedItemKeys);

            if ($unknownKeys !== []) {
                $this->fail(
                    'invalid_output',
                    'recommendations.'.$index.' 包含 schema 之外字段：'.implode(', ', array_map('strval', $unknownKeys)),
                );
            }

            $candidateKey = $rawRecommendation['candidate_key'] ?? null;
            $reason = $rawRecommendation['reason'] ?? null;

            if (! is_string($candidateKey) || $candidateKey === '' || strlen($candidateKey) > 150) {
                $this->fail('invalid_output', 'recommendations.'.$index.'.candidate_key 无效');
            }

            if (! is_string($reason) || trim($reason) === '' || mb_strlen($reason) > 500) {
                $this->fail('invalid_output', 'recommendations.'.$index.'.reason 必须是 1~500 字的非空字符串');
            }

            if (isset($seenKeys[$candidateKey])) {
                $this->fail('invalid_output', 'recommendations 包含重复候选：'.$candidateKey);
            }

            $candidate = $candidateMap[$candidateKey] ?? null;

            if (! is_array($candidate)) {
                if (isset($originalCandidateMap[$candidateKey])) {
                    $this->fail('business_conflict', '候选 '.$candidateKey.' 在模型调用期间已发生变化或不可用');
                }

                $this->fail('invalid_output', '候选不存在于当前上下文：'.$candidateKey);
            }

            $seenKeys[$candidateKey] = true;
            $rawQuantity = $rawRecommendation['quantity'] ?? null;
            $quantity = null;

            if ($scenario === StrategyType::Recommendation && $mode !== 'outbound_suggestion') {
                if ($rawQuantity !== null && $rawQuantity !== '') {
                    $this->fail('invalid_output', '库位推荐不建议修改数量');
                }
            } elseif ($scenario === StrategyType::Recommendation) {
                if (! is_string($rawQuantity) && ! is_int($rawQuantity) && ! is_float($rawQuantity)) {
                    $this->fail('invalid_output', '批次建议必须给出数量');
                }

                $quantity = $this->positiveQuantity((string) $rawQuantity, 'recommendations.'.$index.'.quantity');
                $available = $this->candidateQuantity($candidate, 'available_quantity');

                if (Quantity::compare($quantity, $available) > 0) {
                    $this->fail('business_conflict', '批次建议数量超过当前可分配量：'.$candidateKey);
                }

                $outboundSuggestedTotal = Quantity::add($outboundSuggestedTotal, $quantity);
            } elseif ($scenario === StrategyType::CrossWarehousePlanning) {
                if (! isset($rawRecommendation['quantity'])) {
                    $this->fail('invalid_output', '跨仓建议必须给出 quantity');
                }

                if (! is_string($rawRecommendation['quantity']) && ! is_int($rawRecommendation['quantity']) && ! is_float($rawRecommendation['quantity'])) {
                    $this->fail('invalid_output', 'recommendations.'.$index.'.quantity 必须是数字');
                }

                $quantity = $this->positiveQuantity((string) $rawRecommendation['quantity'], 'recommendations.'.$index.'.quantity');
                $sourceId = $rawRecommendation['source_warehouse_id'] ?? null;
                $targetId = $rawRecommendation['target_warehouse_id'] ?? null;
                $itemId = $rawRecommendation['item_id'] ?? null;

                if (! is_int($sourceId) || ! is_int($targetId) || ! is_int($itemId)
                    || $sourceId !== (int) $candidate['source_warehouse_id']
                    || $targetId !== (int) $candidate['target_warehouse_id']
                    || $itemId !== (int) $candidate['item_id']) {
                    $this->fail('invalid_output', 'recommendations.'.$index.' 的来源仓、目标仓或商品与候选不一致');
                }

                $available = $this->candidateQuantity($candidate, 'available_quantity');

                if (Quantity::compare($quantity, $available) > 0) {
                    $this->fail('business_conflict', '跨仓建议数量超过当前可调拨量：'.$candidateKey);
                }

                $demandKey = $targetId.'|'.$itemId;
                $sourceKey = $sourceId.'|'.$itemId;
                $demandTotals[$demandKey] = Quantity::add($demandTotals[$demandKey] ?? '0.000', $quantity);
                $sourceTotals[$sourceKey] = Quantity::add($sourceTotals[$sourceKey] ?? '0.000', $quantity);
                $sourceMaxAvailable[$sourceKey] = max(
                    (float) ($sourceMaxAvailable[$sourceKey] ?? 0.0),
                    (float) $available,
                );
            } else {
                if ($rawQuantity !== null && $rawQuantity !== '') {
                    if (! is_string($rawQuantity) && ! is_int($rawQuantity) && ! is_float($rawQuantity)) {
                        $this->fail('invalid_output', 'recommendations.'.$index.'.quantity 无效');
                    }

                    $quantity = $this->positiveQuantity((string) $rawQuantity, 'recommendations.'.$index.'.quantity');
                    $planned = $this->candidateQuantity($candidate, 'planned_quantity');

                    if (Quantity::compare($quantity, $planned) > 0) {
                        $this->fail('business_conflict', '建议数量超过候选计划数量：'.$candidateKey);
                    }
                }
            }

            $recommendation = [
                'candidate_key' => $candidateKey,
                'reason' => trim($reason),
                'quantity' => $quantity,
            ];

            if ($scenario === StrategyType::CrossWarehousePlanning) {
                $recommendation['source_warehouse_id'] = (int) $rawRecommendation['source_warehouse_id'];
                $recommendation['target_warehouse_id'] = (int) $rawRecommendation['target_warehouse_id'];
                $recommendation['item_id'] = (int) $rawRecommendation['item_id'];
            }

            $normalizedRecommendations[] = $recommendation;
        }

        if ($scenario === StrategyType::Recommendation
            && $mode === 'outbound_suggestion'
            && $requestedQuantity !== null
            && Quantity::compare($outboundSuggestedTotal, $requestedQuantity) > 0) {
            $this->fail('business_conflict', '批次建议总数量超过请求数量');
        }

        if ($scenario === StrategyType::CrossWarehousePlanning) {
            foreach ($demandTotals as $demandKey => $total) {
                [$targetId, $itemId] = array_map('intval', explode('|', (string) $demandKey));
                $requested = null;

                foreach ($candidateMap as $candidate) {
                    if ((int) $candidate['target_warehouse_id'] === $targetId
                        && (int) $candidate['item_id'] === $itemId) {
                        $requested = (string) $candidate['requested_quantity'];
                        break;
                    }
                }

                if ($requested !== null && Quantity::compare($total, $requested) > 0) {
                    $this->fail('business_conflict', '跨仓建议超过目标仓需求数量');
                }
            }

            foreach ($sourceTotals as $sourceKey => $total) {
                $sourceKey = (string) $sourceKey;
                $maxAvailable = (string) number_format((float) ($sourceMaxAvailable[$sourceKey] ?? 0.0), 3, '.', '');

                if (Quantity::compare($total, $maxAvailable) > 0) {
                    $this->fail('business_conflict', '跨仓建议累计数量超过来源仓可调拨量');
                }
            }
        }

        return [
            'summary' => trim($summary),
            'recommendations' => $normalizedRecommendations,
            'data_limits' => $dataLimits,
        ];
    }

    /**
     * @return list<string>
     */
    private function validateDataLimits(mixed $value): array
    {
        if (! is_array($value) || ! array_is_list($value) || count($value) > 20) {
            $this->fail('invalid_output', 'data_limits 必须是最多 20 项的字符串数组');
        }

        $limits = [];

        foreach ($value as $item) {
            if (! is_string($item) || mb_strlen($item) > 300) {
                $this->fail('invalid_output', 'data_limits 必须是字符串且单项不超过 300 字');
            }

            $limits[] = $item;
        }

        return $limits;
    }

    private function positiveQuantity(string $raw, string $path): string
    {
        if (! is_numeric($raw)) {
            $this->fail('invalid_output', $path.' 必须是数字');
        }

        $quantity = Quantity::normalize($raw);

        if (! Quantity::isPositive($quantity)) {
            $this->fail('invalid_output', $path.' 必须大于 0');
        }

        return $quantity;
    }

    /**
     * @param  array<string, mixed>  $candidate
     */
    private function candidateQuantity(array $candidate, string $field): string
    {
        $value = $candidate[$field] ?? null;

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            $this->fail('business_conflict', '候选缺少可校验的数量字段：'.$field);
        }

        return Quantity::normalize((string) $value);
    }

    /**
     * @param  list<string>  $errors
     */
    private function fail(string $errorCode, string $message, array $errors = []): never
    {
        throw new AgentOutputValidationException(
            $errorCode,
            $message,
            $errors === [] ? [$message] : $errors,
        );
    }
}
