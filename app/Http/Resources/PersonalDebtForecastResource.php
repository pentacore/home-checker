<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Costs\MonthKey;
use App\Money\Money;
use App\Personal\Debts\DebtForecast;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtOutcome;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Where a debt goes with the payments as they are, or as they are tried: a forecast at the rates and fees that are entered. What
 * is still to come is counted from the first month without a payment.
 *
 * @property array{forecast: DebtForecast, currency: string, in_use?: bool, months?: list<DebtMonth>} $resource
 */
final class PersonalDebtForecastResource extends JsonResource
{
    /**
     * @return array{outcome: DebtOutcome, payoff_month: string|null, payments: int|null, interest: MoneyResource|null, settles_at: MoneyResource|null, after_12_months: array{owed: MoneyResource, interest: MoneyResource}, in_use?: bool, months?: list<array{month: string, left: MoneyResource}>}
     */
    public function toArray(Request $request): array
    {
        $forecast = $this->resource['forecast'];
        $money = fn (int $minor): MoneyResource => MoneyResource::make(Money::of($minor, $this->resource['currency']));
        $payoff = $forecast->payoffMonth();
        $interest = $forecast->interest();
        $settlesAt = $forecast->settlesAt();
        $after = $forecast->after12();
        $inUse = $this->resource['in_use'] ?? null;
        $months = $this->resource['months'] ?? null;

        return [
            /** `paid_off` when it is paid off some time. `never` when these payments never pay it off within 100 years: say so, there is no month or sum of interest to give. For a card with new purchases, which never stays at zero, `settles` when the bill stops growing and `grows` when it does not. `moved` for a debt that is or will be part of a collected one: it goes on there, and has no last payment of its own. */
            'outcome' => $forecast->outcome,
            /** The month of the last payment as `YYYY-MM`; null unless `outcome` is `paid_off`. */
            'payoff_month' => $payoff instanceof CarbonImmutable ? MonthKey::format($payoff) : null,
            /** How many payments there are left; null unless `outcome` is `paid_off`. */
            'payments' => $forecast->payments(),
            /** The interest still to come; null unless `outcome` is `paid_off`. */
            'interest' => $interest === null ? null : $money($interest),
            /** What the bill of a card stays at with `settles`; null when it is still falling after 100 years, and with any other `outcome`. */
            'settles_at' => $settlesAt === null ? null : $money($settlesAt),
            /** What is owed twelve months on, and the interest until then: what to go by for a card in use. Nothing is owed on a debt that is `moved`. */
            'after_12_months' => ['owed' => $money($after['owed']), 'interest' => $money($after['interest'])],
            /** Only when a payment is tried: whether the debt is then a card in use, paid in full or with new purchases, for which the last payment and the interest say nothing. */
            ...($inUse === null ? [] : ['in_use' => $inUse]),
            /** Only when a payment is tried: what is left after the payment of each month still to come, at most 600 of them. */
            ...($months === null ? [] : ['months' => array_map(fn (DebtMonth $month): array => [
                'month' => MonthKey::format($month->month),
                'left' => $money($month->leftMinor),
            ], $months)]),
        ];
    }
}
