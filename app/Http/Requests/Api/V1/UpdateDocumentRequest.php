<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateDocumentRequest extends FormRequest
{
    /** @return array<int, \Closure(Validator): void> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach ($this->input('lines', []) as $index => $line) {
                $decision = $line['recommendation_decision'] ?? null;
                if (! is_array($decision) || ! isset($decision['recommended'], $decision['selected'])) {
                    continue;
                }

                $recommendation = $decision['recommended'];
                $selection = $decision['selected'];
                $sameSelection = ($recommendation['lot_id'] ?? null) === ($selection['lot_id'] ?? null)
                    && ($recommendation['location_id'] ?? null) === ($selection['location_id'] ?? null)
                    && (string) ($recommendation['quantity'] ?? '') === (string) ($selection['quantity'] ?? '');

                if (! $sameSelection && trim((string) ($decision['override_reason'] ?? '')) === '') {
                    $validator->errors()->add("lines.{$index}.recommendation_decision.override_reason", '覆盖推荐结果时必须填写原因');
                }
            }
        }];
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'biz_type' => ['nullable', 'string', 'max:30'],
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'target_warehouse_id' => ['nullable', 'integer', Rule::exists('warehouses', 'id')],
            'partner_id' => ['nullable', 'integer', Rule::exists('partners', 'id')],
            'remark' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.item_id' => ['required', 'integer', Rule::exists('items', 'id')],
            'lines.*.lot_id' => ['nullable', 'integer', Rule::exists('lots', 'id')],
            'lines.*.lot_no' => ['nullable', 'string', 'max:50'],
            'lines.*.production_date' => ['nullable', 'date'],
            'lines.*.expiry_date' => ['nullable', 'date'],
            'lines.*.location_id' => ['required', 'integer', Rule::exists('locations', 'id')],
            'lines.*.to_location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.remark' => ['nullable', 'string', 'max:255'],
            'lines.*.recommendation_decision' => ['sometimes', 'array'],
            'lines.*.recommendation_decision.type' => ['required_with:lines.*.recommendation_decision', 'in:location,lot'],
            'lines.*.recommendation_decision.recommended' => ['required_with:lines.*.recommendation_decision', 'array'],
            'lines.*.recommendation_decision.selected' => ['required_with:lines.*.recommendation_decision', 'array'],
            'lines.*.recommendation_decision.override_reason' => ['nullable', 'string', 'max:500'],
            'lines.*.recommendation_decision.strategy_version_id' => ['nullable', 'integer', Rule::exists('custom_strategy_versions', 'id')],
        ];
    }
}
