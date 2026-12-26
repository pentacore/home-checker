<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\DebtKind;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtView;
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
     * @return array{id: string, name: string, kind: DebtKind, currency: string, comment: string|null, shared?: bool, ended_from: string|null, left: MoneyResource, counted_from: string|null, next_payment: array{month: string, amount: MoneyResource, interval: PaymentInterval}|null, next_due: string|null, is_over: bool, in_use: bool, without_purchases: bool, lowest_payment: MoneyResource|null, forecast: PersonalDebtForecastResource, category_id?: int|null}
     */
    public function toArray(Request $request): array
    {
        $view = $this->resource;
        $debt = $view->debt;
        $month = fn (?CarbonImmutable $month): ?string => $month instanceof CarbonImmutable ? MonthKey::format($month) : null;
        $next = $view->nextPayment();
        $lowest = $view->lowestPayment();

        return [
            'id' => $debt->id,
            'name' => $debt->name,
            /** `card` for a credit card, `student` for a student loan, `instalment` for something paid by instalments, `loan` for any other. */
            'kind' => $debt->kind,
            /** The currency of every amount of the debt. */
            'currency' => $debt->currency,
            'comment' => $debt->comment,
            /** Whether those the person shares picked payments with see its payment, without the balance; the last one is what was left. Only told to the owner. */
            ...($view->isOwn ? ['shared' => $debt->shared] : []),
            /** The first month a card is no longer used, as `YYYY-MM`; null while it is, and for any other debt. */
            'ended_from' => $month($debt->ended_from),
            /** What is owed before the payment of `counted_from`, without interest not yet paid. For a card the bill, which holds its interest. */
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
            /** Whether nothing more is to be paid: a card once it has ended, any other debt once its last payment has passed. False for an ended card that still owes something. */
            'is_over' => $view->isOver(),
            /** Whether it is a card that is used on and on, paid in full or with new purchases, so that it has no last payment. */
            'in_use' => $view->isInUse(),
            /** Whether it is a card counted without new purchases: say so with every figure to come, which is then too low if it is used. */
            'without_purchases' => $view->isWithoutPurchases(),
            /** When `outcome` is `never`, the lowest payment, the same each time, that does pay it off within 100 years; else null. */
            'lowest_payment' => $lowest instanceof Money ? MoneyResource::make($lowest) : null,
            /** A forecast at the rates and fees that are entered, not a promise. */
            'forecast' => PersonalDebtForecastResource::make(['forecast' => $view->forecast, 'currency' => $debt->currency]),
            /** What its payments go to, one of the household's categories; null for none. Left out for someone who does not see the owner's expenses. */
            ...($view->tellsCategory ? ['category_id' => $debt->category_id] : []),
        ];
    }
}
