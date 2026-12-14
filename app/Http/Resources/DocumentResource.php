<?php

namespace App\Http\Resources;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\DocumentLine;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Document
 */
class DocumentResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'doc_no' => $this->doc_no,
            'doc_type' => $this->doc_type->value,
            'doc_type_label' => $this->doc_type->label(),
            'biz_type' => $this->biz_type?->value,
            'biz_type_label' => $this->biz_type?->label(),
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'warehouse_id' => $this->warehouse_id,
            'target_warehouse_id' => $this->target_warehouse_id,
            'partner_id' => $this->partner_id,
            'source_document_id' => $this->source_document_id,
            'is_opening' => $this->is_opening,
            'is_blind' => $this->is_blind,
            'scope_type' => $this->scope_type?->value,
            'scope_type_label' => $this->scope_type?->label(),
            'scope_payload' => $this->scope_payload,
            'moved_from' => $this->moved_from?->toIso8601String(),
            'moved_to' => $this->moved_to?->toIso8601String(),
            'remark' => $this->remark,
            'approved_at' => $this->approved_at?->toIso8601String(),
            'voided_at' => $this->voided_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'warehouse' => $this->whenLoaded(
                'warehouse',
                fn (): array => WarehouseResource::make($this->warehouse)->resolve($request),
            ),
            'target_warehouse' => $this->whenLoaded(
                'targetWarehouse',
                fn (): ?array => $this->targetWarehouse === null ? null : WarehouseResource::make($this->targetWarehouse)->resolve($request),
            ),
            'partner' => $this->whenLoaded(
                'partner',
                fn (): ?array => $this->partner === null ? null : PartnerResource::make($this->partner)->resolve($request),
            ),
            'creator' => $this->whenLoaded(
                'creator',
                fn (): array => ['id' => $this->creator->id, 'name' => $this->creator->name],
            ),
            'approver' => $this->whenLoaded(
                'approver',
                fn (): ?array => $this->approver === null ? null : ['id' => $this->approver->id, 'name' => $this->approver->name],
            ),
            'voider' => $this->whenLoaded(
                'voider',
                fn (): ?array => $this->voider === null ? null : ['id' => $this->voider->id, 'name' => $this->voider->name],
            ),
            'source_document' => $this->whenLoaded(
                'sourceDocument',
                fn (): ?array => $this->sourceDocument === null ? null : [
                    'id' => $this->sourceDocument->id,
                    'doc_no' => $this->sourceDocument->doc_no,
                    'doc_type' => $this->sourceDocument->doc_type->value,
                ],
            ),
            'generated_documents' => $this->whenLoaded(
                'generatedDocuments',
                fn (): array => $this->generatedDocuments
                    ->map(fn (Document $child): array => [
                        'id' => $child->id,
                        'doc_no' => $child->doc_no,
                        'doc_type' => $child->doc_type->value,
                        'status' => $child->status->value,
                        'status_label' => $child->status->label(),
                        'warehouse_id' => $child->warehouse_id,
                    ])
                    ->all(),
            ),
            'recommendation_decisions' => $this->whenLoaded('recommendationDecisions', fn (): array => $this->recommendationDecisions
                ->map(fn ($decision): array => [
                    'id' => $decision->id,
                    'document_line_id' => $decision->document_line_id,
                    'type' => $decision->recommendation_type,
                    'strategy_version_id' => $decision->strategy_version_id,
                    'recommended' => $decision->recommended,
                    'selected' => $decision->selected,
                    'actor_id' => $decision->actor_id,
                    'override_reason' => $decision->override_reason,
                    'created_at' => $decision->created_at,
                ])->all()),
            'lines' => $this->whenLoaded(
                'lines',
                fn (): array => $this->lines
                    ->map(function (DocumentLine $line) use ($request): array {
                        $payload = DocumentLineResource::make($line)->resolve($request);

                        if ($this->hidesSnapshot()) {
                            $payload['snapshot_quantity'] = null;
                        }

                        return $payload;
                    })
                    ->all(),
            ),
        ];
    }

    /**
     * 盲盘单在审核前不返回快照数量，避免录入人员绕过页面从接口拿到系统数量。
     */
    private function hidesSnapshot(): bool
    {
        return $this->is_blind
            && $this->doc_type === DocumentType::Stocktake
            && $this->status !== DocumentStatus::Approved;
    }
}
