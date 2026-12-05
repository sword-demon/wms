<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\User;
use App\Services\AuditLogger;
use App\Support\SystemParams;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

trait ApiHelpers
{
    /**
     * 取出当前登录用户；中间件已保证存在，这里只做类型收窄。
     */
    protected function user(Request $request): User
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new AuthenticationException;
        }

        return $user;
    }

    protected function perPage(Request $request): int
    {
        $perPage = $request->integer('per_page', (int) SystemParams::get(SystemParams::DEFAULT_PER_PAGE));

        return max(1, min(100, $perPage));
    }

    /**
     * 记录一条审计日志：操作成功之后调用，payload 里的口令类字段会被脱敏。
     *
     * @param  array<string, mixed>  $payload
     */
    protected function audit(Request $request, string $action, ?Model $target = null, array $payload = []): void
    {
        app(AuditLogger::class)->recordForRequest($request, $action, $target, $payload);
    }

    /**
     * @return array{page: int, per_page: int}
     */
    protected function pagination(Request $request): array
    {
        return [
            'page' => max(1, $request->integer('page', 1)),
            'per_page' => $this->perPage($request),
        ];
    }
}
