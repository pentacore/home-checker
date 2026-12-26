<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Households\HouseholdPartState;
use App\Money\Money;
use App\Personal\PaySource;
use App\Personal\SharedMonth;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One month of someone who shares their whole page, as the reader may see it. What is spent is only there when the owner
 * includes it.
 *
 * @property SharedMonth $resource
 */
final class SharedMonthResource extends JsonResource
{
    /**
     * @return array{month: string, status: 'planned'|'open'|'closed', base_currency: string, pay: array{planned: MoneyResource|null, actual: MoneyResource|null, source: PaySource}, household: array{state: HouseholdPartState, amount: MoneyResource|null, incomplete: bool, stored: bool, closed: bool}, left: MoneyResource|null, spread: MoneyResource|null, household_changed: bool, lines: list<PersonalLineResource>, cards_without_purchases: list<string>, left_before_expenses: bool, expenses?: MoneyResource|null, upcoming?: MoneyResource, on_card?: MoneyResource, counts_ledger?: bool, moves?: MoneyResource|null, moves_out?: MoneyResource|null, ledger?: MoneyResource|null}
     */
    public function toArray(Request $request): array
    {
        $shared = $this->resource;
        $month = $shared->month;
        $money = fn (?Money $amount): ?MoneyResource => $amount instanceof Money ? MoneyResource::make($amount) : null;

        return [
            ...PersonalMonthFiguresResource::make($month)->toArray($request),
            /** Whether `left` and `spread` are before what the owner spends day by day, because they do not share that. Say so with the figures: less is really left. */
            'left_before_expenses' => ! $shared->includesExpenses,
            ...($shared->includesExpenses ? [
                /** What was spent and left the owner's money, which is in `left`: for a manager also the whole of the shared expenses the owner paid, for a contributor the owner's own alone. Null in a month that was closed before expenses counted; one opened before the ledger counted has the own expenses alone. Only there when the owner shares it. */
                'expenses' => $money($month->expenses),
                /** The part of `expenses` whose day has not come; 0 in a closed month. Only there when the owner shares it. */
                'upcoming' => MoneyResource::make($month->upcoming),
                /** What was paid by card, of the same purchases as `expenses`, and neither in it nor in `left`. Only there when the owner shares it. */
                'on_card' => MoneyResource::make($month->onCard),
                /** Whether the ledger counts in the month. False in one that was opened before the ledger counted: shared expenses, loans and repayments are then in no figure of it, so say so beside them. Only there when the owner shares it. */
                'counts_ledger' => $month->countsLedger,
            ] : []),
            ...($shared->includesExpenses && ! $shared->hidesLedger ? [
                /** What the ledger says the owner lent and paid back, above zero for money in. Null in a month that was closed before it counted, and 0 in one that was opened before that. Only for a manager. */
                'moves' => $money($month->moves),
                /** The part of `moves` that went out, above zero. Only for a manager. */
                'moves_out' => $money($month->movesOut),
            ] : []),
            ...($shared->hidesLedger ? [
                /** All that the ledger adds to `left`, below zero for money out: loans, repayments and what the owner laid out for shared expenses. Null in a month that was closed before it counted, and 0 in one that was opened before that. Only for a contributor, instead of `moves`. */
                'ledger' => $money($shared->ledger),
            ] : []),
        ];
    }
}
