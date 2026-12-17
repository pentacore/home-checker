<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Mortgage\ComparisonView;
use App\Mortgage\ProjectionView;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @property ComparisonView $resource
 */
final class MortgageComparisonResource extends JsonResource
{
    /**
     * @return array{currency: string, scenarios: list<array{scenario: array{id: int|null, name: string, is_baseline: bool}, months: list<array{month: string, balance: MoneyResource, payment: MoneyResource}>, payoff_month: string|null, total_interest: MoneyResource, interest_difference: MoneyResource, payoff_difference_months: int|null}>, next_from: string|null}
     */
    public function toArray(Request $request): array
    {
        $comparison = $this->resource;
        $base = $comparison->views[0]->projection->totalInterest();

        return [
            'currency' => $base->currency,
            /** The scenarios in the order asked for. The first is the one the others are compared against. */
            'scenarios' => array_map(function (ProjectionView $view) use ($comparison, $base): array {
                $payoff = $view->projection->payoffMonth();
                $interest = $view->projection->totalInterest();

                return [
                    'scenario' => ['id' => $view->scenario->id, 'name' => $view->scenario->name, 'is_baseline' => $view->scenario->is_baseline],
                    /** The listed months: the total balance at the end of the month and the payment (interest plus amortisation). */
                    'months' => array_map(fn (array $totals): array => [
                        'month' => MonthKey::format($totals['month']),
                        'balance' => MoneyResource::make($totals['balance']),
                        'payment' => MoneyResource::make($totals['payment']),
                    ], $view->months),
                    /** The month of the last payment, `YYYY-MM`; null when a balance is left at the end of the projection. */
                    'payoff_month' => $payoff instanceof CarbonImmutable ? MonthKey::format($payoff) : null,
                    'total_interest' => MoneyResource::make($interest),
                    /** The total interest minus the first scenario's: negative when this one is cheaper, zero for the first. */
                    'interest_difference' => MoneyResource::make($interest->minus($base)),
                    /** How many months later this scenario is paid off than the first (negative: sooner); null when either is not paid off within the projection. */
                    'payoff_difference_months' => $comparison->payoffDifferenceMonths($view),
                ];
            }, $comparison->views),
            /** The first month not listed when a projection is longer than the response holds; ask again with `from` set to it. Null when everything is listed. */
            'next_from' => $comparison->nextFrom instanceof CarbonImmutable ? MonthKey::format($comparison->nextFrom) : null,
        ];
    }
}
