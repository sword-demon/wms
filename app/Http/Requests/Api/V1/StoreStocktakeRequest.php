<?php

namespace App\Http\Requests\Api\V1;

use App\Enums\StocktakeScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStocktakeRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'warehouse_id' => ['required', 'integer', Rule::exists('warehouses', 'id')],
            'scope_type' => ['required', Rule::in(array_map(
                static fn (StocktakeScope $scope): string => $scope->value,
                StocktakeScope::cases(),
            ))],
            'zone_ids' => ['required_if:scope_type,zone', 'array', 'min:1'],
            'zone_ids.*' => ['integer'],
            'location_ids' => ['required_if:scope_type,location', 'array', 'min:1'],
            'location_ids.*' => ['integer'],
            'item_ids' => ['required_if:scope_type,item', 'array', 'min:1'],
            'item_ids.*' => ['integer'],
            'moved_from' => ['required_if:scope_type,moved', 'date'],
            'moved_to' => ['required_if:scope_type,moved', 'date'],
            'is_blind' => ['nullable', 'boolean'],
            'remark' => ['nullable', 'string', 'max:500'],
        ];
    }
}
