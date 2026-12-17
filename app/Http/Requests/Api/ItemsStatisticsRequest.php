<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\MonthKey;
use App\Http\Rules\StatisticsRules;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

final class ItemsStatisticsRequest extends FormRequest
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
     * The group name to keep the items of, or null for every group.
     */
    public function group(): ?string
    {
        $group = $this->validated('group');

        return is_string($group) ? $group : null;
    }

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
            /**
             * Only the items of the cost group with exactly this name, as the months froze it; every group when left out.
             *
             * @query
             */
            'group' => ['sometimes', 'string', 'max:255'],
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
