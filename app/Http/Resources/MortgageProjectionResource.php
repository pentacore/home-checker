<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Mortgage\ProjectedMonth;
use App\Mortgage\ProjectionView;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ProjectionView $resource
 */
final class MortgageProjectionResource extends JsonResource
{
    /**
     * @return array{scenario: array{id: int|null, name: string, is_baseline: bool}, currency: string, months: list<array{month: string, balance: MoneyResource, lump_sum: MoneyResource, interest: MoneyResource, amortisation: MoneyResource, payment: MoneyResource, parts?: list<array{part_id: int, balance_start: MoneyResource, lump_sum: MoneyResource, interest: MoneyResource, amortisation: MoneyResource, balance_end: MoneyResource, rate: string, actual: bool}>}>, next_from: string|null, payoff_month: string|null, total_interest: MoneyResource}
     */
    public function toArray(Request $request): array
    {
        $view = $this->resource;
        $withParts = $view->partRows !== [];
        $payoff = $view->projection->payoffMonth();

        return [
            /** The scenario projected. Its `id` is null only for a baseline that has no stored row, which the application never leaves behind. */
            'scenario' => ['id' => $view->scenario->id, 'name' => $view->scenario->name, 'is_baseline' => $view->scenario->is_baseline],
            'currency' => $view->projection->currency,
            /** The listed months, at most 600 (120 with the parts' rows): each month's figures added up over the parts, the balance being the balance at the end of the month, the payment the interest plus the amortisation. */
            'months' => array_map(fn (array $totals): array => [
                'month' => MonthKey::format($totals['month']),
                'balance' => MoneyResource::make($totals['balance']),
                'lump_sum' => MoneyResource::make($totals['lump_sum']),
                'interest' => MoneyResource::make($totals['interest']),
                'amortisation' => MoneyResource::make($totals['amortisation']),
                'payment' => MoneyResource::make($totals['payment']),
                ...($withParts ? ['parts' => array_map(fn (ProjectedMonth $row): array => [
                    'part_id' => $row->partId,
                    'balance_start' => MoneyResource::make($row->balanceStart),
                    'lump_sum' => MoneyResource::make($row->lumpSum),
                    'interest' => MoneyResource::make($row->interest),
                    'amortisation' => MoneyResource::make($row->amortisation),
                    'balance_end' => MoneyResource::make($row->balanceEnd),
                    'rate' => $row->rate,
                    'actual' => $row->actual,
                ], $view->partRows[$totals['month']->toDateString()] ?? [])] : []),
            ], $view->months),
            /** The first month not listed when the projection is longer than the response holds; ask again with `from` set to it. Null when everything is listed. */
            'next_from' => $view->nextFrom instanceof CarbonImmutable ? MonthKey::format($view->nextFrom) : null,
            /** The month of the last payment, `YYYY-MM`; null when a balance is left at the end of the projection (100 years, or `until`). Covers the whole projection, not only the listed months. */
            'payoff_month' => $payoff instanceof CarbonImmutable ? MonthKey::format($payoff) : null,
            /** The interest of every month of the projection, the bank's figure for a month that has one. */
            'total_interest' => MoneyResource::make($view->projection->totalInterest()),
        ];
    }
}
