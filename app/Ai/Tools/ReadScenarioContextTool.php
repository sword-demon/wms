<?php

namespace App\Ai\Tools;

use App\Enums\StrategyType;
use App\Models\User;
use App\Services\AgentScenarioService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * 只读场景上下文工具：仅封装 AgentScenarioService（其内部只调用既有查询/规划服务），
 * 不写数据库、不读取缓存、不发起任意 HTTP，也不暴露未授权仓库。
 */
class ReadScenarioContextTool implements Tool
{
    /**
     * @param  array<string, mixed>  $parameters
     */
    public function __construct(
        private readonly AgentScenarioService $scenarios,
        private readonly User $actor,
        private readonly StrategyType $scenario,
        private readonly int $warehouseId,
        private readonly array $parameters,
    ) {}

    public function description(): Stringable|string
    {
        return '只读读取当前场景的最新脱敏候选列表与确定性基线建议；用于核对最新状态，不会创建任务、预占、单据或库存流水。';
    }

    public function handle(Request $request): Stringable|string
    {
        $scope = $request['scope'] ?? 'all';
        $scope = is_string($scope) && in_array($scope, ['candidates', 'baseline', 'all'], true)
            ? $scope
            : 'all';
        $commandId = $request['command_id'] ?? null;
        $commandId = is_string($commandId) && strlen($commandId) <= 100 ? $commandId : null;
        $context = $this->scenarios->context(
            $this->actor,
            $this->scenario,
            $this->warehouseId,
            $this->parameters,
        );
        $payload = match ($scope) {
            'candidates' => ['candidates' => $context['candidates']],
            'baseline' => ['baseline' => $context['baseline']],
            default => [
                'candidates' => $context['candidates'],
                'baseline' => $context['baseline'],
            ],
        };
        $payload['command_id'] = $commandId;

        return json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'scope' => $schema->string()
                ->enum(['candidates', 'baseline', 'all'])
                ->nullable()
                ->description('读取范围：candidates、baseline 或 all（默认 all）'),
            'command_id' => $schema->string()
                ->nullable()
                ->description('幂等命令标识；只读工具可安全重放相同命令'),
        ];
    }
}
