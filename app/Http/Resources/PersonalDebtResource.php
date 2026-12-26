<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebtBalance;
use App\Personal\Debts\PersonalDebtPlan;
use App\Personal\Debts\PersonalDebtRate;
use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A debt in full: what the list says of it, all that is entered about it, and the debt month by month.
 *
 * @property DebtView $resource
 */
final class PersonalDebtResource extends JsonResource
{
    /**
     * @return array{id: string, name: string, kind: DebtKind, currency: string, comment: string|null, shared?: bool, ended_from: string|null, left: MoneyResource, counted_from: string|null, next_payment: array{month: string, amount: MoneyResource, interval: PaymentInterval}|null, next_due: string|null, is_over: bool, in_use: bool, without_purchases: bool, lowest_payment: MoneyResource|null, forecast: PersonalDebtForecastResource, category_id?: int|null, balances: list<array{id: string, month: string, amount: MoneyResource}>, rates: list<array{id: string, from: string, percent: string, fee: MoneyResource}>, plans: list<array{id: string, from: string, way: PaymentWay, amount: MoneyResource, lowest_percent: string|null, interval: PaymentInterval, due_from: string, purchases: MoneyResource}>, months: list<array{month: string, owed: MoneyResource, interest: MoneyResource, fee: MoneyResource, due: bool, planned: MoneyResource, paid: MoneyResource, left: MoneyResource}>, next_from: string|null}
     */
    public function toArray(Request $request): array
    {
        $view = $this->resource;
        $debt = $view->debt;
        $nextFrom = $view->nextFrom();
        $money = fn (int $minor): MoneyResource => MoneyResource::make($view->money($minor));

        return [
            ...PersonalDebtSummaryResource::make($view)->toArray($request),
            /** What was owed before the payment of `month`, without interest not yet paid, as it was entered; the earliest first. The latest is what counts. */
            'balances' => array_values($debt->balances->map(fn (PersonalDebtBalance $balance): array => [
                'id' => $balance->id,
                'month' => MonthKey::format($balance->month),
                'amount' => $money($balance->balance_minor),
            ])->all()),
            /** The yearly interest in percent and the fee of each payment, each in force from `from` until the next; the earliest first. Nothing can be entered before the month of the first. */
            'rates' => array_values($debt->rates->map(fn (PersonalDebtRate $rate): array => [
                'id' => $rate->id,
                'from' => MonthKey::format($rate->valid_from),
                'percent' => $rate->percent,
                'fee' => $money($rate->fee_minor),
            ])->all()),
            /** How it is paid, each in force from `from` until the next; the earliest first. `amount` is each payment with the `way` `same`, the amortisation with `straight`, the least that is paid with `lowest` and 0 with `full`. It is due in `due_from` and every `interval` after it. `purchases` is what is expected to be bought on a card each month. */
            'plans' => array_values($debt->plans->map(fn (PersonalDebtPlan $plan): array => [
                'id' => $plan->id,
                'from' => MonthKey::format($plan->valid_from),
                'way' => $plan->way,
                'amount' => $money($plan->amount_minor),
                'lowest_percent' => $plan->percent,
                'interval' => $plan->interval,
                'due_from' => MonthKey::format($plan->due_from),
                'purchases' => $money($plan->purchases_minor),
            ])->all()),
            /** The debt month by month, at most 600 of them: `owed` before the payment, `planned` by the plan, `paid` what was really paid or else the plan, and `left` after it. `interest` and `fee` are what a payment covers, or adds to the debt when it is too small, and 0 when none is due; for a card they are added after the payment, with the new purchases, for the next bill. */
            'months' => array_map(fn (DebtMonth $month): array => [
                'month' => MonthKey::format($month->month),
                'owed' => $money($month->owedMinor),
                'interest' => $money($month->interestMinor),
                'fee' => $money($month->feeMinor),
                'due' => $month->due,
                'planned' => $money($month->plannedMinor),
                'paid' => $money($month->paidMinor),
                'left' => $money($month->leftMinor),
            ], $view->months()),
            /** The first month not listed as `YYYY-MM`, when there are more than the response holds; ask again with `from` set to it. Null when everything is listed. */
            'next_from' => $nextFrom instanceof CarbonImmutable ? MonthKey::format($nextFrom) : null,
        ];
    }
}
