<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\HistoryMonth;
use App\Personal\Debts\HistoryOverview;
use App\Personal\Debts\HistoryPoint;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * What all of someone's debts went through together month by month, in the household's currency.
 *
 * @property HistoryOverview $resource
 */
final class PersonalDebtsHistoryResource extends JsonResource
{
    /**
     * @return array{currency: string, months: list<array{month: string, by_plan: bool, expected: bool, owed_before: MoneyResource, started: MoneyResource, moved: MoneyResource, new: MoneyResource, corrections: MoneyResource, costs: MoneyResource, paid: MoneyResource, overpaid: MoneyResource, planned: MoneyResource, owed_after: MoneyResource, change: MoneyResource, debts: list<array{id: string, name: string, month: string, by_plan: bool, expected: bool, owed_before: MoneyResource, started: MoneyResource, moved: MoneyResource, new: MoneyResource, corrections: MoneyResource, costs: MoneyResource, paid: MoneyResource, overpaid: MoneyResource, planned: MoneyResource, owed_after: MoneyResource, change: MoneyResource}>}>|null, periods: array{12: array{from: string, change: MoneyResource}|null, all: array{from: string, change: MoneyResource}|null}, costs_this_year: MoneyResource|null, above_plan: MoneyResource|null, below_plan: list<string>, line: list<PersonalHistoryPointResource>|null, joins: list<array{month: string, name: string}>|null}
     */
    public function toArray(Request $request): array
    {
        $view = $this->resource;
        $money = fn (int $minor): MoneyResource => MoneyResource::make(Money::of($minor, $view->currency));
        $period = fn (?array $period): ?array => $period === null ? null : ['from' => MonthKey::format($period['from']), 'change' => $money($period['change'])];
        $costs = $view->costsThisYear();
        $above = $view->abovePlan();
        $month = fn (HistoryMonth $month): array => PersonalHistoryMonthResource::make(['month' => $month, 'currency' => $view->currency])->toArray($request);
        $months = $view->months();
        $line = $view->line();
        $joins = $view->joins();

        return [
            /** The currency of every amount: that of the household, at the rates of today for every month. */
            'currency' => $view->currency,
            /** Every month up to the present one in which any debt has something, the earliest first and at most the latest 600, with the sums and, in `debts`, the debts that have. `by_plan` and `expected` are true when they are for any of them. What is above or below the plan is in `above_plan` and `below_plan`, never the difference of the sums here. A month in which no debt has anything is left out. Null when it is not known, as an exchange rate that a debt in them needs is missing or a debt has grown past what can be counted; empty when there is nothing. */
            'months' => $months === null ? null : array_map(fn (array $listed): array => [
                ...$month($listed['total']),
                'debts' => array_map(fn (array $ofDebt): array => ['id' => $ofDebt[0]->id, 'name' => $ofDebt[0]->name, ...$month($ofDebt[1])], $listed['debts']),
            ], $months),
            /** How much more is owed after the present month than after `from`, for the latest 12 months (`12`) and for all that are listed (`all`): below 0 when it went down. What only began to be followed in between is not in it. Null when it is not known, as `months` is null, and when no month is listed. */
            'periods' => [
                12 => $period($view->period(12)),
                'all' => $period($view->period(null)),
            ],
            /** Interest and fees from January up to the present month; null when it is not known, never 0. */
            'costs_this_year' => $costs === null ? null : $money($costs),
            /** What was paid beyond the plan since the start. The months below the plan and those of other debts are not set off against it; null when it is not known, never 0. */
            'above_plan' => $above === null ? null : $money($above),
            /** The months as `YYYY-MM` in which less was paid than planned on any debt, the earliest first. Never null, but of a debt that has grown past what can be counted it has only the months before that. */
            'below_plan' => array_map(MonthKey::format(...), $view->belowPlan()),
            /** What is owed on them all after each month, from the first figure of any, older balances too, to 12 months ahead by the forecast. It ends before a month in which a debt has grown past what can be counted. Null when an exchange rate is missing, also when only a debt that is still to come needs it, though `months` and the sums are known then; empty without debts. */
            'line' => $line === null ? null : array_map(fn (HistoryPoint $point): PersonalHistoryPointResource => PersonalHistoryPointResource::make(['point' => $point, 'currency' => $view->currency]), $line),
            /** Where the line rises only because a debt, or a loan of a collected one, that was there before gets its first figure, by month as `YYYY-MM` and name. That is no new debt. Null when `line` is. */
            'joins' => $joins === null ? null : array_map(fn (array $join): array => ['month' => MonthKey::format($join['month']), 'name' => $join['name']], $joins),
        ];
    }
}
