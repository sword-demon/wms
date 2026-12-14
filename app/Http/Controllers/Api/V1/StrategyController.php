<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\StrategyType;
use App\Enums\StrategyVersionStatus;
use App\Exceptions\BusinessRuleException;
use App\Exceptions\StrategyRuntimeException;
use App\Http\Controllers\Api\V1\Concerns\ApiHelpers;
use App\Http\Controllers\Controller;
use App\Http\Resources\CustomStrategyVersionResource;
use App\Models\CustomStrategyVersion;
use App\Services\CustomStrategyService;
use App\Support\ApiResponse;
use App\Support\StrategySchema;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StrategyController extends Controller
{
    use ApiHelpers;

    public function index(Request $request, CustomStrategyService $service): JsonResponse
    {
        $validated = $request->validate([
            'strategy_type' => ['nullable', 'string', Rule::enum(StrategyType::class)],
            'status' => ['nullable', 'string', Rule::enum(StrategyVersionStatus::class)],
        ]);
        $type = isset($validated['strategy_type'])
            ? StrategyType::from($validated['strategy_type'])
            : null;
        $status = isset($validated['status'])
            ? StrategyVersionStatus::from($validated['status'])
            : null;
        $versions = $service->versions($type, $status);

        return ApiResponse::success([
            'definitions' => $service->definitions(),
            'versions' => $versions
                ->map(fn (CustomStrategyVersion $version): array => CustomStrategyVersionResource::make($version)->resolve($request))
                ->all(),
        ]);
    }

    public function show(string $type, Request $request, CustomStrategyService $service): JsonResponse
    {
        $strategyType = StrategyType::tryFrom($type);

        if ($strategyType === null) {
            throw new BusinessRuleException('不支持的策略类型');
        }

        $versions = $service->versions($strategyType);
        $active = $service->latestPublished($strategyType);

        return ApiResponse::success([
            'definition' => StrategySchema::describe($strategyType),
            'active_version_id' => $active?->getKey(),
            'active_version' => $active?->version,
            'versions' => $versions
                ->map(fn (CustomStrategyVersion $version): array => CustomStrategyVersionResource::make($version)->resolve($request))
                ->all(),
        ]);
    }

    public function createDraft(
        Request $request,
        string $type,
        CustomStrategyService $service,
    ): JsonResponse {
        $strategyType = StrategyType::tryFrom($type);

        if ($strategyType === null) {
            throw new BusinessRuleException('不支持的策略类型');
        }

        $validated = $request->validate([
            'rules' => ['sometimes', 'array'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $rules = $validated['rules'] ?? StrategySchema::defaultRules();
        $version = $service->createDraft(
            $this->user($request),
            $strategyType,
            $rules,
            $validated['note'] ?? null,
        );
        $version->load(['creator', 'publisher', 'disabler']);

        $this->audit($request, 'system.strategy.create', $version, [
            'strategy_type' => $version->strategy_type->value,
            'version' => $version->version,
            'note' => $version->note,
        ]);

        return ApiResponse::success(
            ['strategy_version' => CustomStrategyVersionResource::make($version)->resolve($request)],
            '策略草稿已创建',
            201,
        );
    }

    public function updateDraft(
        Request $request,
        CustomStrategyVersion $version,
        CustomStrategyService $service,
    ): JsonResponse {
        $validated = $request->validate([
            'rules' => ['required', 'array'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $updated = $service->updateDraft(
            $this->user($request),
            $version,
            $validated['rules'],
            $validated['note'] ?? null,
        );
        $updated->load(['creator', 'publisher', 'disabler']);

        $this->audit($request, 'system.strategy.update', $updated, [
            'strategy_type' => $updated->strategy_type->value,
            'version' => $updated->version,
            'rules' => $updated->rules,
        ]);

        return ApiResponse::success(
            ['strategy_version' => CustomStrategyVersionResource::make($updated)->resolve($request)],
            '策略草稿已更新',
        );
    }

    public function publish(
        Request $request,
        CustomStrategyVersion $version,
        CustomStrategyService $service,
    ): JsonResponse {
        $published = $service->publish($this->user($request), $version);
        $published->load(['creator', 'publisher', 'disabler']);

        $this->audit($request, 'system.strategy.publish', $published, [
            'strategy_type' => $published->strategy_type->value,
            'version' => $published->version,
            'previous_version_id' => $published->previous_version_id,
            'diff' => $published->diff,
        ]);

        return ApiResponse::success(
            ['strategy_version' => CustomStrategyVersionResource::make($published)->resolve($request)],
            '策略版本已发布并生效',
        );
    }

    public function disable(
        Request $request,
        CustomStrategyVersion $version,
        CustomStrategyService $service,
    ): JsonResponse {
        $wasPublished = $version->status === StrategyVersionStatus::Published;
        $disabled = $service->disable($this->user($request), $version);
        $disabled->load(['creator', 'publisher', 'disabler']);

        if ($wasPublished) {
            $this->audit($request, 'system.strategy.disable', $disabled, [
                'strategy_type' => $disabled->strategy_type->value,
                'version' => $disabled->version,
            ]);
        }

        return ApiResponse::success(
            ['strategy_version' => CustomStrategyVersionResource::make($disabled)->resolve($request)],
            '策略版本已停用',
        );
    }

    public function rollback(
        Request $request,
        CustomStrategyVersion $version,
        CustomStrategyService $service,
    ): JsonResponse {
        $rolledBack = $service->rollback($this->user($request), $version);
        $rolledBack->load(['creator', 'publisher', 'disabler']);

        $this->audit($request, 'system.strategy.rollback', $rolledBack, [
            'strategy_type' => $rolledBack->strategy_type->value,
            'version' => $rolledBack->version,
            'rollback_of_id' => $rolledBack->rollback_of_id,
            'previous_version_id' => $rolledBack->previous_version_id,
            'diff' => $rolledBack->diff,
        ]);

        return ApiResponse::success(
            ['strategy_version' => CustomStrategyVersionResource::make($rolledBack)->resolve($request)],
            '已通过发布旧版本规则完成回滚',
            201,
        );
    }

    public function simulate(
        Request $request,
        string $type,
        CustomStrategyService $service,
    ): JsonResponse {
        $strategyType = StrategyType::tryFrom($type);

        if ($strategyType === null) {
            throw new BusinessRuleException('不支持的策略类型');
        }

        $validated = $request->validate([
            'version_id' => ['nullable', 'integer', 'exists:custom_strategy_versions,id'],
            'rules' => ['required_without:version_id', 'nullable', 'array'],
            'context' => ['sometimes', 'array'],
            'candidates' => ['required', 'array', 'max:100'],
            'candidates.*' => ['required', 'array'],
        ]);
        $sourceVersion = null;

        if (isset($validated['version_id'])) {
            $sourceVersion = CustomStrategyVersion::query()->findOrFail((int) $validated['version_id']);

            if ($sourceVersion->strategy_type !== $strategyType) {
                throw new BusinessRuleException('模拟版本与策略类型不匹配');
            }

            $rules = $sourceVersion->rules;
        } else {
            $rules = $validated['rules'] ?? StrategySchema::defaultRules();
        }

        try {
            $result = $service->simulate(
                $this->user($request),
                $strategyType,
                $rules,
                $validated['context'] ?? [],
                $validated['candidates'],
            );
        } catch (StrategyRuntimeException $exception) {
            return ApiResponse::error($exception->getMessage(), 422, [
                'strategy_runtime' => [$exception->getMessage()],
            ]);
        }

        $result['source_version_id'] = $sourceVersion?->getKey();

        return ApiResponse::success($result, '策略模拟完成（未产生业务副作用）');
    }
}
