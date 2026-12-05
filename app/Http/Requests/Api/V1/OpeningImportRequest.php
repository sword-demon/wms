<?php

namespace App\Http\Requests\Api\V1;

use App\Support\SystemParams;
use Illuminate\Foundation\Http\FormRequest;

class OpeningImportRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'rows' => ['required', 'array', 'min:1', 'max:'.SystemParams::get(SystemParams::IMPORT_MAX_ROWS)],
            'rows.*.warehouse_code' => ['required', 'string', 'max:50'],
            'rows.*.location_code' => ['required', 'string', 'max:50'],
            'rows.*.item_sku' => ['required', 'string', 'max:50'],
            'rows.*.lot_no' => ['required', 'string', 'max:50'],
            'rows.*.production_date' => ['nullable', 'date'],
            'rows.*.expiry_date' => ['nullable', 'date'],
            'rows.*.quantity' => ['required', 'numeric', 'gt:0'],
        ];
    }
}
