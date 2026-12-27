<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\DebtLoanBalance;
use App\Personal\Debts\DebtLoanTerms;
use App\Personal\Debts\LoanView;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the loans of a collected debt, with all that is entered about it. How a payment is divided among the loans is
 * calculated: the lender may divide it in another way.
 *
 * @property LoanView $resource
 */
final class PersonalDebtLoanResource extends JsonResource
{
    /**
     * @return array{id: string, name: string, left: MoneyResource, percent: string, minimum: MoneyResource, gets: MoneyResource|null, payoff_month: string|null, cleared_in: string|null, is_cleared: bool, came_with_move?: bool, is_new: bool, balances: list<array{id: string, month: string, amount: MoneyResource, borrowed: MoneyResource}>, terms: list<array{id: string, from: string, percent: string, minimum: MoneyResource}>}
     */
    public function toArray(Request $request): array
    {
        $view = $this->resource;
        $loan = $view->loan;
        $money = fn (int $minor): MoneyResource => MoneyResource::make(Money::of($minor, $view->left->currency));
        $month = fn (?CarbonImmutable $month): ?string => $month instanceof CarbonImmutable ? MonthKey::format($month) : null;

        return [
            'id' => $loan->id,
            'name' => $loan->name,
            /** Its part of `left` of the debt: what is owed before the payment of `counted_from`, without interest not yet paid, or its first balance when it starts after that month. The loans add up to the debt. */
            'left' => MoneyResource::make($view->left),
            /** The yearly interest in percent in `counted_from`, or its first when it starts later. */
            'percent' => $view->terms->percent,
            /** The least that is paid on it each month in `counted_from`, with the interest in it, or its first when it starts later; 0 for none. */
            'minimum' => $money($view->terms->minimumMinor),
            /** Its share of the payment of `counted_from`, by the plan; null when it owes nothing then. */
            'gets' => $view->gets instanceof Money ? MoneyResource::make($view->gets) : null,
            /** The month it is paid off by the forecast, or was, as `YYYY-MM`; null when it never is with the present payments. */
            'payoff_month' => $month($view->payoffMonth),
            /** The month it was paid off, once `is_cleared`; null until then. */
            'cleared_in' => $month($view->clearedIn),
            /** Whether it is paid off: the month of its last payment has passed, or a balance of 0 was entered for this month or an earlier one. A balance above 0 brings it back. */
            'is_cleared' => $view->isCleared,
            /** Whether it was, or was part of, a debt that moved here in its first month. Only told to the owner, who can undo the move; someone who reads the whole page can see it in the history of the loan. */
            ...($view->isOwn ? ['came_with_move' => $loan->came_with_move] : []),
            /** Whether it was taken in its first month, and not only followed from then: the history counts its first balance as new debt. */
            'is_new' => $loan->is_new,
            /** What was owed on it before the payment of `month`, without interest not yet paid, as it was entered; the earliest first. The latest is what counts. */
            'balances' => array_values($loan->balances->map(fn (DebtLoanBalance $balance): array => [
                'id' => $balance->id,
                'month' => MonthKey::format($balance->month),
                'amount' => $money($balance->balance_minor),
                /** How much of it was told to be new borrowing; 0 for none. Only the history goes by it. */
                'borrowed' => $money($balance->borrowed_minor),
            ])->all()),
            /** The yearly interest in percent and the minimum, each in force from `from` until the next; the earliest first. Nothing can be entered on the loan before the month of the first. */
            'terms' => array_values($loan->terms->map(fn (DebtLoanTerms $terms): array => [
                'id' => $terms->id,
                'from' => MonthKey::format($terms->valid_from),
                'percent' => $terms->percent,
                'minimum' => $money($terms->minimum_minor),
            ])->all()),
        ];
    }
}
