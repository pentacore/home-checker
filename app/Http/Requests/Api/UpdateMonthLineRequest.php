<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\CostMonthLine;
use App\Costs\LineSource;
use App\Costs\MonthKey;
use App\Costs\SplitRule;
use App\Http\Rules\UsableCategory;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class UpdateMonthLineRequest extends FormRequest
{
    /**
     * The first day of the month of the `{month}` route parameter, which the route binding has already turned into it.
     *
     * @throws InvalidArgumentException when the parameter is neither a bound month nor a month key
     */
    public function month(): CarbonImmutable
    {
        $month = $this->route('month');

        return $month instanceof CarbonImmutable ? $month : MonthKey::parse(is_string($month) ? $month : '');
    }

    /**
     * Only the fields that were sent, as the line editor takes them.
     *
     * @return array{actual_minor?: int|null, occurred_on?: string, rate?: string|null, from_savings_minor?: int, note?: string|null, name?: string, split_rule?: SplitRule, category_id?: int|null}
     */
    public function changes(): array
    {
        /** @var array{actual_minor?: int|null, occurred_on?: string, rate?: string|null, from_savings_minor?: int, note?: string|null, name?: string, split_rule?: string, category_id?: int|string|null} $validated */
        $validated = $this->validated();

        $changes = Arr::except($validated, ['split_rule', 'category_id']);

        if (isset($validated['split_rule'])) {
            $changes['split_rule'] = SplitRule::from($validated['split_rule']);
        }

        if (array_key_exists('category_id', $validated)) {
            // The `integer` rule takes "5" too, and leaves it as text.
            $changes['category_id'] = $validated['category_id'] === null ? null : (int) $validated['category_id'];
        }

        return $changes;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $line = $this->route('line');
        $hasCost = $line instanceof CostMonthLine && $line->cost_item_id !== null;
        $isManual = $line instanceof CostMonthLine && $line->source === LineSource::Manual;

        return [
            /** The amount that was paid in minor units of the cost's currency; null returns the line to its planned amount. */
            'actual_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000000000'],
            /** The day the cost was incurred, `Y-m-d`, within the month. It decides the exchange rate, unless one was typed. */
            'occurred_on' => ['sometimes', 'required', 'date_format:Y-m-d', $this->withinMonth(...)],
            /** An exchange rate typed by hand, units of the base currency per unit of the cost's currency, a positive decimal string: the line keeps it however its amount changes. Null takes it away and converts at the day's rate again. Only for a cost in another currency than the base currency. */
            'rate' => ['sometimes', 'nullable', 'string', 'regex:/^(?!0+(\.0+)?$)\d{1,6}(\.\d{1,8})?$/D'],
            /** The part of the cost paid from savings, in the base currency: from 0 to what the line costs there. */
            'from_savings_minor' => ['sometimes', 'required', 'integer', 'min:0', 'max:1000000000000'],
            /** A note on the line; null takes it away. */
            'note' => ['sometimes', 'nullable', 'string', 'max:'.CostMonthLine::NOTE_MAX_LENGTH],
            /** The new name, for a one-off line only: a line from the rules keeps the name of its cost. */
            'name' => [Rule::prohibitedIf(! $isManual), 'sometimes', 'required', 'string', 'max:255'],
            /** How the line is split, `income_share` or `equal`, for a one-off line only: a line from the rules keeps the split of its cost. */
            'split_rule' => [Rule::prohibitedIf(! $isManual), 'sometimes', 'required', Rule::enum(SplitRule::class)],
            /** What a one-off line goes to, a category of this household that is not removed, or the one the line has already; null takes it away. Sent alone it can be changed in a closed month too. A line of a recurring cost goes by the category of the cost. */
            'category_id' => [Rule::prohibitedIf($hasCost), 'sometimes', 'nullable', 'integer', new UsableCategory($this->user(), $this->currentCategoryId())],
        ];
    }

    /**
     * The category the line has now. Not in `rules()`, where Typefinder warns of the branch
     * (https://github.com/pentacore/Laravel-Typefinder/issues/426).
     */
    private function currentCategoryId(): ?int
    {
        $line = $this->route('line');

        return $line instanceof CostMonthLine ? $line->category_id : null;
    }

    /**
     * A day of the month the line belongs to.
     *
     * @param  Closure(string, string|null=): mixed  $fail
     */
    private function withinMonth(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! str_starts_with($value, $this->month()->format('Y-m').'-')) {
            $fail(__('The day must be within the month :month.', ['month' => MonthKey::format($this->month())]));
        }
    }
}
