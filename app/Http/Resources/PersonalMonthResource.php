<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Households\HouseholdPartState;
use App\Money\Money;
use App\Personal\PaySource;
use App\Personal\PersonalMonthView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One person's month in full, as the owner sees it: planned, open or closed. A figure that is null is not known, and is never
 * counted as zero.
 *
 * @property PersonalMonthView $resource
 */
final class PersonalMonthResource extends JsonResource
{
    /**
     * @return array{month: string, status: 'planned'|'open'|'closed', base_currency: string, pay: array{planned: MoneyResource|null, actual: MoneyResource|null, source: PaySource}, household: array{state: HouseholdPartState, amount: MoneyResource|null, incomplete: bool, stored: bool, closed: bool}, left: MoneyResource|null, spread: MoneyResource|null, household_changed: bool, lines: list<PersonalLineResource>, cards_without_purchases: list<string>, expenses: MoneyResource|null, upcoming: MoneyResource, on_card: MoneyResource, moves: MoneyResource|null, moves_out: MoneyResource|null, ledger_change: MoneyResource|null, counts_ledger: bool}
     */
    public function toArray(Request $request): array
    {
        $month = $this->resource;
        $money = fn (?Money $amount): ?MoneyResource => $amount instanceof Money ? MoneyResource::make($amount) : null;

        return [
            ...PersonalMonthFiguresResource::make($month)->toArray($request),
            /** What was spent and left the person's money: their own expenses, and the whole of the shared ones they paid. It is in `left`. Null in a month that was closed before expenses counted; one opened before the ledger counted has the own expenses alone. */
            'expenses' => $money($month->expenses),
            /** The part of `expenses` whose day has not come; 0 in a closed month. */
            'upcoming' => MoneyResource::make($month->upcoming),
            /** What was paid by card, which is neither in `expenses` nor in `left`: it leaves with the bill of the card. As it is today, also in a closed month. */
            'on_card' => MoneyResource::make($month->onCard),
            /** What the ledger says was lent and paid back, above zero for money in. It is in `left`. Null in a month that was closed before it counted, and 0 in one that was opened before that, whatever the ledger says. */
            'moves' => $money($month->moves),
            /** The part of `moves` that went out, above zero. */
            'moves_out' => $money($month->movesOut),
            /** What `left` would differ by if a closed month counted the ledger as it is today; null when that is nothing. */
            'ledger_change' => $money($month->ledgerChange),
            /** Whether the ledger counts in the month. False in one that was opened before the ledger counted: shared expenses, loans and repayments are then in no figure of it, so say so beside them. */
            'counts_ledger' => $month->countsLedger,
        ];
    }
}
