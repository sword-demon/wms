<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\TransferPlanPolicyVersion;
use App\Models\User;
use App\Support\Quantity;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * 跨仓调度策略版本（成本/距离权重、最大来源仓数量）的校验与发布。
 */
class TransferPlanPolicyService
{
    public const STRATEGY = 'cross_warehouse_planning';

    /**
     * @var list<string>
     */
    private const ALLOWED_KEYS = ['cost_weight', 'distance_weight', 'max_sources_per_item'];

    /**
     * @return array{cost_weight: string, distance_weight: string, max_sources_per_item: int|null}
     */
    public function defaultRules(): array
    {
        return [
            'cost_weight' => '1.000',
            'distance_weight' => '1.000',
            'max_sources_per_item' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array{cost_weight: string, distance_weight: string, max_sources_per_item: int|null}
     */
    public function normalize(array $rules): array
    {
        $unknown = array_values(array_diff(array_keys($rules), self::ALLOWED_KEYS));

        if ($unknown !== []) {
            throw new BusinessRuleException('跨仓规划策略包含不支持的字段', [
                'rules' => ['不支持的规则字段：'.implode(', ', $unknown)],
            ]);
        }

        $weights = [];

        foreach (['cost_weight', 'distance_weight'] as $field) {
            $raw = $rules[$field] ?? $this->defaultRules()[$field];

            if (! is_string($raw) && ! is_int($raw) && ! is_float($raw)) {
                throw new BusinessRuleException('跨仓规划权重取值无效', [
                    'rules' => [$field.' 必须是非负数值'],
                ]);
            }

            $normalized = Quantity::normalize($raw);

            if (Quantity::isNegative($normalized)) {
                throw new BusinessRuleException('跨仓规划权重取值无效', [
                    'rules' => [$field.' 必须是非负数值'],
                ]);
            }

            $weights[$field] = $normalized;
        }

        $rawMaxSources = $rules['max_sources_per_item'] ?? null;
        $maxSources = null;

        if ($rawMaxSources !== null) {
            if (! is_int($rawMaxSources) && ! (is_string($rawMaxSources) && ctype_digit($rawMaxSources))) {
                throw new BusinessRuleException('最大来源仓数量取值无效', [
                    'rules' => ['max_sources_per_item 允许范围 1 ~ 100'],
                ]);
            }

            $maxSources = (int) $rawMaxSources;

            if ($maxSources < 1 || $maxSources > 100) {
                throw new BusinessRuleException('最大来源仓数量取值无效', [
                    'rules' => ['max_sources_per_item 允许范围 1 ~ 100'],
                ]);
            }
        }

        return [
            'cost_weight' => $weights['cost_weight'],
            'distance_weight' => $weights['distance_weight'],
            'max_sources_per_item' => $maxSources,
        ];
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public function publish(User $actor, array $rules, ?string $note = null): TransferPlanPolicyVersion
    {
        if (! $actor->hasPermission('stock.transfer.plan.manage')) {
            throw new AuthorizationException('没有权限发布跨仓规划策略');
        }

        $normalized = $this->normalize($rules);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return DB::transaction(function () use ($actor, $normalized, $note): TransferPlanPolicyVersion {
                    $latest = TransferPlanPolicyVersion::query()
                        ->where('strategy', self::STRATEGY)
                        ->orderByDesc('version')
                        ->lockForUpdate()
                        ->first();
                    $version = $latest === null ? 1 : $latest->version + 1;

                    return TransferPlanPolicyVersion::query()->create([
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

        throw new BusinessRuleException('跨仓规划策略版本发布冲突，请重试');
    }

    public function latestPublished(): TransferPlanPolicyVersion
    {
        $policy = TransferPlanPolicyVersion::query()
            ->where('strategy', self::STRATEGY)
            ->where('status', 'published')
            ->orderByDesc('version')
            ->first();

        if ($policy === null) {
            throw new BusinessRuleException('尚未发布跨仓规划策略');
        }

        return $policy;
    }

    public function resolve(?int $policyVersionId): TransferPlanPolicyVersion
    {
        if ($policyVersionId === null) {
            return $this->latestPublished();
        }

        $policy = TransferPlanPolicyVersion::query()
            ->whereKey($policyVersionId)
            ->where('strategy', self::STRATEGY)
            ->where('status', 'published')
            ->first();

        if ($policy === null) {
            throw new BusinessRuleException('跨仓规划策略版本不存在或未发布');
        }

        return $policy;
    }
}
