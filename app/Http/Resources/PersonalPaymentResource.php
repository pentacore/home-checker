<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Personal\PaymentDirection;
use App\Personal\PaymentInterval;
use App\Personal\PersonalPaymentPrice;
use App\Personal\PersonalPaymentView;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A payment or an extra income, as its owner sees it.
 *
 * @property PersonalPaymentView $resource
 */
final class PersonalPaymentResource extends JsonResource
{
    /**
     * @return array{id: string, name: string, direction: PaymentDirection, comment: string|null, shared: bool, amount: MoneyResource, interval: PaymentInterval, next_month: string|null, last_month: string|null, last_payment: string|null, prices: list<array{id: string, from: string, amount: MoneyResource, interval: PaymentInterval}>, category_id?: int|null}
     */
    public function toArray(Request $request): array
    {
        $view = $this->resource;
        $payment = $view->payment;
        $month = fn (?CarbonImmutable $month): ?string => $month instanceof CarbonImmutable ? MonthKey::format($month) : null;

        return [
            'id' => $payment->id,
            'name' => $payment->name,
            /** `out` for money the person pays, `in` for money they get. */
            'direction' => $payment->direction,
            'comment' => $payment->comment,
            /** Whether those the person shares picked payments with see this one. */
            'shared' => $payment->shared,
            /** The amount of the next payment, or of the last one when nothing more is due. */
            'amount' => MoneyResource::make($view->price->amount),
            /** How often it is paid at that price: `month`, `quarter`, `half_year`, `year` or `once`. */
            'interval' => $view->price->interval,
            /** The month of the next payment as `YYYY-MM`, the current one included; null when nothing more is due. */
            'next_month' => $month($view->nextMonth),
            /** The last month a payment can fall due as `YYYY-MM`, as it was entered; null when there is no end. */
            'last_month' => $month($payment->last_month),
            /** The month of the last payment that falls due up to `last_month`; null when there is no end. */
            'last_payment' => $month($view->lastPayment),
            /** Every price, the earliest first, each in force from `from` until the next. One that starts after `last_month` is kept and never used. */
            'prices' => array_values($payment->prices->map(fn (PersonalPaymentPrice $price): array => [
                'id' => $price->id,
                'from' => MonthKey::format($price->valid_from),
                'amount' => MoneyResource::make($price->amount),
                'interval' => $price->interval,
            ])->all()),
            /** What the money goes to, one of the household's categories; null for none. Left out for someone who does not see the owner's expenses. */
            ...($view->tellsCategory ? ['category_id' => $payment->category_id] : []),
        ];
    }
}
