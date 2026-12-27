<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtLoan;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\LoanView;
use App\Personal\Debts\PaymentWay;
use App\Personal\Debts\PersonalDebt;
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
     * @return array{id: string, name: string, kind: DebtKind, currency: string, comment: string|null, shared?: bool, is_new: bool|null, ended_from: string|null, moved: array{to_id?: string, to_name: string, from: string}|null, left: MoneyResource, counted_from: string|null, next_payment: array{month: string, amount: MoneyResource, interval: PaymentInterval}|null, next_due: string|null, minimums: MoneyResource|null, is_over: bool, in_use: bool, without_purchases: bool, lowest_payment: MoneyResource|null, forecast: PersonalDebtForecastResource, payable?: list<PersonalDebtPayableResource>, category_id?: int|null, balances: list<array{id: string, month: string, amount: MoneyResource, borrowed: MoneyResource}>, rates: list<array{id: string, from: string, percent: string, fee: MoneyResource}>, plans: list<array{id: string, from: string, way: PaymentWay, amount: MoneyResource, lowest_percent: string|null, interval: PaymentInterval, due_from: string, purchases: MoneyResource}>, loans: list<PersonalDebtLoanResource>, moves?: list<array{month: string, debts: list<array{id: string, name: string}>, loan_ids: list<string>}>, months: list<array{month: string, owed: MoneyResource, interest: MoneyResource, fee: MoneyResource, due: bool, planned: MoneyResource, paid: MoneyResource, left: MoneyResource, loans?: list<array{id: string, owed: MoneyResource, interest: MoneyResource, paid: MoneyResource, left: MoneyResource}>, overpaid?: MoneyResource}>, next_from: string|null}
     */
    public function toArray(Request $request): array
    {
        $view = $this->resource;
        $debt = $view->debt;
        $nextFrom = $view->nextFrom();
        $isCollected = $debt->kind === DebtKind::Collected;
        $money = fn (int $minor): MoneyResource => MoneyResource::make($view->money($minor));

        return [
            ...PersonalDebtSummaryResource::make($view)->toArray($request),
            /** What was owed before the payment of `month`, without interest not yet paid, as it was entered; the earliest first. The latest is what counts. Empty for a collected debt, whose loans have them. */
            'balances' => array_values($debt->balances->map(fn (PersonalDebtBalance $balance): array => [
                'id' => $balance->id,
                'month' => MonthKey::format($balance->month),
                'amount' => $money($balance->balance_minor),
                /** How much of it was told to be new borrowing; 0 for none. Only the history goes by it. */
                'borrowed' => $money($balance->borrowed_minor),
            ])->all()),
            /** The yearly interest in percent and the fee of each payment, each in force from `from` until the next; the earliest first. Nothing can be entered before the month of the first. Empty for a collected debt, whose loans have `terms`. */
            'rates' => array_values($debt->rates->map(fn (PersonalDebtRate $rate): array => [
                'id' => $rate->id,
                'from' => MonthKey::format($rate->valid_from),
                'percent' => $rate->percent,
                'fee' => $money($rate->fee_minor),
            ])->all()),
            /** How it is paid, each in force from `from` until the next; the earliest first. `amount` is each payment with the `way` `same`, the amortisation with `straight`, the least that is paid with `lowest` and 0 with `full` and with `minimum`, where the minimums of the loans of a collected debt are paid. It is due in `due_from` and every `interval` after it. `purchases` is what is expected to be bought on a card each month. */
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
            /** The loans of a collected debt, in the order they were added, those that are cleared too; empty for any other. How a payment is divided among them is calculated: the interest of all, then the rest of each minimum, then the highest interest first. The lender may divide it in another way: say so. */
            'loans' => array_map(fn (LoanView $loan): PersonalDebtLoanResource => new PersonalDebtLoanResource($loan), $view->loans()),
            /** The debts that moved into a collected one, by month, with the ids of the loans that came with them: undoing the move of a month brings the debts back and deletes those loans. Only told to the owner. */
            ...($view->isOwn ? ['moves' => array_map(fn (array $move): array => [
                'month' => MonthKey::format($move['month']),
                'debts' => array_map(fn (PersonalDebt $moved): array => ['id' => $moved->id, 'name' => $moved->name], $move['debts']),
                'loan_ids' => array_map(fn (DebtLoan $loan): string => $loan->id, $move['loans']),
            ], $view->moves())] : []),
            /** The debt month by month, at most 600 of them: `owed` before the payment, `planned` by the plan, `paid` what was really paid or else the plan, and `left` after it. `interest` and `fee` are what a payment covers, or adds to the debt when it is too small, and 0 when none is due; for a card they are added after the payment, with the new purchases, for the next bill. For a collected debt `loans` has the part of each loan that owes something in the month, `owed` before the payment too, which add up to the debt, and `overpaid`, when it is there, what was paid beyond all that was owed. */
            'months' => array_map(fn (DebtMonth $month): array => [
                'month' => MonthKey::format($month->month),
                'owed' => $money($month->owedMinor),
                'interest' => $money($month->interestMinor),
                'fee' => $money($month->feeMinor),
                'due' => $month->due,
                'planned' => $money($month->plannedMinor),
                'paid' => $money($month->paidMinor),
                'left' => $money($month->leftMinor),
                ...($isCollected ? ['loans' => array_map(fn (array $share): array => [
                    'id' => $share[0]->id,
                    'owed' => $money($share[1]->owedMinor),
                    'interest' => $money($share[1]->interestMinor),
                    'paid' => $money($share[1]->paidMinor),
                    'left' => $money($share[1]->leftMinor),
                ], $view->sharesIn($month->month))] : []),
                ...(($overpaid = $view->overpaidIn($month)) instanceof Money ? ['overpaid' => MoneyResource::make($overpaid)] : []),
            ], $view->months()),
            /** The first month not listed as `YYYY-MM`, when there are more than the response holds; ask again with `from` set to it. Null when everything is listed. */
            'next_from' => $nextFrom instanceof CarbonImmutable ? MonthKey::format($nextFrom) : null,
        ];
    }
}
