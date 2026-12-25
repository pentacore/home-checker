<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\CostItem;
use App\Http\Rules\MortgageRules;
use App\Http\Rules\OnlyForUtility;
use App\Http\Rules\UsableCategory;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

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
            /** What the cost goes to, in every month, earlier ones too: a category of this household that is not removed, or the one the cost has already. Null takes it away. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), $this->currentCategoryId())],
            /** Whether the utility is paid the month after it is used: what counts in December was used in November. It changes which month the use is shown in, never an amount. Refused as true for a cost that is not a utility. */
            'paid_month_after' => ['sometimes', 'required', 'boolean', new OnlyForUtility($item instanceof CostItem && $item->utility_kind !== null)],
            /** The first day of the last month the cost makes a line in, `Y-m-d`; null takes the end away. */
            'last_month' => ['sometimes', 'nullable', 'string', 'date_format:Y-m-d', 'regex:/^[1-9]\d{3}-\d{2}-01$/D'],
            /** The id of the household's mortgage, which makes this cost the Loan line: its planned amount follows the mortgage's payment for every month the mortgage has data for. Null unlinks it, and its own versions plan the amounts again. The cost must not be a utility and must be in the household's base currency; a mortgage has one Loan line. */
            'mortgage_id' => [
                'sometimes',
                'nullable',
                'integer',
                MortgageRules::wholeNumber(),
                Rule::exists('mortgages', 'id')->where('household_id', $householdId),
                Rule::unique('cost_items', 'mortgage_id')->ignore($item instanceof CostItem ? $item->id : null),
            ],
        ];
    }

    /**
     * Only a cost in the base currency that is not a utility can be the Loan line: the mortgage's payment is a plain amount
     * in the base currency.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $item = $this->route('item');

                if (! $item instanceof CostItem || $this->input('mortgage_id') === null || $validator->errors()->has('mortgage_id')) {
                    return;
                }

                if ($item->utility_kind !== null) {
                    $validator->errors()->add('mortgage_id', __('A utility cannot be the loan line: its amount follows readings.'));
                } elseif ($item->currency !== $this->user()?->householdOrFail()->base_currency) {
                    $validator->errors()->add('mortgage_id', __('Only a cost in :currency can be the loan line.', ['currency' => (string) $this->user()?->householdOrFail()->base_currency]));
                }
            },
        ];
    }

    /**
     * The category the cost has now. Not in `rules()`, where Typefinder warns of the branch
     * (https://github.com/pentacore/Laravel-Typefinder/issues/426).
     */
    private function currentCategoryId(): ?int
    {
        $item = $this->route('item');

        return $item instanceof CostItem ? $item->category_id : null;
    }
}
