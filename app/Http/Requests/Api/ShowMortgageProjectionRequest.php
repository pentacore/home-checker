<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\MonthKey;
use App\Http\Rules\MortgageRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class ShowMortgageProjectionRequest extends FormRequest
{
    /**
     * The first day of the month `until` names, or null when it is left out.
     */
    public function untilMonth(): ?CarbonImmutable
    {
        $until = $this->validated('until');

        return is_string($until) ? MonthKey::parse($until) : null;
    }

    /**
     * The first day of the month `from` names, or null when it is left out.
     */
    public function fromMonth(): ?CarbonImmutable
    {
        $from = $this->validated('from');

        return is_string($from) ? MonthKey::parse($from) : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * The id of the scenario to project; the baseline when left out.
             *
             * @query
             */
            'scenario' => ['sometimes', 'integer', MortgageRules::wholeNumber(), 'min:1', 'max:999999999999999999'],
            /**
             * The last month to project, `YYYY-MM`, 1900 to 2100; until the loan is paid off (100 years at most) when left out.
             *
             * @query
             */
            'until' => ['sometimes', ...MortgageRules::monthKey()],
            /**
             * The first month to list, `YYYY-MM`, 1900 to 2100; the first month of the projection when left out. The figures are still calculated from the first month of the loan.
             *
             * @query
             */
            'from' => ['sometimes', ...MortgageRules::monthKey()],
            /**
             * Add the rows of each part to every month. Allowed for at most 120 months a request.
             *
             * @query
             */
            'parts' => ['sometimes', 'boolean'],
        ];
    }
}
