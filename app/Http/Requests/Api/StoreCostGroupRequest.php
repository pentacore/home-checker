<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\SplitRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreCostGroupRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The name of the group, unique in the household. */
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('cost_groups', 'name')->where('household_id', $this->user()?->household_id),
            ],
            /** How the costs in this group are split by default: `income_share` by the members' incomes, `equal` half each. */
            'default_split_rule' => ['required', Rule::enum(SplitRule::class)],
            /** Where the group comes in the list, lowest first; it goes last when left out. */
            'sort_order' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000000'],
        ];
    }
}
