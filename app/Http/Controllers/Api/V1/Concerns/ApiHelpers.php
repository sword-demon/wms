<?php

namespace App\Http\Controllers\Api\V1\Concerns;

use App\Models\User;
use Illuminate\Auth\AuthenticationException;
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
        $perPage = $request->integer('per_page', 20);

        return max(1, min(100, $perPage));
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
