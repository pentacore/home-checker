<?php

declare(strict_types=1);

namespace App\Personal;

use App\Money\Money;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * The months a personal payment falls due. The price in force in a month is the one with the latest first month not after
 * it, and it is due every interval counted from that month, so a new price restarts the schedule. Nothing is due after the
 * last month. A month is any day in it.
 *
 * `movesSchedule` in `resources/js/lib/personal.ts` goes by the same rule.
 */
final readonly class PaymentSchedule
{
    /** @var list<PaymentPrice> the earliest first month first */
    private array $prices;

    private ?CarbonImmutable $lastMonth;

    /**
     * @param  list<PaymentPrice>  $prices  in any order, no two from the same month
     */
    public function __construct(#[SensitiveParameter] array $prices, ?CarbonImmutable $lastMonth)
    {
        usort($prices, fn (PaymentPrice $a, PaymentPrice $b): int => $a->from <=> $b->from);

        $this->prices = $prices;
        $this->lastMonth = $lastMonth?->startOfMonth();
    }

    /**
     * What of an amount falls on one month when it is paid by the interval, rounded half up to the minor unit. A payment
     * made once falls on its month as a whole.
     */
    public static function monthlyPart(#[SensitiveParameter] Money $amount, PaymentInterval $interval): Money
    {
        $months = $interval->months() ?? 1;

        // Adding half the divisor before the truncating division rounds half up, as no amount here is negative.
        return Money::of((int) bcdiv(bcadd((string) $amount->minor, (string) intdiv($months, 2), 0), (string) $months, 0), $amount->currency);
    }

    /**
     * The price that is paid in the month; null when nothing is due then.
     */
    public function dueIn(CarbonImmutable $month): ?PaymentPrice
    {
        $month = $month->startOfMonth();
        [$price, $due] = $this->latestDue($month) ?? [null, null];

        return $due?->equalTo($month) === true ? $price : null;
    }

    /**
     * The price of the latest payment due up to the month, while that payment's interval still covers the month.
     */
    public function coveringIn(CarbonImmutable $month): ?PaymentPrice
    {
        $month = $month->startOfMonth();
        [$price, $due] = $this->latestDue($month) ?? [null, null];

        if ($price === null) {
            return null;
        }

        return $month < $due->addMonths($price->interval->months() ?? 1) ? $price : null;
    }

    /**
     * The first month from the given one, itself included, in which a payment is due.
     */
    public function nextDue(CarbonImmutable $from): ?CarbonImmutable
    {
        $from = $from->startOfMonth();

        foreach ($this->prices as $index => $price) {
            $months = $price->interval->months();
            $due = $price->from;

            if ($months !== null && $from > $due) {
                $due = $due->addMonths(intdiv($this->monthsBetween($due, $from) + $months - 1, $months) * $months);
            }

            $next = $this->prices[$index + 1] ?? null;

            if ($due < $from || ($next !== null && $due >= $next->from)) {
                continue;
            }

            // The months only get later, so one past the last month ends the search.
            return $this->lastMonth !== null && $due > $this->lastMonth ? null : $due;
        }

        return null;
    }

    /**
     * The last month in which a payment is due; null without a last month, or with one before the first payment.
     */
    public function lastDue(): ?CarbonImmutable
    {
        if ($this->lastMonth === null) {
            return null;
        }

        return $this->latestDue($this->lastMonth)[1] ?? null;
    }

    /**
     * The latest due month not after the given first day of a month, with the price paid then.
     *
     * @return array{PaymentPrice, CarbonImmutable}|null
     */
    private function latestDue(CarbonImmutable $month): ?array
    {
        if ($this->lastMonth !== null && $month > $this->lastMonth) {
            $month = $this->lastMonth;
        }

        $price = array_find(array_reverse($this->prices), fn (PaymentPrice $price): bool => $price->from <= $month);

        if ($price === null) {
            return null;
        }

        $months = $price->interval->months();
        $passed = $months === null ? 0 : intdiv($this->monthsBetween($price->from, $month), $months) * $months;

        return [$price, $price->from->addMonths($passed)];
    }

    /**
     * The whole months from one first day of a month to a later one.
     */
    private function monthsBetween(CarbonImmutable $from, CarbonImmutable $to): int
    {
        return ($to->year - $from->year) * 12 + $to->month - $from->month;
    }
}
