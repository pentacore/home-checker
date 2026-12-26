<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\DebtPayable;
use App\Personal\PaymentDirection;
use App\Personal\PaymentInterval;
use App\Personal\PersonalLineView;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One line of a personal month.
 *
 * @property PersonalLineView $resource
 */
final class PersonalLineResource extends JsonResource
{
    /**
     * @return array{id: string|null, payment_id: string|null, name: string, comment: string|null, note: string|null, direction: PaymentDirection, interval: PaymentInterval, planned: MoneyResource, actual: MoneyResource|null, due: bool, counts: bool, base: MoneyResource|null, rate: string|null, rate_date: string|null, last_payment: string|null, debt_id: string|null, debt_left: MoneyResource|null, asks_for_bill: bool, debt_payable?: list<PersonalDebtPayableResource>|null, category_id?: int|null}
     */
    public function toArray(Request $request): array
    {
        $line = $this->resource;

        return [
            /** The stored line; null in a month that is not opened. */
            'id' => $line->id,
            /** The payment the line comes from; null for one that comes from a debt or was added to the month by itself. */
            'payment_id' => $line->paymentId,
            'name' => $line->name,
            /** The comment of the payment or debt. */
            'comment' => $line->comment,
            /** The note on this month alone. */
            'note' => $line->note,
            /** `out` for money the person pays, `in` for money they get. */
            'direction' => $line->direction,
            /** How often the payment is made: `month`, `quarter`, `half_year`, `year` or `once`. */
            'interval' => $line->interval,
            /** What was agreed. */
            'planned' => MoneyResource::make($line->planned),
            /** What was really paid, in the currency of the line or the household's; null when nothing was entered. */
            'actual' => $line->actual instanceof Money ? MoneyResource::make($line->actual) : null,
            /** Whether the payment falls due this month. False for a line that is kept for what was typed on it. */
            'due' => $line->due,
            /** Whether the line is in the figures of the month: it is due, or something was really paid. */
            'counts' => $line->counts(),
            /** What the line counts in the household's currency: the actual amount, else the planned one. Null when it does not count, and when it counts but no exchange rate can be had. */
            'base' => $line->base instanceof Money ? MoneyResource::make($line->base) : null,
            /** Units of the household's currency per unit of the amount's; null when nothing was converted. */
            'rate' => $line->rate,
            /** The day the rate belongs to, `Y-m-d`; null without one. */
            'rate_date' => $line->rateDate?->toDateString(),
            /** The last month the payment falls due as `YYYY-MM`; null when it has no end, and in a closed month. */
            'last_payment' => $line->lastPayment instanceof CarbonImmutable ? MonthKey::format($line->lastPayment) : null,
            /** The debt the line comes from; null for any other line. */
            'debt_id' => $line->debtId,
            /** What is owed on the debt after the payment, in its currency; null when that is not known, and for any other line. */
            'debt_left' => $line->debtLeft instanceof Money ? MoneyResource::make($line->debtLeft) : null,
            /** Whether the line is of a card without a balance for this month, so that it may count too little until the bill is entered as one. */
            'asks_for_bill' => $line->asksForBill,
            /** For the line of a debt in an open month, what can be entered as paid on the debt, as `payable` of the debt has it; null for any other line. Only told to the owner. */
            ...($line->isOwn ? ['debt_payable' => $line->debtPayable === null ? null : array_map(
                fn (DebtPayable $payable): PersonalDebtPayableResource => PersonalDebtPayableResource::make(['payable' => $payable, 'currency' => $line->planned->currency]),
                $line->debtPayable,
            )] : []),
            /** What the money goes to, one of the household's categories: that of the payment or debt today, or the line's own when it was added to the month by itself. Null for none. Left out for someone who does not see the owner's expenses. */
            ...($line->tellsCategory ? ['category_id' => $line->categoryId] : []),
        ];
    }
}
