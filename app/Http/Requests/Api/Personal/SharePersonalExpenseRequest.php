<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Requests\Api\StoreLedgerEntryRequest;
use App\Personal\Expenses\PersonalExpense;
use Illuminate\Contracts\Validation\ValidationRule;
use Override;

/**
 * The entry of the ledger an own expense becomes: the body of a new entry, and the card that paid. The category the expense has
 * may be a removed one, and is kept when none is mentioned.
 */
final class SharePersonalExpenseRequest extends StoreLedgerEntryRequest
{
    use ReadsCard;

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    #[Override]
    public function rules(): array
    {
        return [
            ...parent::rules(),
            /** The id of the card that paid, one of the caller's own debts of the kind `card` that is in use in the month of `occurred_on`; nobody else is told of it. Null for an account or cash. Left out, it is the card the expense has, and the request is refused when that one is not in use in that month. */
            'debt_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    #[Override]
    protected function currentCategoryId(): ?int
    {
        $expense = $this->route('expense');

        return $expense instanceof PersonalExpense ? $expense->category_id : null;
    }
}
