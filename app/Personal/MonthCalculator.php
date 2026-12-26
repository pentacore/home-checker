<?php

declare(strict_types=1);

namespace App\Personal;

use App\Costs\MonthStatus;
use App\Households\HouseholdPart;
use App\Households\HouseholdPartState;
use App\Households\MemberIncome;
use App\Models\User;
use App\Money\Money;
use App\Personal\Debts\DebtForecasts;
use App\Personal\Debts\DebtMonth;
use App\Personal\Debts\DebtPayable;
use App\Personal\Debts\PersonalDebt;
use App\Personal\Debts\PersonalDebtBalance;
use App\Personal\Expenses\SpendingOfMonth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use SensitiveParameter;

/**
 * Calculates one person's months that are not closed, and stores nothing. `for()` reads the payments, the debts and the pay,
 * the same few queries however many months follow; the household's part and what was spent are given. A debt is projected
 * once, and not before a month is calculated.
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
        private DebtForecasts $forecasts,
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
            DebtForecasts::for($owner),
            $rates,
        );
    }

    /**
     * A month that is not stored, with a line for each payment and debt due. A card's line of 0 says that nothing is known to be
     * owed on it, and is left out of a month to come.
     */
    public function planned(CarbonImmutable $first, #[SensitiveParameter] string $baseCurrency, HouseholdPart $household, SpendingOfMonth $spending): PersonalMonthView
    {
        $month = new PersonalMonth(['month' => $first, 'status' => MonthStatus::Planned, 'base_currency' => $baseCurrency]);
        $lines = [];

        foreach ($this->payments as $payment) {
            $price = $this->schedules[$payment->id]->dueIn($first);

            if ($price instanceof PaymentPrice) {
                $lines[] = PersonalMonthLine::forPayment($payment, $price, count($lines));
            }
        }

        foreach ($this->forecasts->debts() as $debt) {
            $due = $this->forecasts->lineIn($debt, $first);

            if ($due instanceof DebtMonth && ($due->plannedMinor > 0 || ! $first->isFuture())) {
                $lines[] = PersonalMonthLine::forDebt($debt, $due, count($lines));
            }
        }

        return $this->calculate($month, $lines, $household, $spending);
    }

    /**
     * An open month, with the lines it has.
     */
    public function open(PersonalMonth $month, HouseholdPart $household, SpendingOfMonth $spending): PersonalMonthView
    {
        return $this->calculate($month, array_values($month->lines->loadMissing(['payment', 'debt'])->all()), $household, $spending);
    }

    /**
     * Asks for every rate that `open()` needs for the month, without projecting the debts, so that none has to be fetched once
     * something is locked.
     */
    public function fetchRates(PersonalMonth $month): void
    {
        $counted = $month->lines->filter(fn (PersonalMonthLine $line): bool => $line->counts());
        $amounts = $counted->map(fn (PersonalMonthLine $line): Money => $line->effective())->all();
        $withLine = $counted->pluck('personal_payment_id')->all();
        $withDebtLine = $counted->where('due', true)->pluck('personal_debt_id')->all();

        foreach ($this->payments as $payment) {
            $price = in_array($payment->id, $withLine, true) ? null : $this->schedules[$payment->id]->coveringIn($month->month);
            $amounts[] = $price?->amount;
        }

        // Only a quarterly payment counts in a month without a line of it. What it then comes to takes a projection to know, so
        // the rate is asked for though it may be nothing.
        foreach ($this->forecasts->debts() as $debt) {
            $mayCover = $debt->plans->contains('interval', PaymentInterval::Quarter) && ! in_array($debt->id, $withDebtLine, true);
            $amounts[] = $mayCover ? Money::of(1, $debt->currency) : null;
        }

        foreach (array_filter($amounts) as $amount) {
            if (PersonalRates::isNeededFor($amount, $month->base_currency)) {
                $this->rates->convert($amount, $month->base_currency, self::rateDay($month->month));
            }
        }
    }

    /**
     * @param  list<PersonalMonthLine>  $lines
     */
    private function calculate(PersonalMonth $month, #[SensitiveParameter] array $lines, HouseholdPart $household, SpendingOfMonth $spending): PersonalMonthView
    {
        $first = $month->month;
        $base = $month->base_currency;
        $day = self::rateDay($first);
        $pay = $this->payIn($month);

        $views = [];
        [$expenses, $moves] = [Money::of($spending->expensesMinor, $base), Money::of($spending->movesMinor, $base)];
        $left = [$pay->effective(), $household->state === HouseholdPartState::NoPart ? Money::zero($base) : $household->amount?->negate(), $expenses->negate(), $moves];
        $spread = $left;
        $hasMoney = $pay->effective() instanceof Money;
        $withLine = [];
        $unknownDebts = [];

        foreach ($lines as $line) {
            if (! $line->counts()) {
                // Shown for its note alone: the figures are what they would be without it.
                $views[] = PersonalLineView::of($line, null, null, null, $this->lastPaymentOf($line), ...$this->debtOf($line, $month));

                continue;
            }

            $amount = $line->effective();
            $conversion = PersonalRates::isNeededFor($amount, $base) ? $this->rates->convert($amount, $base, $day) : null;
            $counted = $this->rates->count($amount, $base, $day);

            $views[] = PersonalLineView::of($line, $counted, $conversion?->rate, $conversion?->rateDate, $this->lastPaymentOf($line), ...$this->debtOf($line, $month));
            $left[] = $this->signed($counted, $line->direction);
            $spread[] = $this->signed($this->monthlyPart($counted, $line->interval), $line->direction);
            $hasMoney = $hasMoney || ($line->direction === PaymentDirection::In && ! $amount->isZero());

            // An extra payment of a debt counts beside the monthly part of the ordinary one.
            if ($line->personal_debt_id === null || $line->due) {
                $withLine[$line->personal_payment_id ?? $line->personal_debt_id ?? ''] = true;
            }
        }

        // What covers the month without being due in it is only in the spread figure.
        foreach ($this->payments as $payment) {
            $price = isset($withLine[$payment->id]) ? null : $this->schedules[$payment->id]->coveringIn($first);

            if ($price instanceof PaymentPrice) {
                $counted = $this->rates->count($price->amount, $base, $day);
                $spread[] = $this->signed($this->monthlyPart($counted, $price->interval), $payment->direction);
            }
        }

        foreach ($this->forecasts->debts() as $debt) {
            if ($this->forecasts->isUnknownIn($debt, $first)) {
                $left[] = $spread[] = null;
                $unknownDebts[] = $debt->id;
            }

            [$amount, $plan] = isset($withLine[$debt->id]) ? [null, null] : $this->forecasts->coveringIn($debt, $first) ?? [null, null];

            if ($amount !== null) {
                $spread[] = $this->monthlyPart($this->rates->count($amount, $base, $day), $plan->interval)?->negate();
            }
        }

        // Without a pay, a month with other money in still has a figure. A loan or a repayment of the ledger is no such money: someone
        // else can enter it, and the figure would look like a whole one. `unknownReasons` in `resources/js/lib/personal.ts` has
        // the same rule.
        if ($hasMoney && ! $pay->effective() instanceof Money) {
            $left[0] = $spread[0] = Money::zero($base);
        }

        return new PersonalMonthView(
            $first,
            $month->status,
            $base,
            $pay,
            $household,
            $views,
            $this->sum($left),
            $this->sum($spread),
            householdChanged: false,
            expenses: $expenses,
            moves: $moves,
            movesOut: Money::of($spending->movesOutMinor, $base),
            upcoming: Money::of($spending->upcomingMinor, $base),
            onCard: Money::of($spending->onCardMinor, $base),
            ledgerChange: null,
            alone: $spending->alone,
            countsLedger: $month->counts_ledger,
            cardsWithoutPurchases: $this->cardsWithoutPurchases($first),
            unknownDebts: $unknownDebts,
        );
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

    /**
     * The day a month is converted at.
     */
    public static function rateDay(CarbonImmutable $first): CarbonImmutable
    {
        return $first->isFuture() ? CarbonImmutable::today() : $first;
    }

    /**
     * What a line tells of its debt: what is left after the payment, whether the bill of a card is missing, and what can be chosen
     * as paid while the month is open.
     *
     * @return array{debtLeft?: Money|null, asksForBill?: bool, debtPayable?: list<DebtPayable>|null}
     */
    private function debtOf(PersonalMonthLine $line, PersonalMonth $month): array
    {
        $first = $month->month;
        $debt = $line->personal_debt_id === null ? null : array_find($this->forecasts->debts(), fn (PersonalDebt $debt): bool => $debt->id === $line->personal_debt_id);

        if ($debt === null) {
            return [];
        }

        $row = $this->forecasts->of($debt)->month($first);
        $hasBill = $debt->balances->contains(fn (PersonalDebtBalance $balance): bool => $balance->month->equalTo($first));

        return [
            'debtLeft' => $row instanceof DebtMonth ? Money::of($row->leftMinor, $debt->currency) : null,
            // Nobody has the bill of a month to come, and an ended card has no month.
            'asksForBill' => $row instanceof DebtMonth && $debt->kind->isCard() && ! $hasBill && ! $first->isFuture(),
            'debtPayable' => $month->status === MonthStatus::Open ? $this->forecasts->payable($debt) : null,
        ];
    }

    /**
     * The names of the cards in use in a month to come whose new purchases are not counted.
     *
     * @return list<string>
     */
    private function cardsWithoutPurchases(CarbonImmutable $first): array
    {
        if (! $first->isFuture()) {
            return [];
        }

        $cards = array_filter($this->forecasts->debts(), fn (PersonalDebt $debt): bool => $debt->kind->isCard()
            && $this->forecasts->lineIn($debt, $first) instanceof DebtMonth
            && $debt->planIn($first)->purchases_minor === 0);

        return array_values(array_map(fn (PersonalDebt $debt): string => $debt->name, $cards));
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
