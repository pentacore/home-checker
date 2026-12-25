<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The payments someone has picked to share, as they are planned (`SharedPayments`), and what they come to this month.
 *
 * @property array{payments: list<array{name: string, amount: Money, interval: PaymentInterval, next_month: CarbonImmutable|null, last_payment: CarbonImmutable|null, comment: string|null}>, sum: Money|null} $resource
 */
final class SharedPaymentsResource extends JsonResource
{
    /**
     * @return array{payments: list<array{name: string, amount: MoneyResource, interval: PaymentInterval, next_month: string|null, last_payment: string|null, comment: string|null}>, sum: MoneyResource|null}
     */
    public function toArray(Request $request): array
    {
        $month = fn (?CarbonImmutable $month): ?string => $month instanceof CarbonImmutable ? MonthKey::format($month) : null;

        return [
            'payments' => array_map(fn (array $payment): array => [
                'name' => $payment['name'],
                /** The amount of the next payment, or of the last one when nothing more is due. */
                'amount' => MoneyResource::make($payment['amount']),
                /** How often it is paid: `month`, `quarter`, `half_year`, `year` or `once`. */
                'interval' => $payment['interval'],
                /** The month of the next payment as `YYYY-MM`, the current one included; null when nothing more is due. */
                'next_month' => $month($payment['next_month']),
                /** The month of the last payment as `YYYY-MM`; null when there is no end. */
                'last_payment' => $month($payment['last_payment']),
                'comment' => $payment['comment'],
            ], $this->resource['payments']),
            /** What falls due this month among these payments, in the household's currency; null when an exchange rate cannot be had. */
            'sum' => $this->resource['sum'] instanceof Money ? MoneyResource::make($this->resource['sum']) : null,
        ];
    }
}
