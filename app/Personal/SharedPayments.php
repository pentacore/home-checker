<?php

declare(strict_types=1);

namespace App\Personal;

use App\Currency\CurrencyConverter;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtView;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * What those see whom a person shares picked payments with: the payments with `shared` on, as they are planned, and the
 * payment of each debt with `shared` on until it is paid off.
 *
 * It never shows what was really paid, a note of a month or a line of its own. Nothing in the answer tells that there is more,
 * or which of them is a debt: no id, kind, count or order number, and the sum is of these payments alone. They are in the
 * order they were made, payments and debts together.
 *
 * It does not ask who is looking: that is for `PersonalAccess`.
 */
final class SharedPayments
{
    /**
     * `amount`, `interval`, `next_month` and `last_payment` are those of `PersonalPaymentView`. A debt gives the same of its next
     * planned payment, and no last one: that is a forecast, and would tell what is owed.
     *
     * `sum` is what is due this month, in the household's currency at the rate of the first day of the month as in the
     * owner's own; null when a rate is missing for one of these payments, or one is too large when converted.
     *
     * @return array{payments: list<array{name: string, amount: Money, interval: PaymentInterval, next_month: CarbonImmutable|null, last_payment: CarbonImmutable|null, comment: string|null}>, sum: Money|null}
     *
     * @throws ModelNotFoundException when the owner belongs to no household
     */
    public static function of(User $owner): array
    {
        $month = CarbonImmutable::now()->startOfMonth();
        $base = $owner->householdOrFail()->base_currency;
        $rates = new PersonalRates(resolve(CurrencyConverter::class));
        $shown = [...self::payments($owner), ...self::debts($owner)];
        // The ids are UUIDv7, which are in the order they were made in whichever table.
        ksort($shown, SORT_STRING);
        $sum = Money::zero($base);

        foreach ($shown as $payment) {
            if ($payment['next_month']?->equalTo($month) === true) {
                $counted = $rates->count($payment['amount'], $base, $month);
                $sum = $counted instanceof Money ? $sum?->plus($counted) : null;
            }
        }

        return ['payments' => array_values($shown), 'sum' => $sum];
    }

    /**
     * @return array<string, array{name: string, amount: Money, interval: PaymentInterval, next_month: CarbonImmutable|null, last_payment: CarbonImmutable|null, comment: string|null}> by id
     */
    private static function payments(User $owner): array
    {
        $payments = [];

        foreach ($owner->personalPayments()->where('shared', true)->with('prices')->get() as $payment) {
            $view = PersonalPaymentView::of($payment);

            if ($view instanceof PersonalPaymentView) {
                $payments[$payment->id] = [
                    'name' => $payment->name,
                    'amount' => $view->price->amount,
                    'interval' => $view->price->interval,
                    'next_month' => $view->nextMonth,
                    'last_payment' => $view->lastPayment,
                    'comment' => $payment->comment,
                ];
            }
        }

        return $payments;
    }

    /**
     * @return array<string, array{name: string, amount: Money, interval: PaymentInterval, next_month: CarbonImmutable, last_payment: null, comment: string|null}> by id
     */
    private static function debts(User $owner): array
    {
        $forecasts = DebtForecasts::for($owner);
        $debts = [];

        foreach ($forecasts->debts() as $debt) {
            $view = $debt->shared ? DebtView::of($forecasts, $debt) : null;
            // None is left when an extra payment has just cleared the debt. One that moves is still paid until then.
            $next = $view?->isOver() === false || ($view instanceof DebtView && $debt->isMoved()) ? $view->plannedPayment() : null;

            if ($next instanceof DebtMonth) {
                $debts[$debt->id] = [
                    'name' => $debt->name,
                    'amount' => $view->money($next->plannedMinor),
                    'interval' => $view->intervalIn($next),
                    'next_month' => $next->month,
                    'last_payment' => null,
                    'comment' => $debt->comment,
                ];
            }
        }

        return $debts;
    }
}
