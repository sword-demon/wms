<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTransferRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'target_warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id'), 'different:warehouse_id'],
            'remark' => ['nullable', 'string', 'max:500'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.item_id' => ['required', 'integer', Rule::exists('items', 'id')],
            'lines.*.lot_id' => ['required', 'integer', Rule::exists('lots', 'id')],
            'lines.*.location_id' => ['required', 'integer', Rule::exists('locations', 'id')],
            'lines.*.to_location_id' => ['required', 'integer', Rule::exists('locations', 'id')],
            'lines.*.quantity' => ['required', 'numeric', 'gt:0'],
            'lines.*.remark' => ['nullable', 'string', 'max:255'],
        ];
    }
}
