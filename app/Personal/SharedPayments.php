<?php

declare(strict_types=1);

namespace App\Personal;

use App\Currency\CurrencyConverter;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * What those see whom a person shares picked payments with: the payments with `shared` on, as they are planned.
 *
 * It reads the payments and never the months, so what was really paid, a note of a month or a line of its own cannot show.
 * Nothing in the answer tells that there is more: no id, count or order number, and the sum is of these payments alone.
 *
 * It does not ask who is looking: that is for `PersonalAccess`.
 */
final class SharedPayments
{
    /**
     * `amount`, `interval`, `next_month` and `last_payment` are those of `PersonalPaymentView`.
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
        $payments = [];
        $sum = Money::zero($base);

        foreach ($owner->personalPayments()->where('shared', true)->with('prices')->orderBy('id')->get() as $payment) {
            $view = PersonalPaymentView::of($payment);

            if (! $view instanceof PersonalPaymentView) {
                continue;
            }

            $price = $view->price;
            $payments[] = [
                'name' => $payment->name,
                'amount' => $price->amount,
                'interval' => $price->interval,
                'next_month' => $view->nextMonth,
                'last_payment' => $view->lastPayment,
                'comment' => $payment->comment,
            ];

            if ($view->nextMonth?->equalTo($month) === true) {
                $counted = $price->amount->currency === $base ? $price->amount : $rates->convert($price->amount, $base, $month)?->converted;
                $sum = $counted instanceof Money ? $sum?->plus($counted) : null;
            }
        }

        return ['payments' => $payments, 'sum' => $sum];
    }
}
