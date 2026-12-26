<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Models\User;
use App\Money\Money;
use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use SensitiveParameter;

/**
 * A debt as it is shown, by its forecast today. What is left and what is still to come are counted from the first month without
 * a payment: the present one until its payment is entered or its month closed.
 */
final readonly class DebtView
{
    /** The most months listed in a response, as in the projection of the mortgage. */
    public const int MAX_MONTHS = 600;

    public DebtForecast $forecast;

    private CarbonImmutable $month;

    /**
     * @param  bool  $isOwn  whether the owner looks; anyone else is not told whether the debt is shown to others
     * @param  CarbonImmutable|null  $from  the first month to list; null for the first of the debt
     * @param  bool  $tellsCategory  false for someone who may not know that there are any
     */
    private function __construct(private DebtForecasts $forecasts, #[SensitiveParameter] public PersonalDebt $debt, public bool $isOwn, private ?CarbonImmutable $from, public bool $tellsCategory)
    {
        $this->forecast = $forecasts->of($debt);
        $this->month = CarbonImmutable::now()->startOfMonth();
    }

    public static function of(DebtForecasts $forecasts, #[SensitiveParameter] PersonalDebt $debt, bool $isOwn = true, bool $tellsCategory = true): self
    {
        return new self($forecasts, $debt, $isOwn, null, $tellsCategory);
    }

    /**
     * One debt of a person as it is stored now.
     *
     * @throws ModelNotFoundException when they have no such debt
     */
    public static function find(User $owner, string $id, bool $isOwn = true, ?CarbonImmutable $from = null, bool $tellsCategory = true): self
    {
        $forecasts = DebtForecasts::for($owner);
        $debt = array_find($forecasts->debts(), fn (PersonalDebt $debt): bool => $debt->id === $id);

        return new self($forecasts, $debt ?? throw new ModelNotFoundException()->setModel(PersonalDebt::class), $isOwn, $from, $tellsCategory);
    }

    /**
     * What is owed before the first payment still to come, without interest not yet paid. A loan of a collected debt that starts
     * after that month counts with its first balance, as a debt entered to start later does.
     */
    public function left(): Money
    {
        $next = $this->forecast->nextUnpaid();

        // With no month to come it is what the last one left, as on a card that ended with something owed.
        return $this->money($next instanceof DebtMonth ? $next->owedMinor + $this->startingAfter($next->month) : $this->forecast->after12()['owed']);
    }

    /**
     * The next payment there is something to pay in; the next due month when there is none, as on a card with no bill.
     */
    public function nextPayment(): ?DebtMonth
    {
        $next = $this->forecast->nextUnpaid();

        return $next instanceof DebtMonth ? $this->paymentFrom($next->month) : null;
    }

    /**
     * The next month without a payment in which one falls due.
     */
    public function nextDue(): ?DebtMonth
    {
        $next = $this->forecast->nextUnpaid();

        return $next instanceof DebtMonth ? $this->dueFrom($next->month)[0] ?? null : null;
    }

    /**
     * The payment planned next, the present month included, whether or not it is made already: what is said to those who may
     * not know what was really paid.
     */
    public function plannedPayment(): ?DebtMonth
    {
        return $this->paymentFrom($this->month);
    }

    public function intervalIn(DebtMonth $month): PaymentInterval
    {
        return $this->debt->planIn($month->month)->interval;
    }

    /**
     * Whether nothing more is to be paid: a card once it has ended, and any other debt once its last payment is in a month that
     * has passed, or a balance of 0 was entered. An ended card that owes something is not. One that moves into another is from
     * when that is entered, as the other one is counted with all that is owed.
     */
    public function isOver(): bool
    {
        if ($this->debt->isMoved()) {
            return true;
        }

        if ($this->forecast->outcome !== DebtOutcome::PaidOff) {
            return false;
        }

        if ($this->debt->kind->isCard()) {
            return $this->hasEnded();
        }

        $entered = $this->debt->balances->last();

        return ($entered?->balance_minor === 0 && $entered->month <= $this->month)
            || $this->forecast->payoffMonth()?->lessThan($this->month) === true;
    }

    /**
     * Whether it is a card that is used on and on: in the end paid in full or with new purchases, so that it has no last payment.
     * One that moves into another debt is not.
     */
    public function isInUse(): bool
    {
        $last = $this->debt->plans->last();

        return $last instanceof PersonalDebtPlan && self::isUsedOn($this->debt, $this->forecast, $last->way, $last->purchases_minor);
    }

    /**
     * The same of a debt with a forecast, and the way and the new purchases of the last plan in it, stored or only tried.
     */
    public static function isUsedOn(PersonalDebt $debt, #[SensitiveParameter] DebtForecast $forecast, PaymentWay $way, #[SensitiveParameter] int $purchasesMinor): bool
    {
        if (! $debt->kind->isCard() || $debt->ended_from instanceof CarbonImmutable || $debt->isMoved() || $forecast->outcome === DebtOutcome::Never) {
            return false;
        }

        return $forecast->outcome !== DebtOutcome::PaidOff || $way === PaymentWay::Full || $purchasesMinor > 0;
    }

    /**
     * Whether the forecast is counted without new purchases on a card, now or later, though it can still be used.
     */
    public function isWithoutPurchases(): bool
    {
        $now = $this->debt->planIn($this->month)->valid_from;

        return $this->debt->kind->isCard() && ! $this->hasEnded() && ! $this->debt->isMoved()
            && $this->debt->plans->contains(fn (PersonalDebtPlan $plan): bool => $plan->valid_from >= $now && $plan->purchases_minor === 0);
    }

    /**
     * The lowest payment that does pay off a debt that never is with the present one; null for any other, and when none does.
     * It takes many projections, so ask once.
     */
    public function lowestPayment(): ?Money
    {
        return $this->forecast->outcome === DebtOutcome::Never ? $this->forecasts->lowestPayment($this->debt) : null;
    }

    /**
     * The months to list, never more than `MAX_MONTHS`.
     *
     * @return list<DebtMonth>
     */
    public function months(): array
    {
        return array_slice($this->rows(), 0, self::MAX_MONTHS);
    }

    /**
     * The first month that is not listed; null when all are.
     */
    public function nextFrom(): ?CarbonImmutable
    {
        return ($this->rows()[self::MAX_MONTHS] ?? null)?->month;
    }

    public function money(#[SensitiveParameter] int $minor): Money
    {
        return Money::of($minor, $this->debt->currency);
    }

    /**
     * The first balances of the loans that start after a month; 0 for a debt that has no loans.
     */
    private function startingAfter(CarbonImmutable $month): int
    {
        $later = $this->debt->loans->filter(fn (DebtLoan $loan): bool => $loan->startsFrom() > $month);

        return array_sum($later->map(fn (DebtLoan $loan): int => $loan->balances->firstOrFail()->balance_minor)->all());
    }

    private function hasEnded(): bool
    {
        return $this->debt->ended_from instanceof CarbonImmutable && $this->debt->ended_from <= $this->month;
    }

    private function paymentFrom(CarbonImmutable $month): ?DebtMonth
    {
        $due = $this->dueFrom($month);

        return array_find($due, fn (DebtMonth $row): bool => $row->plannedMinor > 0) ?? $due[0] ?? null;
    }

    /**
     * @return list<DebtMonth>
     */
    private function dueFrom(CarbonImmutable $month): array
    {
        return array_values(array_filter($this->forecast->rows(), fn (DebtMonth $row): bool => $row->due && $row->month >= $month));
    }

    /**
     * @return list<DebtMonth>
     */
    private function rows(): array
    {
        return $this->from instanceof CarbonImmutable
            ? array_values(array_filter($this->forecast->rows(), fn (DebtMonth $row): bool => $row->month >= $this->from))
            : $this->forecast->rows();
    }
}
