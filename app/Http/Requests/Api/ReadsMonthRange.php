<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\MonthKey;
use App\Http\Rules\StatisticsRules;
use Carbon\CarbonImmutable;
use Illuminate\Validation\Validator;

/**
 * The `from` and `to` of a request about a range of months, each a `YYYY-MM` that may be left out.
 */
trait ReadsMonthRange
{
    /**
     * The first day of the month `from` names, or null when it is left out.
     */
    public function fromMonth(): ?CarbonImmutable
    {
        $from = $this->validated('from');

        return is_string($from) ? MonthKey::parse($from) : null;
    }

    /**
     * The first day of the month `to` names, or null when it is left out.
     */
    public function toMonth(): ?CarbonImmutable
    {
        $to = $this->validated('to');

        return is_string($to) ? MonthKey::parse($to) : null;
    }

    /**
     * The range does not run backwards.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => StatisticsRules::checkOrder($validator, $this->input('from'), $this->input('to'))];
    }
}
