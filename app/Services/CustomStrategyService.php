<?php

namespace App\Services;

use App\Enums\StrategyType;
use App\Enums\StrategyVersionStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\CustomStrategyVersion;
use App\Models\User;
use App\Support\StrategySchema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * 声明式策略生命周期（草稿/编辑/发布/停用/回滚）、模拟与运行期决策。
 */
class CustomStrategyService
{
    public function __construct(
        private readonly CustomStrategyEngine $engine,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function definitions(): array
    {
        $definitions = [];

        foreach (StrategyType::cases() as $type) {
            $definition = StrategySchema::describe($type);
            $active = $this->latestPublished($type);
            $definition['active_version_id'] = $active?->getKey();
            $definition['active_version'] = $active?->version;
            $definitions[] = $definition;
        }

        return $definitions;
    }

    /**
     * @return Collection<int, CustomStrategyVersion>
     */
    public function versions(?StrategyType $type = null, ?StrategyVersionStatus $status = null): Collection
    {
        $query = CustomStrategyVersion::query()
            ->with(['creator', 'publisher', 'disabler'])
            ->orderBy('strategy_type')
            ->orderByDesc('version');

        if ($type !== null) {
            $query->where('strategy_type', $type->value);
        }

        if ($status !== null) {
            $query->where('status', $status->value);
        }

        return $query->get();
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public function createDraft(
        User $actor,
        StrategyType $type,
        array $rules,
        ?string $note = null,
    ): CustomStrategyVersion {
        $this->assertCanManage($actor);
        $normalized = $this->engine->normalize($type, $rules);

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            try {
                return DB::transaction(function () use ($actor, $type, $normalized, $note): CustomStrategyVersion {
                    $latest = CustomStrategyVersion::query()
                        ->where('strategy_type', $type->value)
                        ->orderByDesc('version')
                        ->lockForUpdate()
                        ->first();
                    $version = $latest === null ? 1 : $latest->version + 1;

                    return CustomStrategyVersion::query()->create([
                        'strategy_type' => $type,
                        'version' => $version,
                        'status' => StrategyVersionStatus::Draft,
                        'rules' => $normalized,
                        'note' => $note,
                        'created_by' => $actor->getKey(),
                        'updated_by' => $actor->getKey(),
                    ]);
                }, attempts: 3);
            } catch (UniqueConstraintViolationException $exception) {
                if ($attempt === 3) {
                    throw $exception;
                }
            }
        }

        throw new BusinessRuleException('策略草稿版本号分配冲突，请重试');
    }

    /**
     * @param  array<string, mixed>  $rules
     */
    public function updateDraft(
        User $actor,
        CustomStrategyVersion $version,
        array $rules,
        ?string $note = null,
    ): CustomStrategyVersion {
        $this->assertCanManage($actor);

        return DB::transaction(function () use ($actor, $version, $rules, $note): CustomStrategyVersion {
            $locked = CustomStrategyVersion::query()->whereKey($version->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== StrategyVersionStatus::Draft) {
                throw new BusinessRuleException('只有草稿状态的策略版本可以编辑');
            }

            $normalized = $this->engine->normalize($locked->strategy_type, $rules);
            $locked->update([
                'rules' => $normalized,
                'note' => $note,
                'updated_by' => $actor->getKey(),
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }

    public function publish(User $actor, CustomStrategyVersion $version): CustomStrategyVersion
    {
        $this->assertCanManage($actor);

        return DB::transaction(function () use ($actor, $version): CustomStrategyVersion {
            $locked = CustomStrategyVersion::query()->whereKey($version->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status !== StrategyVersionStatus::Draft) {
                throw new BusinessRuleException('只有草稿状态的策略版本可以发布');
            }

            $normalized = $this->engine->normalize($locked->strategy_type, $locked->rules);
            $previousCollection = $this->publishedForType($locked->strategy_type, true);
            $previousId = $previousCollection->isEmpty() ? null : $previousCollection->first()->getKey();
            $previousRules = $previousCollection->isEmpty()
                ? StrategySchema::defaultRules()
                : $previousCollection->first()->rules;
            $this->disablePublishedForType($actor, $locked->strategy_type, $locked->getKey());
            $diff = [
                'previous_version_id' => $previousId,
                'changes' => $this->diff($previousRules, $normalized),
            ];
            $locked->update([
                'rules' => $normalized,
                'status' => StrategyVersionStatus::Published,
                'published_by' => $actor->getKey(),
                'published_at' => now(),
                'updated_by' => $actor->getKey(),
                'previous_version_id' => $previousId,
                'diff' => $diff,
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }

    public function disable(User $actor, CustomStrategyVersion $version): CustomStrategyVersion
    {
        $this->assertCanManage($actor);

        return DB::transaction(function () use ($actor, $version): CustomStrategyVersion {
            $locked = CustomStrategyVersion::query()->whereKey($version->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === StrategyVersionStatus::Disabled) {
                return $locked;
            }

            if ($locked->status !== StrategyVersionStatus::Published) {
                throw new BusinessRuleException('只有已发布的策略版本可以停用');
            }

            $locked->update([
                'status' => StrategyVersionStatus::Disabled,
                'disabled_by' => $actor->getKey(),
                'disabled_at' => now(),
                'updated_by' => $actor->getKey(),
            ]);

            return $locked->refresh();
        }, attempts: 3);
    }

    public function rollback(User $actor, CustomStrategyVersion $source): CustomStrategyVersion
    {
        $this->assertCanManage($actor);

        return DB::transaction(function () use ($actor, $source): CustomStrategyVersion {
            $lockedSource = CustomStrategyVersion::query()->whereKey($source->getKey())->lockForUpdate()->firstOrFail();

            if ($lockedSource->status === StrategyVersionStatus::Draft) {
                throw new BusinessRuleException('不能回滚到草稿策略版本');
            }

            $normalized = $this->engine->normalize($lockedSource->strategy_type, $lockedSource->rules);
            $activeCollection = $this->publishedForType($lockedSource->strategy_type, true);
            $activeId = $activeCollection->isEmpty() ? null : $activeCollection->first()->getKey();
            $activeRules = $activeCollection->isEmpty()
                ? StrategySchema::defaultRules()
                : $activeCollection->first()->rules;

            if ($activeId === $lockedSource->getKey()) {
                throw new BusinessRuleException('目标版本已是当前生效版本，无需回滚');
            }

            $existingVersions = CustomStrategyVersion::query()
                ->where('strategy_type', $lockedSource->strategy_type->value)
                ->lockForUpdate()
                ->get(['version']);
            $nextVersion = (int) $existingVersions->max('version') + 1;
            $this->disablePublishedForType($actor, $lockedSource->strategy_type, null);
            $diff = [
                'previous_version_id' => $activeId,
                'source_version_id' => $lockedSource->getKey(),
                'changes' => $this->diff($activeRules, $normalized),
            ];

            return CustomStrategyVersion::query()->create([
                'strategy_type' => $lockedSource->strategy_type,
                'version' => $nextVersion,
                'status' => StrategyVersionStatus::Published,
                'rules' => $normalized,
                'note' => '回滚到版本 v'.$lockedSource->version,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
                'published_by' => $actor->getKey(),
                'published_at' => now(),
                'previous_version_id' => $activeId,
                'rollback_of_id' => $lockedSource->getKey(),
                'diff' => $diff,
            ]);
        }, attempts: 3);
    }

    public function latestPublished(StrategyType $type): ?CustomStrategyVersion
    {
        return $this->publishedForType($type)->first();
    }

    public function latestPublishedId(StrategyType $type): ?int
    {
        return $this->latestPublished($type)?->getKey();
    }

    /**
     * 运行期决策：解析当前生效版本并解释规则；无效/超预算时回退安全默认。
     *
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $candidates
     * @return array<string, mixed>
     */
    public function runtimeDecision(StrategyType $type, array $context, array $candidates): array
    {
        $version = $this->latestPublished($type);
        $default = $this->defaultDecision($candidates);

        if ($version === null) {
            return $default;
        }

        $startedAt = hrtime(true);

        try {
            $normalized = $this->engine->normalize($type, $version->rules);
            $result = $this->engine->evaluate($type, $normalized, $context, $candidates);
        } catch (\Throwable $exception) {
            $default['attempted_strategy_version_id'] = $version->getKey();
            $default['fallback_reason'] = $exception->getMessage();
            $default['duration_ms'] = round((hrtime(true) - $startedAt) / 1000000, 3);
            $default['used_default'] = true;

            return $default;
        }

        return [
            ...$result,
            'strategy_version_id' => $version->getKey(),
            'attempted_strategy_version_id' => $version->getKey(),
            'used_default' => false,
            'fallback_reason' => null,
        ];
    }

    /**
     * 脱敏样例模拟：纯计算，不写任何业务对象或审计。
     *
     * @param  array<string, mixed>  $rules
     * @param  array<string, mixed>  $context
     * @param  list<array<string, mixed>>  $candidates
     * @return array<string, mixed>
     */
    public function simulate(
        User $actor,
        StrategyType $type,
        array $rules,
        array $context,
        array $candidates,
    ): array {
        $this->assertCanView($actor);
        $normalized = $this->engine->normalize($type, $rules);
        $result = $this->engine->evaluate($type, $normalized, $context, $candidates);
        $allowedFields = array_flip(array_keys(StrategySchema::fields($type)));

        foreach ($result['selected'] as &$selected) {
            $selected['candidate'] = array_intersect_key($selected['candidate'], $allowedFields);
        }

        unset($selected);

        foreach ($result['excluded'] as &$excluded) {
            $excluded['candidate'] = array_intersect_key($excluded['candidate'], $allowedFields);
        }

        unset($excluded);

        return [
            'strategy_type' => $type->value,
            'used_default' => false,
            'rules' => $normalized,
            ...$result,
        ];
    }

    /**
     * @return Collection<int, CustomStrategyVersion>
     */
    private function publishedForType(StrategyType $type, bool $lock = false): Collection
    {
        $query = CustomStrategyVersion::query()
            ->where('strategy_type', $type->value)
            ->where('status', StrategyVersionStatus::Published->value)
            ->orderByDesc('version');

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    private function disablePublishedForType(User $actor, StrategyType $type, ?int $exceptId): void
    {
        $query = CustomStrategyVersion::query()
            ->where('strategy_type', $type->value)
            ->where('status', StrategyVersionStatus::Published->value);

        if ($exceptId !== null) {
            $query->where('id', '!=', $exceptId);
        }

        foreach ($query->get() as $published) {
            $published->update([
                'status' => StrategyVersionStatus::Disabled,
                'disabled_by' => $actor->getKey(),
                'disabled_at' => now(),
                'updated_by' => $actor->getKey(),
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $candidates
     * @return array<string, mixed>
     */
    private function defaultDecision(array $candidates): array
    {
        $selected = [];

        foreach ($candidates as $index => $candidate) {
            $selected[] = [
                'index' => (int) $index,
                'candidate' => $candidate,
                'score' => null,
            ];
        }

        return [
            'selected' => $selected,
            'excluded' => [],
            'thresholds' => [],
            'duration_ms' => 0.0,
            'evaluated_count' => count($candidates),
            'matched_count' => count($candidates),
            'strategy_version_id' => null,
            'attempted_strategy_version_id' => null,
            'used_default' => true,
            'fallback_reason' => null,
        ];
    }

    /**
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @return list<array{path: string, before: mixed, after: mixed}>
     */
    private function diff(array $before, array $after): array
    {
        return $this->diffValues($before, $after, '$');
    }

    /**
     * @return list<array{path: string, before: mixed, after: mixed}>
     */
    private function diffValues(mixed $before, mixed $after, string $path): array
    {
        if ($before === $after) {
            return [];
        }

        if (is_array($before) && is_array($after) && $this->isAssociative($before) && $this->isAssociative($after)) {
            $changes = [];
            $keys = array_values(array_unique(array_merge(array_keys($before), array_keys($after))));

            foreach ($keys as $key) {
                $childPath = $path.'.'.$key;
                $hasBefore = array_key_exists($key, $before);
                $hasAfter = array_key_exists($key, $after);

                if ($hasBefore && $hasAfter) {
                    $changes = array_merge($changes, $this->diffValues($before[$key], $after[$key], $childPath));
                } else {
                    $changes[] = [
                        'path' => $childPath,
                        'before' => $hasBefore ? $before[$key] : null,
                        'after' => $hasAfter ? $after[$key] : null,
                    ];
                }
            }

            return $changes;
        }

        return [['path' => $path, 'before' => $before, 'after' => $after]];
    }

    /**
     * @param  array<mixed>  $value
     */
    private function isAssociative(array $value): bool
    {
        return $value !== [] && ! array_is_list($value);
    }

    private function assertCanManage(User $actor): void
    {
        if (! $actor->hasPermission('system.strategy.manage')) {
            throw new AuthorizationException('没有权限管理声明式策略');
        }
    }

    private function assertCanView(User $actor): void
    {
        if (! $actor->hasPermission('system.strategy.view')) {
            throw new AuthorizationException('没有权限查看或模拟声明式策略');
        }
    }
}
