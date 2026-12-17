<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Costs\MonthKey;
use Illuminate\Validation\Validator;

/**
 * What the statistics requests share: a month goes by `YYYY-MM` from 1900 to 2100, and a range does not run backwards.
 * How many months a range may hold is decided where it is filled in (`MonthRange`), since a default end counts too.
 */
final class StatisticsRules
{
    /**
     * The rules of one month as `YYYY-MM`, 1900 to 2100.
     *
     * @return list<mixed>
     */
    public static function month(): array
    {
        return MortgageRules::monthKey();
    }

    /**
     * Adds an error on `to` when both months are valid and the range runs backwards. A month that failed its own rules is left to them.
     */
    public static function checkOrder(Validator $validator, mixed $from, mixed $to): void
    {
        if ($validator->errors()->hasAny(['from', 'to']) || ! is_string($from) || ! is_string($to)) {
            return;
        }

        if (MonthKey::parse($from)->greaterThan(MonthKey::parse($to))) {
            $validator->errors()->add('to', __('The last month must not be before the first month.'));
        }
    }
}
