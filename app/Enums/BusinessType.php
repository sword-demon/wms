<?php

namespace App\Enums;

enum BusinessType: string
{
    case PurchaseInbound = 'purchase_inbound';
    case ProductionInbound = 'production_inbound';
    case ReturnInbound = 'return_inbound';
    case TransferInbound = 'transfer_inbound';
    case OtherInbound = 'other_inbound';
    case SalesOutbound = 'sales_outbound';
    case ProductionIssue = 'production_issue';
    case TransferOutbound = 'transfer_outbound';
    case ReturnOutbound = 'return_outbound';
    case ScrapOutbound = 'scrap_outbound';
    case OtherOutbound = 'other_outbound';

    public function label(): string
    {
        return match ($this) {
            self::PurchaseInbound => '采购入库',
            self::ProductionInbound => '生产入库',
            self::ReturnInbound => '退货入库',
            self::TransferInbound => '调拨入库',
            self::OtherInbound => '其他入库',
            self::SalesOutbound => '销售出库',
            self::ProductionIssue => '生产领料',
            self::TransferOutbound => '调拨出库',
            self::ReturnOutbound => '退货出库',
            self::ScrapOutbound => '报损出库',
            self::OtherOutbound => '其他出库',
        };
    }

    public function documentType(): DocumentType
    {
        return match ($this) {
            self::PurchaseInbound,
            self::ProductionInbound,
            self::ReturnInbound,
            self::TransferInbound,
            self::OtherInbound => DocumentType::Inbound,
            self::SalesOutbound,
            self::ProductionIssue,
            self::TransferOutbound,
            self::ReturnOutbound,
            self::ScrapOutbound,
            self::OtherOutbound => DocumentType::Outbound,
        };
    }

    /**
     * @return list<self>
     */
    public static function forDocumentType(DocumentType $type): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $case): bool => $case->documentType() === $type,
        ));
    }
}
