<?php

namespace App\Services;

use App\Enums\BusinessType;
use App\Enums\DocumentType;
use App\Exceptions\BusinessRuleException;
use App\Models\Document;
use App\Models\Item;
use App\Models\Location;
use App\Models\User;
use App\Models\Warehouse;
use App\Support\Quantity;
use App\Support\WarehouseAccess;
use Illuminate\Support\Facades\DB;

/**
 * 期初库存导入：生成标记为期初的"其他入库单"，并走与其他入库单完全相同的审核与库存流水规则。
 */
class OpeningStockService
{
    public function __construct(private readonly DocumentService $documents) {}

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return list<Document>
     */
    public function import(User $actor, array $rows): array
    {
        $errors = [];
        $grouped = [];

        foreach ($rows as $index => $row) {
            $warehouse = Warehouse::query()->where('code', trim((string) ($row['warehouse_code'] ?? '')))->first();

            if ($warehouse === null) {
                $errors['rows'][$index]['warehouse_code'][] = '仓库不存在';

                continue;
            }

            if (! $warehouse->is_active) {
                $errors['rows'][$index]['warehouse_code'][] = '仓库已停用';

                continue;
            }

            if (! $actor->canAccessWarehouse($warehouse->id)) {
                $errors['rows'][$index]['warehouse_code'][] = '没有该仓库的操作权限';

                continue;
            }

            $location = Location::query()
                ->where('warehouse_id', $warehouse->id)
                ->where('code', trim((string) ($row['location_code'] ?? '')))
                ->first();

            if ($location === null) {
                $errors['rows'][$index]['location_code'][] = '库位不存在或不属于该仓库';

                continue;
            }

            $item = Item::query()->where('sku', trim((string) ($row['item_sku'] ?? '')))->first();

            if ($item === null) {
                $errors['rows'][$index]['item_sku'][] = '商品不存在';

                continue;
            }

            if (! $item->is_active) {
                $errors['rows'][$index]['item_sku'][] = '商品已停用';

                continue;
            }

            $quantity = Quantity::normalize($row['quantity'] ?? '0');

            if (! Quantity::isPositive($quantity)) {
                $errors['rows'][$index]['quantity'][] = '数量必须大于 0';

                continue;
            }

            if (trim((string) ($row['lot_no'] ?? '')) === '') {
                $errors['rows'][$index]['lot_no'][] = '必须填写批号';

                continue;
            }

            if ($item->is_expiry_managed && empty($row['expiry_date'])) {
                $errors['rows'][$index]['expiry_date'][] = '该商品启用效期管理，必须填写有效期';

                continue;
            }

            $grouped[$warehouse->id][] = [
                'item_id' => $item->id,
                'lot_no' => trim((string) $row['lot_no']),
                'production_date' => $row['production_date'] ?? null,
                'expiry_date' => $row['expiry_date'] ?? null,
                'location_id' => $location->id,
                'quantity' => $quantity,
            ];
        }

        if ($errors !== []) {
            throw new BusinessRuleException('期初库存数据有误，未导入任何数据', $errors);
        }

        return DB::transaction(function () use ($actor, $grouped): array {
            $documents = [];

            foreach ($grouped as $warehouseId => $lines) {
                WarehouseAccess::assert($actor, $warehouseId);

                $document = $this->documents->create($actor, [
                    'doc_type' => DocumentType::Inbound->value,
                    'biz_type' => BusinessType::OtherInbound->value,
                    'warehouse_id' => $warehouseId,
                    'is_opening' => true,
                    'remark' => '期初库存导入',
                    'lines' => $lines,
                ]);

                $documents[] = $this->documents->approve($actor, $document);
            }

            return $documents;
        });
    }
}
