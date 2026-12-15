<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\AgentCommand;
use App\Models\AgentDecision;
use App\Models\AgentManualItem;
use App\Models\User;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Agent 自动化失败/队列耗尽后的人工处理项：同命令去重、重新失败重开、人工处理后留痕。
 */
class AgentManualService
{
    public function record(
        AgentCommand $command,
        string $errorCode,
        string $message,
        ?int $attempts = null,
    ): AgentManualItem {
        $dedupeKey = 'agent-command:'.$command->getKey();
        $attempts = max(1, $attempts ?? $command->attempts, $command->attempts);

        return DB::transaction(function () use ($command, $dedupeKey, $errorCode, $message, $attempts): AgentManualItem {
            $item = AgentManualItem::query()
                ->where('dedupe_key', $dedupeKey)
                ->lockForUpdate()
                ->first();
            $payload = [
                'agent_id' => $command->agent_id,
                'triggered_by' => $command->triggered_by,
                'warehouse_id' => $command->warehouse_id,
                'action' => $command->action->value,
                'status' => 'open',
                'attempts' => max($attempts, $item instanceof AgentManualItem ? $item->attempts : 1),
                'error_code' => $errorCode,
                'last_error' => mb_substr($message, 0, 1000),
                'context' => [
                    'agent_id' => $command->agent_id,
                    'action' => $command->action->value,
                    'warehouse_id' => $command->warehouse_id,
                    'idempotency_key' => $command->idempotency_key,
                    'quantity' => $command->quantity,
                    'payload' => $command->payload,
                ],
                'resolution_note' => null,
                'resolved_by' => null,
                'resolved_at' => null,
            ];

            if ($item instanceof AgentManualItem) {
                $item->update($payload);

                return $item->refresh();
            }

            return AgentManualItem::query()->create([
                'agent_command_id' => $command->getKey(),
                'dedupe_key' => $dedupeKey,
                ...$payload,
            ]);
        }, attempts: 3);
    }

    /**
     * Agent 建议的模型/工具/策略失败或人工回退也进入同一人工处理列表。
     */
    public function recordForDecision(
        AgentDecision $decision,
        string $errorCode,
        string $message,
    ): AgentManualItem {
        $dedupeKey = 'agent-decision:'.$decision->getKey();
        $message = mb_substr($message, 0, 1000);

        return DB::transaction(function () use ($decision, $dedupeKey, $errorCode, $message): AgentManualItem {
            $item = AgentManualItem::query()
                ->where('dedupe_key', $dedupeKey)
                ->lockForUpdate()
                ->first();
            $payload = [
                'agent_command_id' => null,
                'agent_decision_id' => $decision->getKey(),
                'agent_id' => $decision->agent_id,
                'triggered_by' => $decision->triggered_by,
                'warehouse_id' => $decision->warehouse_id,
                'action' => 'agent_decision:'.$decision->scenario->value,
                'status' => 'open',
                'attempts' => max(1, $decision->attempts, $item instanceof AgentManualItem ? $item->attempts : 1),
                'error_code' => $errorCode,
                'last_error' => $message,
                'context' => [
                    'decision_id' => $decision->getKey(),
                    'scenario' => $decision->scenario->value,
                    'agent_id' => $decision->agent_id,
                    'warehouse_id' => $decision->warehouse_id,
                    'model' => $decision->model,
                    'provider' => $decision->provider,
                    'prompt_version' => $decision->prompt_version,
                    'strategy_version_id' => $decision->strategy_version_id,
                    'status' => $decision->status->value,
                    'parameters' => $decision->parameters,
                ],
                'resolution_note' => null,
                'resolved_by' => null,
                'resolved_at' => null,
            ];

            if ($item instanceof AgentManualItem) {
                $item->update($payload);

                return $item->refresh();
            }

            return AgentManualItem::query()->create([
                'dedupe_key' => $dedupeKey,
                ...$payload,
            ]);
        }, attempts: 3);
    }

    public function resolve(User $actor, AgentManualItem $item, ?string $note = null): AgentManualItem
    {
        if (! $actor->hasPermission('agent.manual.resolve')) {
            throw new AuthorizationException('没有权限处理 Agent 人工处理项');
        }

        if ($item->warehouse_id !== null) {
            WarehouseAccess::assert($actor, $item->warehouse_id);
        }

        if ($note !== null && strlen(trim($note)) > 500) {
            throw new BusinessRuleException('人工处理说明不能超过 500 字');
        }

        return DB::transaction(function () use ($actor, $item, $note): AgentManualItem {
            $locked = AgentManualItem::query()->whereKey($item->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === 'resolved') {
                return $locked;
            }

            $locked->update([
                'status' => 'resolved',
                'resolution_note' => $note,
                'resolved_by' => $actor->getKey(),
                'resolved_at' => now(),
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }
}
