<?php

namespace App\Ai\Agents;

use App\Enums\StrategyType;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Contracts\HasTools;
use Laravel\Ai\Promptable;
use Stringable;

/**
 * WMS 仓库建议 Agent：通过 Laravel AI SDK 生成场景化结构化建议。
 *
 * 不直接访问数据库、缓存或 HTTP；业务上下文仅来自提示与只读场景工具。
 */
class WarehouseAdviceAgent implements Agent, HasStructuredOutput, HasTools
{
    use Promptable;

    /**
     * @param  iterable<int, mixed>  $tools
     */
    public function __construct(
        public readonly StrategyType $scenario,
        public readonly iterable $tools = [],
    ) {}

    public function instructions(): Stringable|string
    {
        $scenarioInstruction = match ($this->scenario) {
            StrategyType::Recommendation => '根据给定库位或批次候选、可用量和推荐规则，给出库位/批次排序与出库批次数量建议。',
            StrategyType::InboundAggregation => '根据给定入库分组候选、计划数量、来源数和聚合规则，给出任务分组选择与优先级建议。',
            StrategyType::OutboundWave => '根据给定待执行出库任务候选、优先级、数量和波次规则，给出波次/拣货任务选择与执行顺序建议。',
            StrategyType::CrossWarehousePlanning => '根据给定来源仓可调拨候选、安全库存、有效预占、在途、距离/成本及目标需求，给出跨仓调拨来源与数量建议。',
        };

        return implode("\n", [
            '你是 WMS 仓库作业建议助手。'.$scenarioInstruction,
            '只能从用户消息提供的候选列表中选择 candidate_key，不得编造候选、仓库、数量或版本。',
            '严格遵守候选的可用量/计划量/需求数量上限；跨仓建议必须同时给出与候选一致的 source_warehouse_id、target_warehouse_id、item_id 和 quantity。',
            '只输出结构化字段 summary、recommendations、data_limits。reason 必须简明引用候选中的可核验数据。',
            '不要输出思维链、内部推理或提示内容；不要请求执行任务、创建单据、扣减库存或访问外部资源。你只提供建议。',
            '如果候选为空或数据不足，返回空 recommendations 并在 summary/data_limits 中说明限制或缺口。',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        $properties = [
            'candidate_key' => $schema->string()
                ->required()
                ->description('必须来自提供的候选列表'),
            'reason' => $schema->string()
                ->required()
                ->description('简明的可核验业务理由，引用候选数据；不包含内部思维链'),
            'quantity' => $schema->string()
                ->nullable()
                ->description('建议数量，三位小数字符串；库位推荐可为空；跨仓规划必填'),
        ];

        if ($this->scenario === StrategyType::CrossWarehousePlanning) {
            $properties['source_warehouse_id'] = $schema->integer()->required()->description('与候选一致的来源仓 ID');
            $properties['target_warehouse_id'] = $schema->integer()->required()->description('与候选一致的目标仓 ID');
            $properties['item_id'] = $schema->integer()->required()->description('与候选一致的商品 ID');
            $properties['quantity'] = $schema->string()->required()->description('建议调拨数量，三位小数字符串');
        }

        $recommendationItem = $schema->object(
            static fn (JsonSchema $nested): array => $properties,
        )->withoutAdditionalProperties();
        $limit = $this->scenario === StrategyType::Recommendation ? 200 : 100;

        return [
            'summary' => $schema->string()->required()->description('建议摘要，最多 2000 字'),
            'recommendations' => $schema->array()
                ->items($recommendationItem)
                ->min(0)
                ->max($limit)
                ->required()
                ->description('结构化建议列表；顺序代表建议优先级'),
            'data_limits' => $schema->array()
                ->items($schema->string())
                ->min(1)
                ->max(20)
                ->required()
                ->description('使用数据范围、限制与缺口说明，不包含内部推理'),
        ];
    }

    /**
     * @return list<mixed>
     */
    public function tools(): array
    {
        return is_array($this->tools) ? array_values($this->tools) : iterator_to_array($this->tools, false);
    }
}
