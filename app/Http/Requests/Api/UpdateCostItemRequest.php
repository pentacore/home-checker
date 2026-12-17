<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\CostItem;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateCostItemRequest extends FormRequest
{
    /**
     * Only these fields change; the currency and the utility kind of a cost are fixed when it is made, and anything
     * else sent is left out.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $householdId = $this->user()?->household_id;
        $item = $this->route('item');

        return [
            /** The new name of the cost, unique in the household. */
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('cost_items', 'name')
                    ->where('household_id', $householdId)
                    ->ignore($item instanceof CostItem ? $item->id : null),
            ],
            /** The group the cost is listed under; it must be a group of this household. */
            'cost_group_id' => [
                'sometimes',
                'required',
                'integer',
                Rule::exists('cost_groups', 'id')->where('household_id', $householdId),
            ],
            /** The first day of the last month the cost makes a line in, `Y-m-d`; null takes the end away. */
            'last_month' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d', 'regex:/^[1-9]\d{3}-\d{2}-01$/D'],
        ];
    }
}
