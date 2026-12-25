<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\MonthStatus;
use App\Households\HouseholdPart;
use App\Households\HouseholdPartState;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use SensitiveParameter;

/**
 * Calculates one person's months that are not closed, and stores nothing. `for()` reads the payments and the pay, the same
 * few queries however many months follow; the household's part is given.
 *
 * A stored month is converted at the rate of its first day, as is one that could be opened, and a month to come at today's.
 * An amount is converted before it is divided into its monthly part.
 */
final readonly class MonthCalculator
{
    /**
     * @param  Collection<int, PersonalPayment>  $payments  In the order they were made, each with its prices.
     * @param  array<string, PaymentSchedule>  $schedules  By payment id.
     * @param  Collection<int, PersonalPay>  $pays
     * @param  Collection<int, MemberIncome>  $incomes
     */
    private function __construct(
        private Collection $payments,
        #[SensitiveParameter] private array $schedules,
        private Collection $pays,
        private Collection $incomes,
        private PersonalRates $rates,
    ) {}

    public static function for(User $owner, PersonalRates $rates): self
    {
        $payments = $owner->personalPayments()->with('prices')->orderBy('id')->get();

        return new self(
            $payments->toBase(),
            $payments->mapWithKeys(fn (PersonalPayment $payment): array => [$payment->id => $payment->schedule()])->all(),
            $owner->personalPays()->get()->toBase(),
            $owner->incomes()->get()->toBase(),
            $rates,
        );
    }

    /**
     * A month that is not stored, with a line for each payment due.
     */
    public function planned(CarbonImmutable $first, #[SensitiveParameter] string $baseCurrency, HouseholdPart $household): PersonalMonthView
    {
        $month = new PersonalMonth(['month' => $first, 'status' => MonthStatus::Planned, 'base_currency' => $baseCurrency]);
        $lines = [];

        foreach ($this->payments as $payment) {
            $price = $this->schedules[$payment->id]->dueIn($first);

            if ($price instanceof PaymentPrice) {
                $lines[] = PersonalMonthLine::forPayment($payment, $price, count($lines));
            }
        }

        return $this->calculate($month, $lines, $household);
    }

    /**
     * An open month, with the lines it has.
     */
    public function open(PersonalMonth $month, HouseholdPart $household): PersonalMonthView
    {
        return $this->calculate($month, array_values($month->lines->all()), $household);
    }

    /**
     * @param  list<PersonalMonthLine>  $lines
     */
    private function calculate(PersonalMonth $month, #[SensitiveParameter] array $lines, HouseholdPart $household): PersonalMonthView
    {
        $first = $month->month;
        $base = $month->base_currency;
        $day = $first->isFuture() ? CarbonImmutable::today() : $first;
        $pay = $this->payIn($month);

        $views = [];
        $left = [$pay->effective(), $household->state === HouseholdPartState::NoPart ? Money::zero($base) : $household->amount?->negate()];
        $spread = $left;
        $hasMoney = $pay->effective() instanceof Money;
        $withLine = [];

        foreach ($lines as $line) {
            if (! $line->counts()) {
                // Shown for its note alone: the figures are what they would be without it.
                $views[] = PersonalLineView::of($line, null, null, null, $this->lastPaymentOf($line));

                continue;
            }

            $amount = $line->effective();
            // An amount in the household's currency needs no rate.
            $conversion = $amount->currency === $base ? null : $this->rates->convert($amount, $base, $day);
            $counted = $amount->currency === $base ? $amount : $conversion?->converted;

            $views[] = PersonalLineView::of($line, $counted, $conversion?->rate, $conversion?->rateDate, $this->lastPaymentOf($line));
            $left[] = $this->signed($counted, $line->direction);
            $spread[] = $this->signed($this->monthlyPart($counted, $line->interval), $line->direction);
            $hasMoney = $hasMoney || ($line->direction === PaymentDirection::In && ! $amount->isZero());
            $withLine[$line->personal_payment_id ?? ''] = true;
        }

        // What covers the month without being due in it is only in the spread figure.
        foreach ($this->payments as $payment) {
            $price = isset($withLine[$payment->id]) ? null : $this->schedules[$payment->id]->coveringIn($first);

            if ($price instanceof PaymentPrice) {
                $counted = $price->amount->currency === $base ? $price->amount : $this->rates->convert($price->amount, $base, $day)?->converted;
                $spread[] = $this->signed($this->monthlyPart($counted, $price->interval), $payment->direction);
            }
        }

        // Without a pay, a month with other money in still has a figure. `unknownReasons` in `resources/js/lib/personal.ts` has
        // the same rule.
        if ($hasMoney && ! $pay->effective() instanceof Money) {
            $left[0] = $spread[0] = Money::zero($base);
        }

        return new PersonalMonthView($first, $month->status, $base, $pay, $household, $views, $this->sum($left), $this->sum($spread), householdChanged: false);
    }

    /**
     * The pay in force on the first day of the month: the person's own, else the income the household splits by.
     */
    private function payIn(PersonalMonth $month): PayLine
    {
        $first = $month->month->toDateString();
        $inForce = fn (PersonalPay|MemberIncome $pay): bool => $pay->valid_from->toDateString() <= $first;
        $own = $this->pays->filter($inForce)->sortByDesc('valid_from')->first();
        $income = $own instanceof PersonalPay ? null : $this->incomes->filter($inForce)->sortByDesc('valid_from')->first();

        return new PayLine(
            $own->amount ?? $income?->amount,
            $month->money($month->pay_actual_minor),
            match (true) {
                $own instanceof PersonalPay => PaySource::Own,
                $income instanceof MemberIncome => PaySource::Household,
                default => PaySource::None,
            },
        );
    }

    private function lastPaymentOf(PersonalMonthLine $line): ?CarbonImmutable
    {
        return $line->personal_payment_id === null ? null : ($this->schedules[$line->personal_payment_id] ?? null)?->lastDue();
    }

    private function monthlyPart(#[SensitiveParameter] ?Money $amount, PaymentInterval $interval): ?Money
    {
        return $amount instanceof Money ? PaymentSchedule::monthlyPart($amount, $interval) : null;
    }

    private function signed(#[SensitiveParameter] ?Money $amount, PaymentDirection $direction): ?Money
    {
        return $direction === PaymentDirection::In ? $amount : $amount?->negate();
    }

    /**
     * The sum of the parts; null when one of them is not known.
     *
     * @param  list<Money|null>  $parts  At least one.
     */
    private function sum(#[SensitiveParameter] array $parts): ?Money
    {
        $sum = array_shift($parts);

        foreach ($parts as $part) {
            if (! $sum instanceof Money || ! $part instanceof Money) {
                return null;
            }

            $sum = $sum->plus($part);
        }

        return $sum;
    }
}
