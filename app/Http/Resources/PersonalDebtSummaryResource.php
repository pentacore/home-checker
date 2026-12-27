<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtPayable;
use App\Personal\Debts\DebtView;
use App\Personal\Debts\PersonalDebt;
use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A debt in the list of someone's debts: what is left, the next payment and where it goes.
 *
 * @property DebtView $resource
 */
final class PersonalDebtSummaryResource extends JsonResource
{
    /**
     * @return array{id: string, name: string, kind: DebtKind, currency: string, comment: string|null, shared?: bool, is_new: bool|null, ended_from: string|null, moved: array{to_id?: string, to_name: string, from: string}|null, left: MoneyResource, counted_from: string|null, next_payment: array{month: string, amount: MoneyResource, interval: PaymentInterval}|null, next_due: string|null, minimums: MoneyResource|null, is_over: bool, in_use: bool, without_purchases: bool, lowest_payment: MoneyResource|null, forecast: PersonalDebtForecastResource, payable?: list<PersonalDebtPayableResource>, category_id?: int|null}
     */
    public function toArray(Request $request): array
    {
        $view = $this->resource;
        $debt = $view->debt;
        $month = fn (?CarbonImmutable $month): ?string => $month instanceof CarbonImmutable ? MonthKey::format($month) : null;
        $next = $view->nextPayment();
        $lowest = $view->lowestPayment();
        $minimums = $view->minimums();
        $movedTo = $view->movedTo();

        return [
            'id' => $debt->id,
            'name' => $debt->name,
            /** `card` for a credit card, `student` for a student loan, `instalment` for something paid by instalments, `loan` for any other, `collected` for several loans with one payment for all. */
            'kind' => $debt->kind,
            /** The currency of every amount of the debt. */
            'currency' => $debt->currency,
            'comment' => $debt->comment,
            /** Whether those the person shares picked payments with see its payment, without the balance; the last one is what was left. Only told to the owner. */
            ...($view->isOwn ? ['shared' => $debt->shared] : []),
            /** Whether it was taken in its first month, and not only followed from then: its history counts the first balance as new debt. Null for a collected debt, where each loan tells it. */
            'is_new' => $debt->kind === DebtKind::Collected ? null : $debt->is_new,
            /** The first month a card is no longer used, as `YYYY-MM`; null while it is, and for any other debt. */
            'ended_from' => $month($debt->ended_from),
            /** Set for a debt that is part of a collected one (`to_name`) from the month `from` on, as `YYYY-MM`, also when that month is still to come: from then on it makes no lines and `left` is 0. Before it, `left`, `counted_from` and `next_payment` are those of its next payment, or 0 and null once the last one is made, though `is_over` is true, while the other debt already counts the loans it became with their first balances. So never add the two: use `total_left` of the list. Null for any other. `to_id` is only told to the owner. */
            'moved' => $movedTo instanceof PersonalDebt && $debt->moved_from instanceof CarbonImmutable ? [
                ...($view->isOwn ? ['to_id' => $movedTo->id] : []),
                'to_name' => $movedTo->name,
                'from' => MonthKey::format($debt->moved_from),
            ] : null,
            /** What is owed before the payment of `counted_from`, without interest not yet paid. For a card the bill, which holds its interest. For a collected debt the sum of its loans, where one that starts after `counted_from` counts with its first balance: then it is more than `owed` of that month. For a debt that moves, see `moved`. */
            'left' => MoneyResource::make($view->left()),
            /** The first month without a payment as `YYYY-MM`: the current one until its payment is entered or its month closed. What is still to come is counted from it. Null when there is no such month. */
            'counted_from' => $month($view->forecast->nextUnpaid()?->month),
            /** The next payment, planned and not made; null when nothing more is to be paid. */
            'next_payment' => $next instanceof DebtMonth ? [
                'month' => MonthKey::format($next->month),
                'amount' => MoneyResource::make($view->money($next->plannedMinor)),
                /** How often it is paid: `month` or `quarter`. */
                'interval' => $view->intervalIn($next),
            ] : null,
            /** The next month already due as `YYYY-MM`, whatever is to be paid then: give it as `due_from` of a new plan to keep the months it is paid in. Null when none is. */
            'next_due' => $month($view->nextDue()?->month),
            /** For a collected debt, what the minimums of its loans come to in `counted_from`: a fixed payment below it does not cover them, so say so. Null for any other debt, and when there is no such month. */
            'minimums' => $minimums instanceof Money ? MoneyResource::make($minimums) : null,
            /** Whether nothing more is to be paid: a card once it has ended, any other debt once its last payment has passed, a collected one once all its loans are cleared. False for an ended card that still owes something. True for a debt that is moved, from when the move is entered. */
            'is_over' => $view->isOver(),
            /** Whether it is a card that is used on and on, paid in full or with new purchases, so that it has no last payment. */
            'in_use' => $view->isInUse(),
            /** Whether it is a card counted without new purchases: say so with every figure to come, which is then too low if it is used. */
            'without_purchases' => $view->isWithoutPurchases(),
            /** When `outcome` is `never`, the lowest payment, the same each time, that does pay it off within 100 years; else null. */
            'lowest_payment' => $lowest instanceof Money ? MoneyResource::make($lowest) : null,
            /** A forecast at the rates and fees that are entered, not a promise. */
            'forecast' => PersonalDebtForecastResource::make(['forecast' => $view->forecast, 'currency' => $debt->currency]),
            /** The open months in which something can be entered as paid on it, the current one first and then the latest, each with the amounts to choose from. No month from that of its move on is among them. Empty when there is none. Only told to the owner. */
            ...($view->isOwn ? ['payable' => array_map(fn (DebtPayable $payable): PersonalDebtPayableResource => PersonalDebtPayableResource::make(['payable' => $payable, 'currency' => $debt->currency]), $view->payable())] : []),
            /** What its payments go to, one of the household's categories; null for none. Left out for someone who does not see the owner's expenses. */
            ...($view->tellsCategory ? ['category_id' => $debt->category_id] : []),
        ];
    }
}
