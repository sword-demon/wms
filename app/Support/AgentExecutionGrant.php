<?php

namespace App\Support;

use App\Enums\AgentAction;
use App\Models\User;

/**
 * Agent 执行命令在完成显式授权校验后，向既有业务服务传递的最小授权凭证。
 * 只放行当前动作对应的服务权限，且只对同一 Agent 身份有效。
 */
final class AgentExecutionGrant
{
    /**
     * @param  list<int>  $warehouseIds
     */
    public function __construct(
        public readonly int $agentId,
        public readonly AgentAction $action,
        public readonly array $warehouseIds,
        public readonly string $quantity,
    ) {}

    public function permits(User $actor, string $permission): bool
    {
        return $actor->is_agent
            && $actor->getKey() === $this->agentId
            && in_array($permission, $this->action->grantablePermissions(), true);
    }
}
