<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Rules\PersonalRules;
use App\Http\Rules\UsableCategory;
use App\Money\Money;
use App\Personal\Expenses\PersonalExpense;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdatePersonalExpenseRequest extends FormRequest
{
    use ReadsCategory;

    /**
     * Only the fields that were sent, as the expense editor takes them, but for the card (`cardId()`).
     *
     * @return array{spent_on?: CarbonImmutable, description?: string, total?: Money, rate?: string|null, category_id?: int|null}
     */
    public function changes(PersonalExpense $expense): array
    {
        $changes = [];

        if ($this->has('spent_on')) {
            $changes['spent_on'] = CarbonImmutable::parse($this->string('spent_on')->toString());
        }

        if ($this->has('description')) {
            $changes['description'] = $this->string('description')->toString();
        }

        if ($this->has('total_minor')) {
            $changes['total'] = Money::of($this->integer('total_minor'), $this->has('currency') ? $this->string('currency')->toString() : $expense->currency);
        }

        if ($this->has('rate')) {
            $changes['rate'] = $this->filled('rate') ? $this->string('rate')->toString() : null;
        }

        if ($this->has('category_id')) {
            $changes['category_id'] = $this->categoryId();
        }

        return $changes;
    }

    /**
     * The card that paid; null for none. Whether it was sent at all is for `has()`.
     */
    public function cardId(): ?string
    {
        return $this->filled('debt_id') ? $this->string('debt_id')->toString() : null;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            /** The day as `YYYY-MM-DD`, from 2000-01-01 to a year from today. Another month moves the expense there. */
            'spent_on' => ['sometimes', 'required', ...PersonalRules::expenseDay()],
            /** What it was. */
            'description' => ['sometimes', 'required', ...PersonalRules::name()],
            /** What was paid in minor units (öre, cent), from 1 to 99 999 999 999: of `currency`, or of the currency it has when that is left out. */
            'total_minor' => ['sometimes', 'required', ...PersonalRules::expenseAmount()],
            /** The ISO 4217 currency code in capitals, only together with `total_minor`. */
            'currency' => [Rule::prohibitedIf($this->input('total_minor') === null), 'sometimes', 'required', ...PersonalRules::currency()],
            /** Units of the household's currency per unit of the expense's, typed by hand as a decimal string above zero; null for the rate of the day. Left out, one typed by hand stays as long as the currency does. */
            'rate' => ['sometimes', ...PersonalRules::exchangeRate()],
            /** What the money went to, one of the household's categories that is not removed, or the one it has; null takes it away. It is all that can be changed in a closed month. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), $this->currentCategoryId())],
            /** The id of the card that paid, one of the caller's own debts of the kind `card` that is in use that month; null for an account or cash. */
            'debt_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    /**
     * The category the expense has now. Not in `rules()`, where Typefinder warns of the branch
     * (https://github.com/pentacore/Laravel-Typefinder/issues/426).
     */
    private function currentCategoryId(): ?int
    {
        $expense = $this->route('expense');

        return $expense instanceof PersonalExpense ? $expense->category_id : null;
    }
}
