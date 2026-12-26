<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Http\Rules\StatisticsRules;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

final class StatisticsRangeRequest extends FormRequest
{
    use ReadsMonthRange;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * The first closed month to read, `YYYY-MM`, 1900 to 2100. With `to` left out too: the latest 12 closed months; with only `from`: up to the latest closed month. At most 240 months.
             *
             * @query
             */
            'from' => ['sometimes', ...StatisticsRules::month()],
            /**
             * The last closed month to read, `YYYY-MM`, 1900 to 2100. With `from` left out: the 12 latest closed months up to it. At most 240 months from `from`.
             *
             * @query
             */
            'to' => ['sometimes', ...StatisticsRules::month()],
        ];
    }
}
