<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\HistoryMonth;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What happened to a debt, a loan or all debts in one month. `owed_after` is always `owed_before` + `started` + `moved` +
 * `new` + `corrections` + `costs` - `paid`.
 *
 * @property array{month: HistoryMonth, currency: string} $resource
 */
final class PersonalHistoryMonthResource extends JsonResource
{
    /**
     * @return array{month: string, by_plan: bool, expected: bool, owed_before: MoneyResource, started: MoneyResource, moved: MoneyResource, new: MoneyResource, corrections: MoneyResource, costs: MoneyResource, paid: MoneyResource, overpaid: MoneyResource, planned: MoneyResource, owed_after: MoneyResource, change: MoneyResource}
     */
    public function toArray(Request $request): array
    {
        $month = $this->resource['month'];
        $money = fn (int $minor): MoneyResource => MoneyResource::make(Money::of($minor, $this->resource['currency']));

        return [
            /** The month as `YYYY-MM`. */
            'month' => MonthKey::format($month->month),
            /** Whether `paid` is only what is planned, as nothing was entered and the debt has no line in a closed month: say so with it. */
            'by_plan' => $month->byPlan,
            /** Whether `new` has purchases on a card that are only expected, as the next bill is not entered: say so with it. */
            'expected' => $month->isExpected,
            /** What was owed after the month before; 0 in the first month. */
            'owed_before' => $money($month->beforeMinor),
            /** The first balance of what was there before it was followed. It is no new debt, and not in `change`. */
            'started' => $money($month->startedMinor),
            /** What came with debts that moved in, or below 0 what left when the debt moved itself. Not in `change`. */
            'moved' => $money($month->movedMinor),
            /** What was borrowed: a debt or loan that is new, new borrowing told with a balance, and what was bought on a card. */
            'new' => $money($month->newMinor),
            /** Any other difference between a balance that was entered and what was calculated, up or down. */
            'corrections' => $money($month->correctionMinor),
            /** Interest and fees. In a total of another currency they take what the rounding leaves, and can be a few öre below 0. */
            'costs' => $money($month->costsMinor),
            /** What was paid, never more than there was to pay. */
            'paid' => $money($month->paidMinor),
            /** What was paid beyond all that was owed. Always 0 for a loan by itself. */
            'overpaid' => $money($month->overpaidMinor),
            /** What was to be paid by the plan. For a loan by itself, which has no plan of its own, the same as `paid`. */
            'planned' => $money($month->plannedMinor),
            /** What was owed after the payment; for a card the next bill. */
            'owed_after' => $money($month->afterMinor),
            /** How much more was owed than before, below 0 when it went down, without `started` and `moved`. */
            'change' => $money($month->changeMinor()),
        ];
    }
}
