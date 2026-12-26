<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\DebtForecast;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtTrial;
use App\Personal\Debts\DebtView;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A debt paid as now and as it was tried, side by side.
 *
 * @property DebtTrial $resource
 */
final class PersonalDebtTrialResource extends JsonResource
{
    /**
     * @return array{counted_from: string|null, now: PersonalDebtForecastResource, tried: PersonalDebtForecastResource, months_earlier: int|null, interest_less: MoneyResource|null, replaces: list<string>, loans: list<array{id: string, name: string, now: string|null, tried: string|null}>}
     */
    public function toArray(Request $request): array
    {
        $trial = $this->resource;
        $from = $trial->countedFrom();
        $less = $trial->interestLess();
        $month = fn (?CarbonImmutable $month): ?string => $month instanceof CarbonImmutable ? MonthKey::format($month) : null;
        $forecast = fn (DebtForecast $forecast, bool $isInUse): PersonalDebtForecastResource => PersonalDebtForecastResource::make([
            'forecast' => $forecast,
            'currency' => $trial->currency,
            'in_use' => $isInUse,
            'months' => array_slice(array_values(array_filter($forecast->rows(), fn (DebtMonth $month): bool => $from instanceof CarbonImmutable && $month->month >= $from)), 0, DebtView::MAX_MONTHS),
        ]);

        return [
            /** The first month without a payment as `YYYY-MM`, which both are counted from; null when there is none. */
            'counted_from' => $from instanceof CarbonImmutable ? MonthKey::format($from) : null,
            /** The forecast with the plans as they are stored. */
            'now' => $forecast($trial->now, $trial->nowInUse),
            /** The forecast with the plan that was tried. */
            'tried' => $forecast($trial->tried, $trial->triedInUse),
            /** How many months earlier the last payment is with the plan tried, below zero when it is later; null unless both are paid off, and for a card in use with either: compare what is owed after 12 months then. */
            'months_earlier' => $trial->monthsEarlier(),
            /** How much less the interest is with the plan tried, below zero when it is more; null when `months_earlier` is. */
            'interest_less' => $less instanceof Money ? MoneyResource::make($less) : null,
            /** The months (`YYYY-MM`) of the stored plans that start later, which must go for the forecast to hold: store the plan with `replace_later` set to true, and tell the owner first. */
            'replaces' => array_map(MonthKey::format(...), $trial->replaces),
            /** For a collected debt, the month (`YYYY-MM`) each loan is paid off as it is paid now and with the plan tried, null for never; empty for any other. */
            'loans' => array_map(fn (array $loan): array => ['id' => $loan['id'], 'name' => $loan['name'], 'now' => $month($loan['now']), 'tried' => $month($loan['tried'])], $trial->loans),
        ];
    }
}
