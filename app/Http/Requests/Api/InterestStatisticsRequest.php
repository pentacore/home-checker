<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\MonthKey;
use App\Http\Rules\StatisticsRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class InterestStatisticsRequest extends FormRequest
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
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * The first month, `YYYY-MM`, 1900 to 2100. When left out: 24 months before `to`, or 12 months before the current month when `to` is left out too. At most 240 months.
             *
             * @query
             */
            'from' => ['sometimes', ...StatisticsRules::month()],
            /**
             * The last month, `YYYY-MM`, 1900 to 2100, in the future too. When left out: 24 months after `from`, or 12 months after the current month when `from` is left out too. At most 240 months.
             *
             * @query
             */
            'to' => ['sometimes', ...StatisticsRules::month()],
        ];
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
