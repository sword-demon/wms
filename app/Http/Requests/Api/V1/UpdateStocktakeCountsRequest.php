<?php

namespace App\Http\Requests\Api\V1;

use Illuminate\Foundation\Http\FormRequest;

class UpdateStocktakeCountsRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'counts' => ['required', 'array', 'min:1', 'max:5000'],
            'counts.*.line_id' => ['required', 'integer'],
            'counts.*.counted_quantity' => ['required', 'numeric', 'min:0'],
        ];
    }
}
