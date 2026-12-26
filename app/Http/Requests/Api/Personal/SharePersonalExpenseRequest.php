<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\Personal;

use App\Http\Requests\Api\StoreLedgerEntryRequest;
use App\Personal\Expenses\PersonalExpense;
use Override;

/**
 * The entry of the ledger an own expense becomes: the body of a new entry. The category the expense has may be a removed one,
 * and is kept when none is mentioned.
 */
final class SharePersonalExpenseRequest extends StoreLedgerEntryRequest
{
    #[Override]
    protected function currentCategoryId(): ?int
    {
        $expense = $this->route('expense');

        return $expense instanceof PersonalExpense ? $expense->category_id : null;
    }
}
