<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\MonthKey;
use App\Http\Rules\StatisticsRules;
use App\Statistics\ClosedMonths;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ChangesRequest extends FormRequest
{
    /**
     * The first day of the closed month `since` names.
     */
    public function sinceMonth(): CarbonImmutable
    {
        $since = $this->validated('since');

        return MonthKey::parse(is_string($since) ? $since : '');
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /**
             * The month to compare the latest closed month with, `YYYY-MM`: a month the household has closed.
             *
             * @query
             */
            'since' => ['bail', 'required', ...StatisticsRules::month()],
        ];
    }

    /**
     * The month is one the household closed: an open month, one that was never opened and another household's are all refused.
     *
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $since = $this->input('since');

            if ($validator->errors()->has('since') || ! is_string($since)) {
                return;
            }

            if (! new ClosedMonths($this->user()->householdOrFail())->isClosed(MonthKey::parse($since))) {
                $validator->errors()->add('since', __('The month :month is not a month your household has closed.', ['month' => $since]));
            }
        }];
    }
}
