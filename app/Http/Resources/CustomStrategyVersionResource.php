<?php

namespace App\Http\Resources;

use App\Enums\StrategyVersionStatus;
use App\Models\CustomStrategyVersion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin CustomStrategyVersion
 */
class CustomStrategyVersionResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'strategy_type' => $this->strategy_type->value,
            'strategy_label' => $this->strategy_type->label(),
            'version' => $this->version,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'is_active' => $this->status === StrategyVersionStatus::Published,
            'rules' => $this->rules,
            'note' => $this->note,
            'created_by' => $this->created_by,
            'updated_by' => $this->updated_by,
            'published_by' => $this->published_by,
            'published_at' => $this->published_at?->toIso8601String(),
            'disabled_by' => $this->disabled_by,
            'disabled_at' => $this->disabled_at?->toIso8601String(),
            'previous_version_id' => $this->previous_version_id,
            'rollback_of_id' => $this->rollback_of_id,
            'diff' => $this->diff,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'creator' => $this->whenLoaded('creator', fn (): array => [
                'id' => $this->creator->id,
                'name' => $this->creator->name,
            ]),
            'publisher' => $this->whenLoaded('publisher', fn (): ?array => $this->publisher === null ? null : [
                'id' => $this->publisher->id,
                'name' => $this->publisher->name,
            ]),
            'disabler' => $this->whenLoaded('disabler', fn (): ?array => $this->disabler === null ? null : [
                'id' => $this->disabler->id,
                'name' => $this->disabler->name,
            ]),
        ];
    }
}
