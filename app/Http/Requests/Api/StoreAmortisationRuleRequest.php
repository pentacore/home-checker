<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\MortgageRules;
use App\Mortgage\AmortisationRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class StoreAmortisationRuleRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The first day the rule applies, `Y-m-d`, a real date from 1900 to 2100. A rule applies from this day on, until a later day has rules of its own. */
            'valid_from' => ['required', ...MortgageRules::date()],
            /** The edge of the band: the rule applies to a loan to value above it, as a percent string from `0` to `100` with up to two decimals (`"50"`, `"70.00"`). An edge of `0` covers whatever no higher edge does. A day has one row per edge. */
            'ltv_over_percent' => ['required', ...MortgageRules::percent()],
            /** The percent of the highest credit that must be amortised a year in this band, a percent string from `0` to `100` with up to two decimals (`"2"`, `"1.50"`). */
            'required_percent' => ['required', ...MortgageRules::percent()],
            /** Where the rule comes from, for example `Lag (2026:226) 7 §` or `The household's own change`; up to 255 characters. */
            'source' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * The rule's attributes as the database holds them: both percents with two decimals.
     *
     * @return array{valid_from: string, ltv_over_percent: string, required_percent: string, source: string}
     */
    public function attributesForRule(): array
    {
        /** @var array{valid_from: string, ltv_over_percent: string, required_percent: string, source: string} $validated */
        $validated = $this->validated();

        return [
            'valid_from' => $validated['valid_from'],
            'ltv_over_percent' => MortgageRules::normalisePercent($validated['ltv_over_percent']),
            'required_percent' => MortgageRules::normalisePercent($validated['required_percent']),
            'source' => $validated['source'],
        ];
    }

    /**
     * A day has one row per edge. Looked up only once the day and the edge are known to be valid, so that no value the rules
     * refused ever reaches the query (a date that does not exist would be an error of the database, not a 422).
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($validator->errors()->hasAny(['valid_from', 'ltv_over_percent'])) {
                    return;
                }

                $exists = AmortisationRule::query()
                    ->where('household_id', $this->user()?->household_id)
                    ->where('valid_from', $this->input('valid_from'))
                    ->where('ltv_over_percent', MortgageRules::normalisePercent($this->input('ltv_over_percent')))
                    ->exists();

                if ($exists) {
                    $validator->errors()->add('ltv_over_percent', __('A rule for this day and edge exists already.'));
                }
            },
        ];
    }
}
