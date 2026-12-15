<?php

namespace App\Services;

use App\Enums\AgentAction;
use App\Exceptions\BusinessRuleException;
use App\Models\AgentAuthorization;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Agent 按仓库、动作和最大数量阈值获得的显式执行授权。
 */
class AgentAuthorizationService
{
    /**
     * @param  array<string, mixed>  $data
     */
    public function grant(User $admin, array $data): AgentAuthorization
    {
        $this->assertCanManage($admin);
        $userId = (int) ($data['user_id'] ?? 0);
        $warehouseId = (int) ($data['warehouse_id'] ?? 0);
        $action = (string) ($data['action'] ?? '');
        $agent = User::query()->find($userId);

        if (! $agent instanceof User || ! $agent->is_agent) {
            throw new BusinessRuleException('授权对象必须是 Agent 系统身份');
        }

        if (! Warehouse::query()->whereKey($warehouseId)->exists()) {
            throw new BusinessRuleException('授权仓库不存在');
        }

        if (AgentAction::tryFrom($action) === null) {
            throw new BusinessRuleException('Agent 授权动作无效');
        }

        $maxQuantity = null;

        if (isset($data['max_quantity'])) {
            $maxQuantity = Quantity::normalize((string) $data['max_quantity']);

            if (Quantity::isNegative($maxQuantity)) {
                throw new BusinessRuleException('Agent 授权数量阈值不能为负数');
            }
        }

        return DB::transaction(function () use ($admin, $agent, $warehouseId, $action, $maxQuantity): AgentAuthorization {
            $authorization = AgentAuthorization::query()
                ->where('user_id', $agent->getKey())
                ->where('warehouse_id', $warehouseId)
                ->where('action', $action)
                ->lockForUpdate()
                ->first();

            if ($authorization === null) {
                return AgentAuthorization::query()->create([
                    'user_id' => $agent->getKey(),
                    'warehouse_id' => $warehouseId,
                    'action' => $action,
                    'max_quantity' => $maxQuantity,
                    'is_active' => true,
                    'granted_by' => $admin->getKey(),
                ]);
            }

            $authorization->update([
                'max_quantity' => $maxQuantity,
                'is_active' => true,
                'granted_by' => $admin->getKey(),
                'revoked_by' => null,
                'revoked_at' => null,
            ]);

            return $authorization->refresh();
        }, attempts: 3);
    }

    public function revoke(User $admin, AgentAuthorization $authorization): AgentAuthorization
    {
        $this->assertCanManage($admin);

        if (! $authorization->is_active) {
            return $authorization;
        }

        $authorization->update([
            'is_active' => false,
            'revoked_by' => $admin->getKey(),
            'revoked_at' => now(),
        ]);

        return $authorization->refresh();
    }

    public function assertAuthorized(User $agent, int $warehouseId, string $action, string $quantity): void
    {
        if (! $agent->is_agent) {
            throw new AuthorizationException('只有 Agent 系统身份使用显式授权校验');
        }

        $normalized = Quantity::normalize($quantity);
        $authorization = AgentAuthorization::query()
            ->where('user_id', $agent->getKey())
            ->where('warehouse_id', $warehouseId)
            ->where('action', $action)
            ->where('is_active', true)
            ->first();

        if ($authorization === null) {
            throw new AuthorizationException('Agent 未获得该仓库与动作的授权');
        }

        if ($authorization->max_quantity !== null
            && Quantity::compare($normalized, (string) $authorization->max_quantity) > 0) {
            throw new AuthorizationException('超过 Agent 授权数量阈值');
        }
    }

    private function assertCanManage(User $admin): void
    {
        if (! $admin->hasPermission('system.agent.authorization.manage')) {
            throw new AuthorizationException('没有权限管理 Agent 授权');
        }
    }
}
