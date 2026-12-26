<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Households\HouseholdPartState;
use App\Money\Money;
use App\Personal\PaySource;
use App\Personal\PersonalLineView;
use App\Personal\PersonalMonthView;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What everyone who sees one person's month in full is told of it: planned, open or closed. A figure that is null is not known,
 * and is never counted as zero. `PersonalMonthResource` has the rest for the owner and `SharedMonthResource` for others.
 *
 * @property PersonalMonthView $resource
 */
final class PersonalMonthFiguresResource extends JsonResource
{
    /**
     * @return array{month: string, status: 'planned'|'open'|'closed', base_currency: string, pay: array{planned: MoneyResource|null, actual: MoneyResource|null, source: PaySource}, household: array{state: HouseholdPartState, amount: MoneyResource|null, incomplete: bool, stored: bool, closed: bool}, left: MoneyResource|null, spread: MoneyResource|null, household_changed: bool, lines: list<PersonalLineResource>, cards_without_purchases: list<string>}
     */
    public function toArray(Request $request): array
    {
        $month = $this->resource;
        $money = fn (?Money $amount): ?MoneyResource => $amount instanceof Money ? MoneyResource::make($amount) : null;

        return [
            /** The month as `YYYY-MM`. */
            'month' => MonthKey::format($month->month),
            /** `planned` while it is only calculated, `open` while it can be corrected, `closed` when it is frozen. */
            'status' => $month->status->value,
            /** The household's currency, which every figure is in but `planned` and `actual` of a line. */
            'base_currency' => $month->baseCurrency,
            'pay' => [
                /** The pay in force that month; null when none is known. */
                'planned' => $money($month->pay->planned),
                /** What was really paid, which counts instead of the planned pay; null when nothing was entered. */
                'actual' => $money($month->pay->actual),
                /** Where the planned pay comes from: `own` for the person's pay after tax, `household` for the income the household splits by, which may be before tax, and `none`. */
                'source' => $month->pay->source,
            ],
            'household' => [
                /** `amount` when the person's part of the household's costs is known, `not_ready` when it cannot be told yet, `no_part` when they neither pay the bills nor contribute that month. */
                'state' => $month->household->state,
                /** The person's part; null unless `state` is `amount`. Below zero for a payer who is transferred more than the month costs. */
                'amount' => $money($month->household->amount),
                /** Whether a cost nothing is known about yet, such as a utility without readings, counts as zero in the part. */
                'incomplete' => $month->household->incomplete,
                /** Whether the household has opened its month. */
                'stored' => $month->household->stored,
                /** Whether the household's month is closed. The part can change until then. In a closed personal month `stored` and `closed` are always true. */
                'closed' => $month->household->closed,
            ],
            /** What is left: everything in less everything out that month, what was spent included unless `left_before_expenses` is true. Null when a part of it is not known, below zero when more goes out. */
            'left' => $money($month->left),
            /** The same with every recurring payment counted by its monthly part instead of what falls due; null when a part of it is not known. */
            'spread' => $money($month->spread),
            /** Whether the household's part is another one today than the one a closed month froze. Always false for a month that is not closed. */
            'household_changed' => $month->householdChanged,
            /** What falls due that month, and what was added to it or kept for what was typed on it. */
            'lines' => array_map(fn (PersonalLineView $line): PersonalLineResource => new PersonalLineResource($line), $month->lines),
            /** The names of the cards that a month to come is counted without new purchases on: `left` and `spread` are then too high if they are used, so name the cards beside them. Empty for any other month. */
            'cards_without_purchases' => $month->cardsWithoutPurchases,
        ];
    }
}
