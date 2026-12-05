<?php

namespace App\Http\Resources;

use App\Models\StockTransaction;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin StockTransaction
 */
class StockTransactionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'warehouse_id' => $this->warehouse_id,
            'location_id' => $this->location_id,
            'item_id' => $this->item_id,
            'lot_id' => $this->lot_id,
            'quantity_before' => $this->quantity_before,
            'quantity_change' => $this->quantity_change,
            'quantity_after' => $this->quantity_after,
            'document_id' => $this->document_id,
            'document_line_id' => $this->document_line_id,
            'operator_id' => $this->operator_id,
            'created_at' => $this->created_at->toIso8601String(),
            'warehouse' => $this->whenLoaded(
                'warehouse',
                fn (): array => WarehouseResource::make($this->warehouse)->resolve($request),
            ),
            'location' => $this->whenLoaded(
                'location',
                fn (): array => LocationResource::make($this->location)->resolve($request),
            ),
            'item' => $this->whenLoaded(
                'item',
                fn (): array => ItemResource::make($this->item)->resolve($request),
            ),
            'lot' => $this->whenLoaded(
                'lot',
                fn (): array => [
                    'id' => $this->lot->id,
                    'lot_no' => $this->lot->lot_no,
                    'expiry_date' => $this->lot->expiry_date?->toDateString(),
                ],
            ),
            'document' => $this->whenLoaded(
                'document',
                fn (): ?array => $this->document === null ? null : [
                    'id' => $this->document->id,
                    'doc_no' => $this->document->doc_no,
                    'doc_type' => $this->document->doc_type->value,
                    'biz_type' => $this->document->biz_type?->value,
                ],
            ),
            'operator' => $this->whenLoaded(
                'operator',
                fn (): ?array => $this->operator === null ? null : ['id' => $this->operator->id, 'name' => $this->operator->name],
            ),
        ];
    }
}
