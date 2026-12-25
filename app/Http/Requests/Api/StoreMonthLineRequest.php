<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use App\Costs\CostMonthLine;
use App\Costs\MonthKey;
use App\Costs\SplitRule;
use App\Http\Rules\KnownCurrency;
use App\Http\Rules\UsableCategory;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

final class StoreMonthLineRequest extends FormRequest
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
     * The line to add, as the month editor takes it.
     *
     * @return array{name: string, cost_group_id?: int|null, currency: string, amount_minor: int, split_rule: SplitRule, occurred_on?: string|null, from_savings_minor?: int|null, note?: string|null, category_id?: int|null}
     */
    public function line(): array
    {
        /** @var array{name: string, cost_group_id?: int|null, currency: string, amount_minor: int, split_rule: string, occurred_on?: string|null, from_savings_minor?: int|null, note?: string|null, category_id?: int|string|null} $validated */
        $validated = $this->validated();

        return [
            ...$validated,
            'split_rule' => SplitRule::from($validated['split_rule']),
            'category_id' => isset($validated['category_id']) ? (int) $validated['category_id'] : null,
        ];
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $householdId = $this->user()?->household_id;

        return [
            /** What the cost is, for example `Present`. */
            'name' => ['required', 'string', 'max:255'],
            /** The group the cost is listed under, a group of this household; its name is kept on the line. Left out, the line is listed under `Övrigt`. */
            'cost_group_id' => [
                'sometimes',
                'nullable',
                'integer',
                Rule::exists('cost_groups', 'id')->where('household_id', $householdId),
            ],
            /** What the cost goes to, a category of this household that is not removed; none when left out. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), null)],
            /** The ISO 4217 currency code in capitals the cost was paid in. */
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/D', new KnownCurrency],
            /** What was paid in minor units (öre, cent) of `currency`: both the planned and the actual amount of the line. */
            'amount_minor' => ['required', 'integer', 'min:0', 'max:1000000000000'],
            /** How the cost is split: `income_share` or `equal`. */
            'split_rule' => ['required', Rule::enum(SplitRule::class)],
            /** The day the cost was incurred, `Y-m-d`, within the month; the first of the month when left out. It decides the exchange rate. */
            'occurred_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', $this->withinMonth(...)],
            /** The part of the cost paid from savings, in the base currency; at most what the line costs there. */
            'from_savings_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:1000000000000'],
            /** A note on the line. */
            'note' => ['sometimes', 'nullable', 'string', 'max:'.CostMonthLine::NOTE_MAX_LENGTH],
        ];
    }

    /**
     * A day of the month the line is added to.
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
