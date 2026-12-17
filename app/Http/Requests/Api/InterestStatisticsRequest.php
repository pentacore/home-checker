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
             * The first month, `YYYY-MM`, 1900 to 2100. With `to` left out: 12 months before the current month, or when only `from` is given, 24 months before the end of the range. At most 240 months.
             *
             * @query
             */
            'from' => ['sometimes', ...StatisticsRules::month()],
            /**
             * The last month, `YYYY-MM`, 1900 to 2100, in the future too. With `from` left out: 12 months after the current month, or when only `to` is given, 24 months after the start of the range. At most 240 months.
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
