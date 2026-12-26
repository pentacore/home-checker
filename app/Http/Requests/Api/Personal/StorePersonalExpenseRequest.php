<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Rules\PersonalRules;
use App\Http\Rules\UsableCategory;
use App\Money\Money;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Expenses\ExpenseDraft;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use SensitiveParameter;

final class StorePersonalExpenseRequest extends FormRequest
{
    use ReadsCategory;

    public function draft(#[SensitiveParameter] ?PersonalDebt $card): ExpenseDraft
    {
        return new ExpenseDraft(
            $this->filled('spent_on') ? CarbonImmutable::parse($this->string('spent_on')->toString()) : CarbonImmutable::today(),
            $this->string('description')->toString(),
            Money::of($this->integer('total_minor'), $this->string('currency')->toString()),
            $this->filled('rate') ? $this->string('rate')->toString() : null,
            $this->categoryId(),
            $card,
        );
    }

    /**
     * The card that paid; null for none.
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
            /** The day as `YYYY-MM-DD`, from 2000-01-01 to a year from today; today when left out. It decides the month it counts in, and a day ahead counts already now. */
            'spent_on' => ['sometimes', 'required', ...PersonalRules::expenseDay()],
            /** What it was, for example `Cinema`. */
            'description' => ['required', ...PersonalRules::name()],
            /** What was paid in minor units (öre, cent) of `currency`, from 1 to 99 999 999 999, and no more than that either once converted to the household's currency. */
            'total_minor' => ['required', ...PersonalRules::expenseAmount()],
            /** The ISO 4217 currency code in capitals of `total_minor`. */
            'currency' => ['required', ...PersonalRules::currency()],
            /** Units of the household's currency per unit of `currency`, typed by hand as a decimal string above zero. Left out, the rate of the day is used. Not allowed for an amount in the household's currency. */
            'rate' => ['sometimes', ...PersonalRules::exchangeRate()],
            /** What the money went to, one of the household's categories that is not removed. Null or left out for none. */
            'category_id' => ['sometimes', 'nullable', 'integer', new UsableCategory($this->user(), null)],
            /** The id of the card that paid, one of the caller's own debts of the kind `card` that is in use that month: it then leaves their money with the bill and not now. Null or left out for an account or cash. */
            'debt_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }
}
