<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\CostGroup;
use App\Costs\SplitRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateCostGroupRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $group = $this->route('group');

        return [
            /** The new name of the group, unique in the household. */
            'name' => [
                'sometimes',
                'required',
                'string',
                'max:255',
                Rule::unique('cost_groups', 'name')
                    ->where('household_id', $this->user()?->household_id)
                    ->ignore($group instanceof CostGroup ? $group->id : null),
            ],
            /** How the costs of new rules in this group are split by default: `income_share` or `equal`. It does not change an existing rule. */
            'default_split_rule' => ['sometimes', 'required', Rule::enum(SplitRule::class)],
            /** Where the group comes in the list, lowest first. */
            'sort_order' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000000'],
        ];
    }
}
