<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\CostItem;
use App\Costs\MonthKey;
use App\Utilities\UtilityKind;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use InvalidArgumentException;

final class UpdateUtilityReadingRequest extends FormRequest
{
    /**
     * The first day of the month of the `{month}` route parameter, which the route binding has already turned into it.
     *
     * @throws InvalidArgumentException when the parameter is neither a bound month nor a month key
     */
    public function month(): CarbonImmutable
    {
        $month = $this->route('month');

        return $month instanceof CarbonImmutable ? $month : MonthKey::parse(is_string($month) ? $month : '');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $kind = $this->utilityKind();
        $electricity = $kind === UtilityKind::Electricity;
        $metered = $kind === UtilityKind::Metered;

        return [
            /** The month's inputs, by the kind of the item: `spot_ore`, `variable_ore`, `markup_ore`, `kwh` and `grid_fee_minor` for `electricity`; `unit_price_minor` and `quantity` for `metered`. */
            'inputs' => ['required', 'array'],
            /** Electricity: the spot price in öre per kWh, a non-negative decimal string with up to 4 decimals. */
            'inputs.spot_ore' => [Rule::requiredIf($electricity), Rule::prohibitedIf(! $electricity), 'string', 'regex:/^\d{1,6}(\.\d{1,4})?$/D'],
            /** Electricity: the variable price in öre per kWh, a non-negative decimal string with up to 4 decimals. */
            'inputs.variable_ore' => [Rule::requiredIf($electricity), Rule::prohibitedIf(! $electricity), 'string', 'regex:/^\d{1,6}(\.\d{1,4})?$/D'],
            /** Electricity: the supplier's markup in öre per kWh, a non-negative decimal string with up to 4 decimals. */
            'inputs.markup_ore' => [Rule::requiredIf($electricity), Rule::prohibitedIf(! $electricity), 'string', 'regex:/^\d{1,6}(\.\d{1,4})?$/D'],
            /** Electricity: the kWh used in the month, a non-negative decimal string with up to 9 digits and 3 decimals. */
            'inputs.kwh' => [Rule::requiredIf($electricity), Rule::prohibitedIf(! $electricity), 'string', 'regex:/^\d{1,9}(\.\d{1,3})?$/D'],
            /** Electricity: the month's grid fee in minor units, in the currency of the item. */
            'inputs.grid_fee_minor' => [Rule::requiredIf($electricity), Rule::prohibitedIf(! $electricity), 'integer', 'min:0', 'max:1000000000000'],
            /** Metered supply: the price of one unit in minor units, in the currency of the item. */
            'inputs.unit_price_minor' => [Rule::requiredIf($metered), Rule::prohibitedIf(! $metered), 'integer', 'min:0', 'max:1000000000'],
            /** Metered supply: the quantity used in the month in the unit of the item, a non-negative decimal string with up to 9 digits and 3 decimals. */
            'inputs.quantity' => [Rule::requiredIf($metered), Rule::prohibitedIf(! $metered), 'string', 'regex:/^\d{1,9}(\.\d{1,3})?$/D'],
        ];
    }

    /**
     * A reading belongs to a utility item, and to a use in a month that has begun: with a utility that is paid the month
     * after, this month's use can be read already, and counts next month.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $item = $this->route('item');

                if ($item instanceof CostItem && $item->utility_kind === null) {
                    $validator->errors()->add('inputs', __('This cost is not a utility, so it takes no readings.'));
                }

                $month = $this->month();
                $used = ($item instanceof CostItem ? $item->usedMonth($month) : null) ?? $month;

                if ($used->toDateString() > now()->startOfMonth()->toDateString()) {
                    $validator->errors()->add('month', $used->equalTo($month)
                        ? __('A reading cannot be for a month that has not begun.')
                        : __('What is paid in :month was used in :used, which has not begun.', ['month' => MonthKey::format($month), 'used' => MonthKey::format($used)]));
                }
            },
        ];
    }

    /**
     * What the item of the route is, null when it is no utility. What `inputs` needs depends on it, so all of it is typed as
     * optional, which is right: here and not in `rules()`, Typefinder does not warn of it.
     */
    private function utilityKind(): ?UtilityKind
    {
        $item = $this->route('item');

        return $item instanceof CostItem ? $item->utility_kind : null;
    }
}
