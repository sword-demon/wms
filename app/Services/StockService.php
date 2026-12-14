<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Exceptions\InsufficientStockException;
use App\Models\DocumentLine;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\StockTransaction;
use App\Support\Quantity;
use Illuminate\Support\Facades\DB;

/**
 * 库存变动的唯一入口。
 *
 * 所有余额变动（入库、出库、移库、盘点生成的单据、作废冲回）都必须经过这里：
 * 事务 + 行锁 + 改余额 + 写流水。其它地方禁止直接修改 stock_balances。
 */
class StockService
{
    /**
     * 变更某个"仓库 + 库位 + 商品 + 批次"四元组上的余额，并追加一条流水。
     *
     * @param  string  $quantityChange  带符号的数量，正数增加、负数扣减
     *
     * @throws InsufficientStockException 扣减后余额为负时抛出，整单回滚
     */
    public function change(
        int $warehouseId,
        int $locationId,
        int $itemId,
        int $lotId,
        string $quantityChange,
        ?int $documentId = null,
        ?int $documentLineId = null,
        ?int $operatorId = null,
    ): StockTransaction {
        $change = Quantity::normalize($quantityChange);

        if (! Quantity::isPositive($change) && ! Quantity::isNegative($change)) {
            throw new InsufficientStockException('库存变动数量不能为 0');
        }

        return DB::transaction(function () use (
            $warehouseId,
            $locationId,
            $itemId,
            $lotId,
            $change,
            $documentId,
            $documentLineId,
            $operatorId,
        ): StockTransaction {
            $balance = $this->lockBalance($warehouseId, $locationId, $itemId, $lotId);

            if ($balance === null) {
                if (Quantity::isNegative($change)) {
                    throw new InsufficientStockException($this->insufficientMessage($warehouseId, $locationId, $itemId, $lotId, $change, '0'));
                }

                // 首次出现该四元组：insertOrIgnore 吸收并发插入冲突，再取一次行锁。
                DB::table('stock_balances')->insertOrIgnore([
                    'warehouse_id' => $warehouseId,
                    'location_id' => $locationId,
                    'item_id' => $itemId,
                    'lot_id' => $lotId,
                    'quantity' => '0.000',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $balance = $this->lockBalance($warehouseId, $locationId, $itemId, $lotId);

                if ($balance === null) {
                    throw new InsufficientStockException('库存余额写入失败，请重试');
                }
            }

            $before = Quantity::normalize((string) $balance->quantity);
            $after = Quantity::add($before, $change);

            if (Quantity::isNegative($after)) {
                throw new InsufficientStockException(
                    $this->insufficientMessage($warehouseId, $locationId, $itemId, $lotId, $change, $before),
                );
            }

            if (Quantity::isNegative($change)) {
                $documentLine = $documentLineId === null ? null : DocumentLine::query()->find($documentLineId);
                $reserved = StockReservation::query()
                    ->where('warehouse_id', $warehouseId)
                    ->where('location_id', $locationId)
                    ->where('item_id', $itemId)
                    ->where('lot_id', $lotId)
                    ->where('status', 'active')
                    ->where('expires_at', '>', now())
                    ->lockForUpdate()
                    ->get(['document_line_id', 'quantity'])
                    ->sum('quantity');
                if ($documentLine !== null) {
                    $ownReservation = StockReservation::query()
                        ->whereIn('document_line_id', DocumentLine::query()
                            ->select('id')
                            ->where('document_id', $documentLine->document_id))
                        ->where('warehouse_id', $warehouseId)
                        ->where('location_id', $locationId)
                        ->where('item_id', $itemId)
                        ->where('lot_id', $lotId)
                        ->where('status', 'active')
                        ->where('expires_at', '>', now())
                        ->get(['quantity'])
                        ->sum('quantity');
                    $reserved = Quantity::sub((string) $reserved, (string) $ownReservation);
                }
                $availableAfterChange = Quantity::sub($after, (string) $reserved);

                if (Quantity::isNegative($availableAfterChange)) {
                    throw new BusinessRuleException('库存变更失败：该库存已有其他作业预占');
                }
            }

            $balance->update(['quantity' => $after]);

            return StockTransaction::query()->create([
                'warehouse_id' => $warehouseId,
                'location_id' => $locationId,
                'item_id' => $itemId,
                'lot_id' => $lotId,
                'quantity_before' => $before,
                'quantity_change' => $change,
                'quantity_after' => $after,
                'document_id' => $documentId,
                'document_line_id' => $documentLineId,
                'operator_id' => $operatorId,
                'created_at' => now(),
            ]);
        });
    }

    /**
     * 读取当前余额（只读查询，不加锁）。
     */
    public function balanceOf(int $warehouseId, int $locationId, int $itemId, int $lotId): string
    {
        $quantity = StockBalance::query()
            ->where('warehouse_id', $warehouseId)
            ->where('location_id', $locationId)
            ->where('item_id', $itemId)
            ->where('lot_id', $lotId)
            ->value('quantity');

        return Quantity::normalize((string) ($quantity ?? '0'));
    }

    private function lockBalance(int $warehouseId, int $locationId, int $itemId, int $lotId): ?StockBalance
    {
        return StockBalance::query()
            ->where('warehouse_id', $warehouseId)
            ->where('location_id', $locationId)
            ->where('item_id', $itemId)
            ->where('lot_id', $lotId)
            ->lockForUpdate()
            ->first();
    }

    private function insufficientMessage(
        int $warehouseId,
        int $locationId,
        int $itemId,
        int $lotId,
        string $change,
        string $before,
    ): string {
        $item = DB::table('items')->where('id', $itemId)->value('sku');
        $location = DB::table('locations')->where('id', $locationId)->value('code');
        $lot = DB::table('lots')->where('id', $lotId)->value('lot_no');
        $warehouse = DB::table('warehouses')->where('id', $warehouseId)->value('code');

        return sprintf(
            '库存不足：仓库 %s 库位 %s 商品 %s 批次 %s 当前 %s，需要 %s',
            $warehouse ?? $warehouseId,
            $location ?? $locationId,
            $item ?? $itemId,
            $lot ?? $lotId,
            $before,
            Quantity::normalize($change),
        );
    }
}
