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
     * @return array{month: string|null, base_currency: string, expenses: list<PersonalExpenseResource>, shared: list<PersonalSharedExpenseResource>, ledger?: MoneyResource}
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
            /** The expenses in the household's ledger that the person paid or has a share of, by day. Empty in a month opened before the ledger counted in it. */
            'shared' => array_map(fn (SharedExpense $expense): PersonalSharedExpenseResource => new PersonalSharedExpenseResource($expense), $list->shared),
            /** The person's shares of the ledger's expenses that the reader has no part in, together. Only there for a contributor who reads someone else's page, who gets nothing more about them. */
            ...($list->ledger instanceof Money ? ['ledger' => MoneyResource::make($list->ledger)] : []),
        ];
    }
}
