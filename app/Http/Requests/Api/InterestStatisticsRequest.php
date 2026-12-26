<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\StatisticsRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class InterestStatisticsRequest extends FormRequest
{
    use ReadsMonthRange;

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
}
