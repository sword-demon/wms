<?php

namespace App\Support;

use App\Enums\DocumentType;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * 单据类型与权限码的对应关系。
 *
 * 单据共用一套接口，权限码按类型区分，因此在控制器里按类型判定。
 */
final class DocumentPermissions
{
    public static function code(DocumentType $type, string $action): string
    {
        $prefix = match ($type) {
            DocumentType::Inbound => 'inbound.order',
            DocumentType::Outbound => 'outbound.order',
            DocumentType::Move => 'stock.move',
            DocumentType::Transfer => 'stock.transfer',
            DocumentType::Stocktake => 'stocktake.order',
        };

        return $prefix.'.'.$action;
    }

    /**
     * @throws AuthorizationException
     */
    public static function assert(User $user, DocumentType $type, string $action): void
    {
        if (! $user->hasPermission(self::code($type, $action))) {
            throw new AuthorizationException('没有权限执行该操作');
        }
    }

    /**
     * 用户有查看权限的单据类型。
     *
     * @return list<DocumentType>
     */
    public static function viewableTypes(User $user): array
    {
        return array_values(array_filter(
            DocumentType::cases(),
            fn (DocumentType $type): bool => $user->hasPermission(self::code($type, 'view')),
        ));
    }
}
