<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\MortgageRules;
use App\Mortgage\ValuationKind;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StorePropertyValuationRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $property = $this->user()?->household?->property;

        return [
            /** The day the value was set, `Y-m-d`, from 1900 to 2100. The property has one valuation of each kind per day. */
            'valued_on' => [
                'required',
                ...MortgageRules::date(),
                Rule::unique('property_valuations', 'valued_on')
                    ->where('property_id', $property?->id)
                    ->where('kind', $this->kindForUniqueness()),
            ],
            /** The value in minor units (öre) of the household's base currency, from 1 up to 1 000 000 000 000. The currency is always the household's base currency. */
            'amount_minor' => ['required', ...MortgageRules::minor(1)],
            /** What the valuation is: `purchase` (the price paid), `revaluation` (a bank or valuer) or `estimate` (a guess, which never changes the amortisation requirement). */
            'kind' => ['required', Rule::enum(ValuationKind::class)],
            /** A note on where the value comes from. */
            'note' => ['sometimes', 'nullable', ...MortgageRules::note()],
        ];
    }

    /**
     * The kind the body names, or null when it is not a string (an array would break the query). Kept out of `rules()`:
     * Typefinder warns about any branch on request state there, even one that only feeds a rule's argument and cannot change
     * the type (https://github.com/pentacore/Laravel-Typefinder/issues/277).
     */
    private function kindForUniqueness(): ?string
    {
        $kind = $this->input('kind');

        return is_string($kind) ? $kind : null;
    }
}
