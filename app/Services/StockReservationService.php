<?php

namespace App\Services;

use App\Exceptions\BusinessRuleException;
use App\Models\DocumentLine;
use App\Models\StockBalance;
use App\Models\StockReservation;
use App\Models\User;
use App\Support\Quantity;
use App\Support\SystemParams;
use App\Support\WarehouseAccess;
use Illuminate\Support\Facades\DB;

class StockReservationService
{
    public function create(User $actor, int $documentLineId, string $quantity, string $idempotencyKey): StockReservation
    {
        $normalizedQuantity = Quantity::normalize($quantity);

        if (! Quantity::isPositive($normalizedQuantity)) {
            throw new BusinessRuleException('预占数量必须大于 0');
        }

        return DB::transaction(function () use ($actor, $documentLineId, $normalizedQuantity, $idempotencyKey): StockReservation {
            $line = DocumentLine::query()->with('document')->whereKey($documentLineId)->lockForUpdate()->firstOrFail();
            $document = $line->document;

            if ($document->doc_type->value !== 'outbound' || $document->status->value !== 'draft') {
                throw new BusinessRuleException('只能为草稿出库单明细创建预占');
            }

            WarehouseAccess::assert($actor, $document->warehouse_id);

            $existing = StockReservation::query()->where('idempotency_key', $idempotencyKey)->first();

            if ($existing !== null) {
                if ($existing->created_by !== $actor->getKey()
                    || $existing->document_line_id !== $documentLineId
                    || Quantity::compare((string) $existing->quantity, $normalizedQuantity) !== 0) {
                    throw new BusinessRuleException('幂等键已用于不同的预占请求');
                }

                return $existing;
            }

            $existingActive = StockReservation::query()
                ->where('document_line_id', $documentLineId)
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->first();

            if ($existingActive !== null) {
                if (Quantity::compare((string) $existingActive->quantity, $normalizedQuantity) === 0) {
                    return $existingActive;
                }

                throw new BusinessRuleException('该出库单明细已有不同数量的有效预占');
            }

            if ($line->quantity === null || Quantity::compare($normalizedQuantity, (string) $line->quantity) > 0) {
                throw new BusinessRuleException('预占数量不能超过出库单明细数量');
            }

            $reservedForLine = StockReservation::query()
                ->where('document_line_id', $line->getKey())
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->get(['quantity'])
                ->sum('quantity');

            if (Quantity::compare(Quantity::add((string) $reservedForLine, $normalizedQuantity), (string) $line->quantity) > 0) {
                throw new BusinessRuleException('预占总量不能超过出库单明细数量');
            }

            $balance = StockBalance::query()
                ->where('warehouse_id', $document->warehouse_id)
                ->where('location_id', $line->location_id)
                ->where('item_id', $line->item_id)
                ->where('lot_id', $line->lot_id)
                ->lockForUpdate()
                ->first();

            $quantityOnHand = $balance === null ? '0.000' : (string) $balance->quantity;
            $activeReservations = StockReservation::query()
                ->where('warehouse_id', $document->warehouse_id)
                ->where('location_id', $line->location_id)
                ->where('item_id', $line->item_id)
                ->where('lot_id', $line->lot_id)
                ->where('status', 'active')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->get(['quantity'])
                ->sum('quantity');
            $available = Quantity::sub($quantityOnHand, (string) $activeReservations);

            if (Quantity::compare($available, $normalizedQuantity) < 0) {
                throw new BusinessRuleException('可分配库存不足');
            }

            return StockReservation::query()->create([
                'document_id' => $document->getKey(),
                'document_line_id' => $line->getKey(),
                'warehouse_id' => $document->warehouse_id,
                'location_id' => $line->location_id,
                'item_id' => $line->item_id,
                'lot_id' => $line->lot_id,
                'quantity' => $normalizedQuantity,
                'idempotency_key' => $idempotencyKey,
                'status' => 'active',
                'created_by' => $actor->getKey(),
                'expires_at' => now()->addMinutes((int) SystemParams::get(SystemParams::RESERVATION_EXPIRY_MINUTES)),
            ]);
        }, attempts: 3);
    }

    public function resolveForDocument(int $documentId, string $status): void
    {
        if (! in_array($status, ['consumed', 'released'], true)) {
            throw new BusinessRuleException('预占终态无效');
        }

        StockReservation::query()
            ->where('document_id', $documentId)
            ->where('status', 'active')
            ->update(['status' => $status, 'resolved_at' => now(), 'updated_at' => now()]);
    }

    public function expire(): int
    {
        return StockReservation::query()
            ->where('status', 'active')
            ->where('expires_at', '<=', now())
            ->update(['status' => 'expired', 'resolved_at' => now(), 'updated_at' => now()]);
    }
}
