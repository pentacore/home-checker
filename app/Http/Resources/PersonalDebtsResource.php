<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\DebtOverview;
use App\Personal\Debts\DebtView;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * All of someone's debts and what they come to.
 *
 * @property DebtOverview $resource
 */
final class PersonalDebtsResource extends JsonResource
{
    /**
     * @return array{debts: list<PersonalDebtSummaryResource>, paid_off: list<PersonalDebtSummaryResource>, total_left: MoneyResource|null, total_this_month: MoneyResource|null, debt_free_month: string|null, never: list<string>, in_use: list<string>}
     */
    public function toArray(Request $request): array
    {
        $overview = $this->resource;
        $list = fn (array $debts): array => array_values(array_map(fn (DebtView $debt): PersonalDebtSummaryResource => new PersonalDebtSummaryResource($debt), $debts));

        return [
            /** The debts there is something left of, and every card that is not ended, in the order they were made. */
            'debts' => $list($overview->debts),
            /** The debts that are paid off, the cards that are ended with nothing owed, and the debts that are part of a collected one (`moved`). */
            'paid_off' => $list($overview->paidOff),
            /** What is left of them all, in the household's currency at the rates of today; null when an exchange rate cannot be had. */
            'total_left' => $overview->left instanceof Money ? MoneyResource::make($overview->left) : null,
            /** What is paid on them this month: what was really paid, else what is planned. In the household's currency at the rates of today; null when an exchange rate cannot be had. */
            'total_this_month' => $overview->thisMonth instanceof Money ? MoneyResource::make($overview->thisMonth) : null,
            /** The last month any of them is paid as `YYYY-MM`, but for the cards in `in_use`. Null when there is nothing to pay, and when `never` names one that is never paid off. */
            'debt_free_month' => $overview->debtFreeMonth instanceof CarbonImmutable ? MonthKey::format($overview->debtFreeMonth) : null,
            /** The names of the debts that are never paid off with the present payments. */
            'never' => $overview->never,
            /** The names of the cards that are used on and on, and so left out of `debt_free_month`. */
            'in_use' => $overview->inUse,
        ];
    }
}
