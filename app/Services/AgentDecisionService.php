<?php

namespace App\Services;

use App\Ai\Agents\WarehouseAdviceAgent;
use App\Ai\Tools\ReadScenarioContextTool;
use App\Enums\AgentDecisionStatus;
use App\Enums\StrategyType;
use App\Exceptions\AgentOutputValidationException;
use App\Exceptions\BusinessRuleException;
use App\Models\AgentDecision;
use App\Models\User;
use App\Support\WarehouseAccess;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Collection;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Responses\Data\ToolCall;
use Laravel\Ai\Responses\Data\ToolResult;
use Throwable;

/**
 * Agent 结构化建议：只读生成、严格校验、有限重试、规则/人工回退与完整审计。
 */
class AgentDecisionService
{
    public function __construct(
        private readonly AgentScenarioService $scenarios,
        private readonly AgentAdviceValidator $validator,
        private readonly AgentManualService $manual,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     * @return array{decision: AgentDecision, replayed: bool}
     */
    public function generate(User $actor, array $data): array
    {
        if (! $actor->hasPermission('agent.decision.run')) {
            throw new AuthorizationException('没有权限触发 Agent 建议');
        }

        $scenario = StrategyType::tryFrom((string) ($data['scenario'] ?? ''));

        if ($scenario === null) {
            throw new BusinessRuleException('不支持的 Agent 建议场景');
        }

        $warehouseId = (int) ($data['warehouse_id'] ?? 0);
        $parameters = is_array($data['parameters'] ?? null) ? $data['parameters'] : [];
        $agentId = $this->resolveAgentId($actor, $data['agent_id'] ?? null);
        $idempotencyKey = isset($data['idempotency_key']) ? trim((string) $data['idempotency_key']) : null;
        $idempotencyKey = $idempotencyKey === '' ? null : $idempotencyKey;
        $startedAt = hrtime(true);
        $context = $this->scenarios->context($actor, $scenario, $warehouseId, $parameters);
        $normalizedParameters = $context['parameters'];
        $requestHash = hash('sha256', json_encode([
            'scenario' => $scenario->value,
            'warehouse_id' => $warehouseId,
            'triggered_by' => $actor->getKey(),
            'agent_id' => $agentId,
            'parameters' => $normalizedParameters,
        ], JSON_THROW_ON_ERROR));

        if ($idempotencyKey !== null) {
            $existing = AgentDecision::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                $this->assertSameRequest($existing, $actor, $requestHash);

                return ['decision' => $existing, 'replayed' => true];
            }
        }

        try {
            $decision = AgentDecision::query()->create([
                'scenario' => $scenario,
                'warehouse_id' => $warehouseId,
                'triggered_by' => $actor->getKey(),
                'agent_id' => $agentId,
                'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash,
                'parameters' => $normalizedParameters,
                'context_summary' => $context['context_summary'],
                'context_hash' => $context['context_hash'],
                'strategy_version_id' => $context['strategy_version_id'],
                'prompt_version' => (string) config('agent.prompt_version', 'wms-agent-v1'),
                'provider' => $this->configuredProvider(),
                'model' => $this->configuredModel(),
                'status' => AgentDecisionStatus::Processing,
                'baseline' => $context['baseline'],
                'attempts' => 0,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            if ($idempotencyKey === null) {
                throw $exception;
            }

            $existing = AgentDecision::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing === null) {
                throw $exception;
            }

            $this->assertSameRequest($existing, $actor, $requestHash);

            return ['decision' => $existing, 'replayed' => true];
        }

        $maxAttempts = max(1, (int) config('agent.max_attempts', 2));
        $timeout = max(1, (int) config('agent.timeout_seconds', 20));
        $backoffMs = max(0, (int) config('agent.retry_backoff_ms', 100));
        $providerName = $this->configuredProvider();
        $modelName = $this->configuredModel();
        $latestContext = $context;
        $attemptsMade = 0;
        $lastErrorCode = null;
        $lastErrorMessage = null;
        $validationErrors = [];
        $acceptedSuggestion = null;
        $provider = null;
        $model = null;
        $usage = null;
        $toolSummary = [];

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            $attemptsMade = $attempt;

            if ($attempt > 1) {
                if ($backoffMs > 0) {
                    usleep($backoffMs * 1000);
                }

                try {
                    $latestContext = $this->scenarios->context($actor, $scenario, $warehouseId, $parameters);
                } catch (AuthorizationException $exception) {
                    $lastErrorCode = 'permission_denied';
                    $lastErrorMessage = $this->sanitizeErrorMessage($exception->getMessage());

                    break;
                } catch (BusinessRuleException $exception) {
                    $lastErrorCode = 'business_conflict';
                    $lastErrorMessage = $this->sanitizeErrorMessage($exception->getMessage());

                    break;
                }
            }

            $prompt = $this->buildPrompt($scenario, $latestContext);
            $tool = new ReadScenarioContextTool(
                $this->scenarios,
                $actor,
                $scenario,
                $warehouseId,
                $latestContext['parameters'],
            );
            $agent = new WarehouseAdviceAgent($scenario, [$tool]);

            try {
                $response = $agent->prompt($prompt, [], $providerName, $modelName, $timeout);
            } catch (Throwable $exception) {
                $lastErrorCode = $this->classifyException($exception);
                $lastErrorMessage = $this->sanitizeErrorMessage($exception->getMessage());
                $validationErrors = [];

                if ($attempt < $maxAttempts && $this->isRetryable($lastErrorCode)) {
                    continue;
                }

                break;
            }

            $responseProvider = $response->meta->provider ?? $providerName;
            $responseModel = $response->meta->model ?? $modelName;
            $provider = is_string($responseProvider) && $responseProvider !== '' ? $responseProvider : null;
            $model = is_string($responseModel) && $responseModel !== '' ? $responseModel : null;
            $usage = $response->usage->toArray();
            $toolSummary = $this->summarizeTools($response->toolCalls, $response->toolResults);
            $structured = $response->structured;

            try {
                $freshContext = $this->scenarios->context($actor, $scenario, $warehouseId, $parameters);
            } catch (AuthorizationException $exception) {
                $lastErrorCode = 'permission_denied';
                $lastErrorMessage = $this->sanitizeErrorMessage($exception->getMessage());
                $validationErrors = [];

                break;
            } catch (BusinessRuleException $exception) {
                $lastErrorCode = 'business_conflict';
                $lastErrorMessage = $this->sanitizeErrorMessage($exception->getMessage());
                $validationErrors = [];

                break;
            }

            try {
                $acceptedSuggestion = $this->validator->validate(
                    $scenario,
                    $structured,
                    $freshContext,
                    $latestContext,
                );
                $latestContext = $freshContext;
                $lastErrorCode = null;
                $lastErrorMessage = null;
                $validationErrors = [];

                break;
            } catch (AgentOutputValidationException $exception) {
                $lastErrorCode = $exception->errorCode;
                $lastErrorMessage = $this->sanitizeErrorMessage($exception->getMessage());
                $validationErrors = $exception->errors;
                $latestContext = $freshContext;

                if ($attempt < $maxAttempts && in_array($exception->errorCode, ['invalid_output', 'business_conflict'], true)) {
                    continue;
                }

                break;
            }
        }

        $fallbackMode = (string) config('agent.fallback_mode', 'rule');
        $status = match (true) {
            $acceptedSuggestion !== null => AgentDecisionStatus::Completed,
            $lastErrorCode === 'permission_denied' => AgentDecisionStatus::Failed,
            $fallbackMode === 'manual' => AgentDecisionStatus::Manual,
            default => AgentDecisionStatus::Fallback,
        };
        $durationMs = (int) round((hrtime(true) - $startedAt) / 1000000);
        $decision->update([
            'parameters' => $latestContext['parameters'],
            'context_summary' => $latestContext['context_summary'],
            'context_hash' => $latestContext['context_hash'],
            'strategy_version_id' => $latestContext['strategy_version_id'],
            'provider' => $provider ?? $providerName,
            'model' => $model ?? $modelName,
            'status' => $status,
            'baseline' => $latestContext['baseline'],
            'suggestion' => $acceptedSuggestion,
            'validation_errors' => $acceptedSuggestion !== null ? null : $validationErrors,
            'tool_calls' => $toolSummary,
            'usage' => $usage,
            'attempts' => max(1, $attemptsMade),
            'duration_ms' => $durationMs,
            'error_code' => $acceptedSuggestion !== null ? null : $lastErrorCode,
            'error_message' => $acceptedSuggestion !== null ? null : $lastErrorMessage,
        ]);
        $decision->refresh();

        if ($status !== AgentDecisionStatus::Completed) {
            $this->manual->recordForDecision(
                $decision,
                $lastErrorCode,
                $lastErrorMessage,
            );
        }

        if ($status === AgentDecisionStatus::Failed) {
            throw new AuthorizationException($lastErrorMessage ?: '没有权限继续生成 Agent 建议');
        }

        return ['decision' => $decision, 'replayed' => false];
    }

