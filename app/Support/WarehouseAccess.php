<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * 仓库授权过滤：查询层按用户可操作的仓库收窄结果，写入层校验仓库归属。
 */
final class WarehouseAccess
{
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function apply(Builder $query, User $user, string $column = 'warehouse_id'): Builder
    {
        $allowed = $user->allowedWarehouseIds();

        if ($allowed === null) {
            return $query;
        }

        return $query->whereIn($column, $allowed);
    }

    /**
     * @throws AuthorizationException
     */
    public static function assert(User $user, int $warehouseId): void
    {
        if (! $user->canAccessWarehouse($warehouseId)) {
            throw new AuthorizationException('没有该仓库的操作权限');
        }
    }
}
