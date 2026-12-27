<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\DebtHistoryView;
use App\Personal\Debts\HistoryMonth;
use App\Personal\Debts\HistoryPoint;
use App\Personal\Debts\OlderBalance;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What one debt, or one loan of a collected debt, went through month by month, in its own currency.
 *
 * @property DebtHistoryView $resource
 */
final class PersonalDebtHistoryResource extends JsonResource
{
    /**
     * @return array{currency: string, months: list<PersonalHistoryMonthResource>, periods: array{12: array{from: string, change: MoneyResource}|null, all: array{from: string, change: MoneyResource}|null}, costs_this_year: MoneyResource|null, above_plan: MoneyResource|null, below_plan: list<string>, line: list<PersonalHistoryPointResource>, joins: list<array{month: string, name: string}>, older?: list<array{id: string, month: string, amount: MoneyResource, change: MoneyResource|null}>}
     */
    public function toArray(Request $request): array
    {
        $view = $this->resource;
        $money = fn (int $minor): MoneyResource => MoneyResource::make(Money::of($minor, $view->currency));
        $period = fn (?array $period): ?array => $period === null ? null : ['from' => MonthKey::format($period['from']), 'change' => $money($period['change'])];
        $costs = $view->costsThisYear();
        $above = $view->abovePlan();

        return [
            /** The currency of every amount: that of the debt. */
            'currency' => $view->currency,
            /** Every month up to the present one in which something was owed, happened or was paid, the earliest first and at most the latest 600. When the debt has grown past what can be counted they end before that, and the sums below are null. */
            'months' => array_map(fn (HistoryMonth $month): PersonalHistoryMonthResource => PersonalHistoryMonthResource::make(['month' => $month, 'currency' => $view->currency]), $view->months),
            /** How much more is owed after the present month than after `from`, for the latest 12 months (`12`) and for all that are listed (`all`): below 0 when it went down. What only began to be followed in between is not in it. Null when it is not known, as the debt has grown past what can be counted, and when no month is listed. */
            'periods' => [
                12 => $period($view->period(12)),
                'all' => $period($view->period(null)),
            ],
            /** Interest and fees from January up to the present month; null when it is not known, never 0. */
            'costs_this_year' => $costs === null ? null : $money($costs),
            /** What was paid beyond the plan since the start. The months below the plan are not set off against it; always 0 for a loan by itself; null when it is not known, never 0. */
            'above_plan' => $above === null ? null : $money($above),
            /** The months as `YYYY-MM` in which less was paid than planned, the earliest first. Never null, but when the debt has grown past what can be counted it has only the months before that. */
            'below_plan' => array_map(MonthKey::format(...), $view->belowPlan()),
            /** What is owed after each month, from the first figure there is, older balances too, to 12 months ahead by the forecast. It ends before a month in which the debt has grown past what can be counted. */
            'line' => array_map(fn (HistoryPoint $point): PersonalHistoryPointResource => PersonalHistoryPointResource::make(['point' => $point, 'currency' => $view->currency]), $view->line->points),
            /** Where the line rises only because a loan that was there before is added to a collected debt, by month as `YYYY-MM` and name. That is no new debt. */
            'joins' => array_map(fn (array $join): array => ['month' => MonthKey::format($join['month']), 'name' => $join['name']], $view->line->joins),
            /** What was owed before the debt was followed, the earliest first: only the balances are known, so `change` is from the one before, null for the first. Each can be deleted by its `id`, by the owner. Left out for a loan by itself, as they are those of the debt. */
            ...($view->older === null ? [] : ['older' => array_map(fn (OlderBalance $older, ?OlderBalance $before): array => [
                'id' => $older->id,
                'month' => MonthKey::format($older->month),
                'amount' => $money($older->balance_minor),
                'change' => $before instanceof OlderBalance ? $money($older->balance_minor - $before->balance_minor) : null,
            ], $view->older, array_slice([null, ...$view->older], 0, count($view->older)))]),
        ];
    }
}
