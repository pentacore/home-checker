<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\MortgageRules;
use App\Mortgage\MortgageLimits;
use App\Mortgage\RateType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreMortgagePartRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $mortgage = $this->user()?->household?->mortgage;

        return [
            /** The name of the loan part, unique in the mortgage. */
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('mortgage_parts', 'name')->where('mortgage_id', $mortgage?->id),
            ],
            /** The first day of the month the part opens in, `Y-m-d`: the balance below is the balance at the start of that month. */
            'opening_month' => ['required', ...MortgageRules::firstOfMonth()],
            /** The balance at the start of the opening month, in minor units (öre) of the household's base currency; 0 up to 1 000 000 000 000. */
            'opening_balance_minor' => ['required', ...MortgageRules::minor()],
            /** `fixed` for a rate bound until a date, `variable` for one the bank can change. */
            'rate_type' => ['required', Rule::enum(RateType::class)],
            /** The last day the rate is bound, `Y-m-d`, not before the opening month. Only for a `fixed` part; null or left out otherwise. */
            'rate_binding_ends_on' => [
                'sometimes',
                'nullable',
                'prohibited_unless:rate_type,'.RateType::Fixed->value,
                ...MortgageRules::date(),
                'after_or_equal:opening_month',
            ],
            /** Where the part is listed among the others, lowest first; the last when left out. */
            'sort_order' => ['sometimes', 'integer', MortgageRules::wholeNumber(), 'min:0', 'max:'.MortgageLimits::MAX_SORT_ORDER],
            /** The interest rate of the first term, a percent string from `0` to `100` with up to four decimals, for example `"3.0500"`. */
            'rate' => ['required', ...MortgageRules::rate()],
            /** The monthly amortisation of the first term in minor units (öre) of the household's base currency; 0 up to 1 000 000 000 000. */
            'monthly_amortisation_minor' => ['required', ...MortgageRules::minor()],
        ];
    }
}
