<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Expenses\ExpenseList;
use App\Personal\Expenses\PersonalExpense;
use App\Personal\Expenses\SharedExpense;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What one person spent in a month, or has entered for the days to come: their own expenses and, apart from them, the shared ones.
 *
 * @property ExpenseList $resource
 */
final class PersonalExpensesResource extends JsonResource
{
    /**
     * @return array{month: string|null, base_currency: string, expenses: list<PersonalExpenseResource>, shared: list<PersonalSharedExpenseResource>, counts_ledger: bool|null, ledger?: MoneyResource}
     */
    public function toArray(Request $request): array
    {
        $list = $this->resource;

        return [
            /** The month as `YYYY-MM`; null for what is still to come. */
            'month' => $list->month instanceof CarbonImmutable ? MonthKey::format($list->month) : null,
            /** The household's currency. */
            'base_currency' => $list->baseCurrency,
            /** The person's own expenses, by day. */
            'expenses' => array_map(fn (PersonalExpense $expense): PersonalExpenseResource => new PersonalExpenseResource($expense, $list->baseCurrency), $list->own),
            /** The expenses in the household's ledger that the person paid or has a share of, by day. In a month opened before the ledger counted they are there with `counts` false, and only for the person: someone else who reads the page gets none. */
            'shared' => array_map(fn (SharedExpense $expense): PersonalSharedExpenseResource => new PersonalSharedExpenseResource($expense), $list->shared),
            /** Whether the ledger counts in the month. False in one that was opened before the ledger counted: shared expenses, loans and repayments are then in no figure of it, so say so beside them. Null for what is still to come, where `counts` of each entry says it. */
            'counts_ledger' => $list->countsLedger,
            /** The person's shares of the ledger's expenses that the reader has no part in, together. Only there for a contributor who reads someone else's page, who gets nothing more about them. */
            ...($list->ledger instanceof Money ? ['ledger' => MoneyResource::make($list->ledger)] : []),
        ];
    }
}
