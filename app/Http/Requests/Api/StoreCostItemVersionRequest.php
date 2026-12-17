<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\CostItem;
use App\Costs\SplitRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreCostItemVersionRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $item = $this->route('item');
        $isUtility = fn (): bool => $item instanceof CostItem && $item->utility_kind !== null;

        return [
            /** The cost in minor units (öre, cent), in the currency of the item. Required for a fixed cost; a utility item takes none, its amount comes from readings. */
            'amount_minor' => [
                Rule::requiredIf(fn (): bool => ! $isUtility()),
                Rule::prohibitedIf($isUtility),
                'nullable',
                'integer',
                'min:0',
                'max:'.PHP_INT_MAX,
            ],
            /** How the cost is split from `valid_from` on: `income_share` by the members' incomes, `equal` half each. */
            'split_rule' => ['required', Rule::enum(SplitRule::class)],
            /** The first day of the month the version starts in, `Y-m-d`; an item has one version per month. */
            'valid_from' => [
                'required',
                'string',
                'date_format:Y-m-d',
                'regex:/^[1-9]\d{3}-\d{2}-01$/D',
                Rule::unique('cost_item_versions', 'valid_from')->where('cost_item_id', $item instanceof CostItem ? $item->id : null),
            ],
        ];
    }
}
