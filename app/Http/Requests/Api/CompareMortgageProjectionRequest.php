<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\MonthKey;
use App\Http\Rules\MortgageRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class CompareMortgageProjectionRequest extends FormRequest
{
    /** The fewest scenarios to compare: one to compare against and one to compare. */
    public const int MIN_SCENARIOS = 2;

    /** The most scenarios to compare. */
    public const int MAX_SCENARIOS = 6;

    /**
     * The ids of the scenarios to compare, the first being the one the others are compared against.
     *
     * @return list<int>
     */
    public function scenarioIds(): array
    {
        $ids = $this->validated('scenarios');

        return is_array($ids) ? array_values(array_map(fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $ids)) : [];
    }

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
             * The ids of the scenarios to compare, 2 to 6 different ones; every other is compared against the first.
             *
             * @query
             */
            'scenarios' => ['required', 'array', 'list', 'min:'.self::MIN_SCENARIOS, 'max:'.self::MAX_SCENARIOS],
            /**
             * One scenario id.
             *
             * @query
             */
            'scenarios.*' => ['required', 'integer', MortgageRules::wholeNumber(), 'min:1', 'max:999999999999999999', 'distinct'],
            /**
             * The last month to project, `YYYY-MM`, 1900 to 2100; until every scenario is paid off (100 years at most) when left out.
             *
             * @query
             */
            'until' => ['sometimes', ...MortgageRules::monthKey()],
            /**
             * The first month to list, `YYYY-MM`, 1900 to 2100; the first month of the first scenario when left out.
             *
             * @query
             */
            'from' => ['sometimes', ...MortgageRules::monthKey()],
        ];
    }
}
