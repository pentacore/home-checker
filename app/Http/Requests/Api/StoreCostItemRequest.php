<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\SplitRule;
use App\Http\Rules\KnownCurrency;
use App\Http\Rules\OnlyForUtility;
use App\Http\Rules\UsableCategory;
use App\Utilities\UtilityKind;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreCostItemRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $householdId = $this->user()?->household_id;
        $isUtility = fn (): bool => $this->filled('utility_kind');

        return [
            /** The name of the cost, unique in the household. */
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('cost_items', 'name')->where('household_id', $householdId),
            ],
            /** The group the cost is listed under; it must be a group of this household. */
            'cost_group_id' => [
                'required',
                'integer',
                Rule::exists('cost_groups', 'id')->where('household_id', $householdId),
            ],
            /** What the cost goes to, a category of this household that is not removed; none when left out. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), null)],
            /** The ISO 4217 currency code in capitals the cost is paid in. It cannot be changed afterwards. */
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D', new KnownCurrency],
            /** Makes the cost a utility whose amount follows readings: `electricity`, or `metered` for a supply measured in a unit. It cannot be changed afterwards. */
            'utility_kind' => ['sometimes', 'nullable', Rule::enum(UtilityKind::class)],
            /** The unit of a `metered` utility, for example `m³`; required for it, and not allowed for any other cost. */
            'utility_unit' => [
                Rule::requiredIf(fn (): bool => $this->input('utility_kind') === UtilityKind::Metered->value),
                'prohibited_unless:utility_kind,'.UtilityKind::Metered->value,
                'nullable',
                'string',
                'max:32',
            ],
            /** Whether the utility is paid the month after it is used: what counts in December was used in November. It changes which month the use is shown in, never an amount, and can be changed at any time. Default false; refused as true for a cost that is not a utility. */
            'paid_month_after' => ['sometimes', 'required', 'boolean', new OnlyForUtility($isUtility())],
            /** The cost of the first version in minor units (öre, cent), in the currency of the item. Required for a fixed cost; a utility takes none, its amount comes from readings. */
            'amount_minor' => [
                Rule::requiredIf(fn (): bool => ! $isUtility()),
                Rule::prohibitedIf($isUtility),
                'nullable',
                'integer',
                'min:0',
                'max:'.PHP_INT_MAX,
            ],
            /** How the first version splits the cost: `income_share` or `equal`. It is the group's default split rule when left out. */
            'split_rule' => ['sometimes', 'required', Rule::enum(SplitRule::class)],
            /** The first day of the month the first version starts in, `Y-m-d`. */
            'valid_from' => ['required', 'string', 'date_format:Y-m-d', 'regex:/^[1-9]\d{3}-\d{2}-01$/D'],
        ];
    }
}