    /**
     * 记录人工覆盖：保留原模型建议/基线，单独记录最终选择、操作者与原因，不改业务对象。
     *
     * @param  array<string, mixed>  $data
     */
    public function override(User $actor, AgentDecision $decision, array $data): AgentDecision
    {
        if (! $actor->hasPermission('agent.decision.override')) {
            throw new AuthorizationException('没有权限记录 Agent 建议人工覆盖');
        }

        WarehouseAccess::assert($actor, $decision->warehouse_id);

        if ($decision->status === AgentDecisionStatus::Processing) {
            throw new BusinessRuleException('处理中的 Agent 建议不能记录人工覆盖');
        }

        $selected = $data['selected'] ?? null;
        $reason = trim((string) ($data['reason'] ?? ''));

        if (! is_array($selected)) {
            throw new BusinessRuleException('人工覆盖必须提供最终选择 selected');
        }

        if ($reason === '') {
            throw new BusinessRuleException('人工覆盖必须填写原因');
        }

        $decision->update([
            'override' => [
                'selected' => $selected,
                'reason' => $reason,
                'recorded_at' => now()->toIso8601String(),
            ],
            'overridden_by' => $actor->getKey(),
            'overridden_at' => now(),
        ]);

        return $decision->refresh();
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function buildPrompt(StrategyType $scenario, array $context): string
    {
        $payload = [
            'scenario' => $scenario->value,
            'warehouse_id' => $context['warehouse_id'],
            'parameters' => $context['parameters'],
            'candidates' => $context['candidates'],
            'deterministic_baseline' => $context['baseline'],
            'strategy_version_id' => $context['strategy_version_id'],
            'legacy_version' => $context['legacy_version'],
            'data_sources' => $context['data_sources'],
        ];

        return "场景：{$scenario->label()}（{$scenario->value}）\n"
            ."仓库 ID：{$context['warehouse_id']}\n"
            .'提示模板版本：'.(string) config('agent.prompt_version', 'wms-agent-v1')."\n\n"
            .'请仅根据以下脱敏业务上下文给出结构化建议，不要执行任何业务操作：'."\n"
            .json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
    }

    private function resolveAgentId(User $actor, mixed $rawAgentId): ?int
    {
        if ($rawAgentId !== null) {
            $agent = User::query()->find((int) $rawAgentId);

            if (! $agent instanceof User || ! $agent->is_agent || ! $agent->is_active) {
                throw new AuthorizationException('指定的 Agent 身份无效或未启用');
            }

            return (int) $agent->getKey();
        }

        return $actor->is_agent ? (int) $actor->getKey() : null;
    }

    private function configuredProvider(): ?string
    {
        $provider = config('agent.provider');

        return is_string($provider) && $provider !== '' ? $provider : null;
    }

    private function configuredModel(): ?string
    {
        $model = config('agent.model');

        return is_string($model) && $model !== '' ? $model : null;
    }

    private function assertSameRequest(AgentDecision $existing, User $actor, string $requestHash): void
    {
        if ($existing->triggered_by !== $actor->getKey() || $existing->request_hash !== $requestHash) {
            throw new BusinessRuleException('幂等键已用于不同的 Agent 建议请求');
        }
    }

    private function classifyException(Throwable $exception): string
    {
        $message = strtolower($exception->getMessage());

        if ($exception instanceof RateLimitedException) {
            return 'rate_limited';
        }

        if ($exception instanceof ProviderConnectionException || $exception instanceof ProviderOverloadedException) {
            return 'provider_unavailable';
        }

        if (str_contains($message, 'timeout') || str_contains($message, 'timed out')
            || $exception instanceof ConnectionException) {
            return 'timeout';
        }

        return 'provider_error';
    }

    private function isRetryable(string $errorCode): bool
    {
        return in_array($errorCode, ['provider_unavailable', 'rate_limited', 'timeout', 'provider_error'], true);
    }

    private function sanitizeErrorMessage(string $message): string
    {
        $message = preg_replace('/\bsk-[A-Za-z0-9_\-]+\b/', '***', $message) ?? $message;
        $message = preg_replace('/Bearer\s+\S+/i', 'Bearer ***', $message) ?? $message;
        $message = preg_replace('/api[_-]?key\s*[=:]\s*\S+/i', 'api_key=***', $message) ?? $message;

        return mb_substr(trim($message), 0, 800);
    }

    /**
     * @param  Collection<int, ToolCall>  $calls
     * @param  Collection<int, ToolResult>  $results
     * @return list<array<string, mixed>>
     */
    private function summarizeTools($calls, $results): array
    {
        $summary = [];

        foreach ($calls as $call) {
            $arguments = $this->sanitizeToolArguments($call->arguments);
            $entry = [
                'name' => $call->name,
                'arguments' => $arguments,
                'arguments_hash' => hash('sha256', json_encode($call->arguments, JSON_THROW_ON_ERROR)),
            ];
            $result = $results->first(
                static fn (ToolResult $candidate): bool => $candidate->id === $call->id
                    || $candidate->name === $call->name,
            );

            if ($result instanceof ToolResult) {
                $text = $result->text();
                $entry['status'] = $result->successful() ? 'success' : ($result->denied ? 'denied' : 'failed');
                $entry['result_hash'] = hash('sha256', $text);
                $entry['result_chars'] = strlen($text);
                $entry['error'] = $result->error() === null
                    ? null
                    : mb_substr($this->sanitizeErrorMessage($result->error()), 0, 300);
            } else {
                $entry['status'] = 'unknown';
                $entry['result_hash'] = null;
                $entry['result_chars'] = 0;
                $entry['error'] = null;
            }

            $summary[] = $entry;
        }

        return $summary;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function sanitizeToolArguments(array $arguments): array
    {
        $sanitized = [];

        foreach ($arguments as $key => $value) {
            if (preg_match('/password|secret|token|authorization|api[_-]?key/i', (string) $key) === 1) {
                $sanitized[$key] = '***';

                continue;
            }

            if (is_array($value)) {
                $sanitized[$key] = $this->sanitizeToolArguments($value);
            } elseif (is_string($value)) {
                $sanitized[$key] = mb_substr($value, 0, 300);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }
}
