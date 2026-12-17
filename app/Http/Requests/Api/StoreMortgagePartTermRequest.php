<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\MortgageRules;
use App\Mortgage\MortgageLimits;
use App\Mortgage\MortgagePart;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreMortgagePartTermRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $part = $this->route('part');

        return [
            /** The first day of the month the term starts in, `Y-m-d`, not before the part's opening month; a part has one term per month. */
            'valid_from' => [
                'required',
                ...MortgageRules::firstOfMonth(),
                'after_or_equal:'.($part instanceof MortgagePart ? $part->opening_month->toDateString() : MortgageLimits::EARLIEST_DATE),
                Rule::unique('mortgage_part_terms', 'valid_from')->where('mortgage_part_id', $part instanceof MortgagePart ? $part->id : null),
            ],
            /** The interest rate, a percent string from `0` to `100` with up to four decimals, for example `"2.7500"`. */
            'rate' => ['required', ...MortgageRules::rate()],
            /** The monthly amortisation in minor units (öre) of the household's base currency; 0 up to 1 000 000 000 000. */
            'monthly_amortisation_minor' => ['required', ...MortgageRules::minor()],
        ];
    }
}
