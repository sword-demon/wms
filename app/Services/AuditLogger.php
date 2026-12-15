<?php

namespace App\Services;

use App\Models\AgentAuthorization;
use App\Models\AgentCommand;
use App\Models\AgentDecision;
use App\Models\AgentManualItem;
use App\Models\AuditLog;
use App\Models\CustomStrategyVersion;
use App\Models\Document;
use App\Models\InboundTask;
use App\Models\InboundTaskManualItem;
use App\Models\InboundTaskRuleVersion;
use App\Models\Item;
use App\Models\ItemCategory;
use App\Models\Location;
use App\Models\OutboundTask;
use App\Models\OutboundTaskManualItem;
use App\Models\OutboundWave;
use App\Models\OutboundWaveDecision;
use App\Models\OutboundWaveRuleVersion;
use App\Models\Partner;
use App\Models\Role;
use App\Models\SafetyStock;
use App\Models\SystemParam;
use App\Models\TransferPlan;
use App\Models\TransferPlanAdjustment;
use App\Models\TransferPlanPolicyVersion;
use App\Models\TransferRoute;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Zone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * 审计日志写入。
 *
 * 只在操作成功之后调用，因此日志与实际发生的变更一一对应；
 * 登录失败这类没有成功结果的操作由调用方显式记录。
 */
class AuditLogger
{
    /**
     * 目标类型名：与接口里的资源名保持一致，避免出现 itemcategory 这类类名。
     *
     * @var array<class-string<Model>, string>
     */
    private const TARGET_TYPES = [
        Document::class => 'document',
        Warehouse::class => 'warehouse',
        Zone::class => 'zone',
        Location::class => 'location',
        Item::class => 'item',
        ItemCategory::class => 'item_category',
        Partner::class => 'partner',
        User::class => 'user',
        Role::class => 'role',
        SystemParam::class => 'param',
        InboundTask::class => 'inbound_task',
        InboundTaskRuleVersion::class => 'inbound_task_rule',
        InboundTaskManualItem::class => 'inbound_task_manual_item',
        OutboundTask::class => 'outbound_task',
        OutboundWave::class => 'outbound_wave',
        OutboundWaveRuleVersion::class => 'outbound_wave_rule',
        OutboundWaveDecision::class => 'outbound_wave_decision',
        OutboundTaskManualItem::class => 'outbound_task_manual_item',
        SafetyStock::class => 'safety_stock',
        TransferRoute::class => 'transfer_route',
        TransferPlanPolicyVersion::class => 'transfer_plan_policy',
        TransferPlan::class => 'transfer_plan',
        TransferPlanAdjustment::class => 'transfer_plan_adjustment',
        AgentAuthorization::class => 'agent_authorization',
        CustomStrategyVersion::class => 'custom_strategy',
        AgentDecision::class => 'agent_decision',
        AgentCommand::class => 'agent_command',
        AgentManualItem::class => 'agent_manual_item',
    ];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(
        ?User $user,
        string $action,
        ?Model $target = null,
        array $payload = [],
        ?Request $request = null,
    ): AuditLog {
        return AuditLog::query()->create([
            'user_id' => $user?->getKey(),
            'action' => $action,
            'target_type' => $target === null ? null : $this->targetType($target),
            'target_id' => $target?->getKey(),
            'payload' => $payload === [] ? null : $this->redact($payload),
            'ip' => $request?->ip(),
            'created_at' => now(),
        ]);
    }

    /**
     * 从请求里取当前用户与来源 IP。
     *
     * @param  array<string, mixed>  $payload
     */
    public function recordForRequest(
        Request $request,
        string $action,
        ?Model $target = null,
        array $payload = [],
    ): AuditLog {
        $user = $request->user();

        return $this->record(
            $user instanceof User ? $user : null,
            $action,
            $target,
            $payload,
            $request,
        );
    }

    private function targetType(Model $target): string
    {
        return self::TARGET_TYPES[$target::class] ?? Str::snake(class_basename($target));
    }

    /**
     * 口令、令牌一类的字段一律不落库。
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function redact(array $payload): array
    {
        $redacted = [];

        foreach ($payload as $key => $value) {
            if (preg_match('/password|secret|token|authorization/i', (string) $key) === 1) {
                $redacted[$key] = '***';

                continue;
            }

            $redacted[$key] = is_array($value) ? $this->redact($value) : $value;
        }

        return $redacted;
    }
}
