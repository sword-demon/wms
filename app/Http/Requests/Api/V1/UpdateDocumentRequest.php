<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateDocumentRequest extends FormRequest
{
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
        ];
    }
}
