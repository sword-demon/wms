<?php

namespace App\Enums;

enum PartnerType: string
{
    case Supplier = 'supplier';
    case Customer = 'customer';
    case Department = 'department';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Supplier => '供应商',
            self::Customer => '客户',
            self::Department => '部门',
            self::Other => '其他',
        };
    }
}
