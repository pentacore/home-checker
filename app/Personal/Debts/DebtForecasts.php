<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Costs\MonthStatus;
use App\Models\User;
use App\Money\Money;
use App\Personal\PersonalMonth;
use App\Personal\PersonalMonthLine;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use SensitiveParameter;

/**
 * The debts of one person with their forecasts, as everything was stored when `for()` read it. The queries are the same few
 * however many debts and months there are, and each debt is projected once, when it is first asked for.
 *
 * What was paid in a month is what its line counts: the actual amount, and in a closed month without one the planned amount,
 * or nothing when the debt was not due. An open month without an actual amount goes by the plan.
 */
final class DebtForecasts
{
    /** @var array<string, DebtForecast> by debt id */
    private array $forecasts = [];

    /** @var array<string, CollectedForecast> by the id of a collected debt */
    private array $loans = [];

    /** @var array<string, list<DebtPayable>> by debt id */
    private array $payable = [];

    /**
     * @param  list<PersonalDebt>  $debts
     * @param  array<string, array<string, int>>  $paid  by debt id and month (`Y-m`)
     * @param  array<string, array<string, int>>  $planned  the same: what its line has as planned, 0 when the debt was not due
     * @param  list<string>  $closedMonths  as `Y-m`
     * @param  list<CarbonImmutable>  $openMonths  the present one first, then the latest
     * @param  array<string, array<string, PersonalMonthLine>>  $openLines  those of the open months, by debt id and month (`Y-m`)
     */
    private function __construct(
        #[SensitiveParameter] private readonly array $debts,
        #[SensitiveParameter] private readonly array $paid,
        #[SensitiveParameter] private readonly array $planned,
        #[SensitiveParameter] private readonly array $closedMonths,
        #[SensitiveParameter] private readonly array $openMonths,
        #[SensitiveParameter] private readonly array $openLines,
        public readonly CarbonImmutable $now,
    ) {}

    public static function for(User $owner): self
    {
        $debts = $owner->personalDebts()->with(['balances', 'rates', 'plans', 'loans.balances', 'loans.terms'])->orderBy('id')->get();
        $lines = PersonalMonthLine::query()->whereIn('personal_debt_id', $debts->modelKeys())->get();
        // Read after the lines, so that the month of each is among them.
        $months = $owner->personalMonths()->orderByDesc('month')->get()->keyBy('id');
        $now = CarbonImmutable::now();
        $paid = [];
        $planned = [];
        $openLines = [];

        foreach ($lines as $line) {
            $month = $months[$line->personal_month_id];
            $key = $month->month->format('Y-m');
            // One that is not due keeps an amount that is only shown: what is paid then is extra.
            $planned[$line->personal_debt_id ?? ''][$key] = $line->due ? $line->planned_minor : 0;

            if ($line->actual_minor !== null || $month->status === MonthStatus::Closed) {
                $paid[$line->personal_debt_id ?? ''][$key] = $line->counts() ? $line->effective()->minor : 0;
            }

            if ($month->status === MonthStatus::Open) {
                $openLines[$line->personal_debt_id ?? ''][$key] = $line;
            }
        }

        $open = $months->where('status', MonthStatus::Open)->map(fn (PersonalMonth $month): CarbonImmutable => $month->month);
        [$present, $others] = $open->partition(fn (CarbonImmutable $month): bool => $month->isSameMonth($now));

        $closed = $months->where('status', MonthStatus::Closed)->map(fn (PersonalMonth $month): string => $month->month->format('Y-m'));

        return new self(array_values($debts->all()), $paid, $planned, array_values($closed->all()), [...$present->values(), ...$others->values()], $openLines, $now);
    }

    /**
     * @return list<PersonalDebt> in the order they were made, each with its balances, rates, plans and loans
     */
    public function debts(): array
    {
        return $this->debts;
    }

    /**
     * What was paid on a debt in the months in which that is known: something was entered, or a line was closed.
     *
     * @return array<string, int> by month (`Y-m`), in any order
     */
    public function paidOn(PersonalDebt $debt): array
    {
        return $this->paid[$debt->id] ?? [];
    }

    /**
     * What was to be paid on a debt in the months it has a line in, as a closed one froze it.
     *
     * @return array<string, int> by month (`Y-m`), in any order
     */
    public function plannedOn(PersonalDebt $debt): array
    {
        return $this->planned[$debt->id] ?? [];
    }

    /**
     * Whether the person has closed the month, with or without a line of any debt.
     */
    public function isClosed(CarbonImmutable $month): bool
    {
        return in_array($month->format('Y-m'), $this->closedMonths, true);
    }

    /**
     * What was owed on a debt before it was followed, which only its history asks for. Those of all debts are read at once, the
     * first time.
     *
     * @return array<string, int> by month (`Y-m`), the earliest first
     */
    public function olderBalancesOf(PersonalDebt $debt): array
    {
        new Collection($this->debts)->loadMissing('olderBalances');

        return $this->stored($debt)->olderBalances->mapWithKeys(fn (OlderBalance $balance): array => [$balance->month->format('Y-m') => $balance->balance_minor])->all();
    }

    /**
     * The forecast of one of the debts, by what is stored about it and not by the model given.
     */
    public function of(PersonalDebt $debt): DebtForecast
    {
        return $this->forecasts[$debt->id] ??= $this->isCollected($debt) ? $this->loans($debt)->whole : DebtProjector::project($this->termsOf($debt), $this->now);
    }

    /**
     * The forecast of a debt that is not collected as it would be if its move was undone.
     */
    public function withoutMove(PersonalDebt $debt): DebtForecast
    {
        return DebtProjector::project($this->termsOf($debt)->withoutMove(), $this->now);
    }

    /**
     * The forecast of a collected debt with that of each of its loans; `of()` is the whole of it.
     */
    public function loans(PersonalDebt $debt): CollectedForecast
    {
        return $this->loans[$debt->id] ??= CollectedProjector::project($this->collectedTermsOf($debt), $this->now);
    }

    /**
     * The forecast as it would be with this plan in place of one from the same month and of every later one.
     */
    public function tried(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan): DebtForecast
    {
        return $this->isCollected($debt)
            ? $this->triedLoans($debt, $plan)->whole
            : DebtProjector::project($this->termsOf($debt)->withPlan($plan, dropLater: true), $this->now);
    }

    /**
     * The same of a collected debt, with each of its loans.
     */
    public function triedLoans(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan): CollectedForecast
    {
        return CollectedProjector::project($this->collectedTermsOf($debt)->withPlan($plan, dropLater: true), $this->now);
    }

    /**
     * The loans of a collected debt that owe something in a month from the given one on that is paid by the minimums, and have
     * none then.
     *
     * @return list<string> their ids
     */
    public function loansWithoutMinimum(PersonalDebt $debt, CarbonImmutable $from): array
    {
        return $this->collectedTermsOf($debt)->loansWithoutMinimum($this->loans($debt), $from);
    }

    /**
     * The same with a plan, from its month on.
     *
     * @param  CollectedForecast  $tried  what `triedLoans()` gave for the plan
     * @return list<string> their ids
     */
    public function triedLoansWithoutMinimum(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan, #[SensitiveParameter] CollectedForecast $tried): array
    {
        return $this->collectedTermsOf($debt)->withPlan($plan, dropLater: true)->loansWithoutMinimum($tried, $plan->from);
    }

    /**
     * The lowest payment that pays the debt off, as `lowestPayment()` of its projector. It takes many projections.
     */
    public function lowestPayment(PersonalDebt $debt): ?Money
    {
        $minor = $this->isCollected($debt)
            ? CollectedProjector::lowestPayment($this->collectedTermsOf($debt), $this->now)
            : DebtProjector::lowestPayment($this->termsOf($debt), $this->now);

        return $minor === null ? null : Money::of($minor, $debt->currency);
    }

    /**
     * What a month counts of the debt: what was paid, else what is planned; null when there is nothing of it then.
     */
    public function countedIn(PersonalDebt $debt, CarbonImmutable $month): ?Money
    {
        // Not `paidMinor`, which is never more than what was owed.
        $counted = $this->paid[$debt->id][$month->format('Y-m')] ?? $this->of($debt)->month($month)?->plannedMinor;

        return $counted === null ? null : Money::of($counted, $debt->currency);
    }

    /**
     * What can be chosen as paid on the debt in each open month in which there is anything of it, the present month first and
     * then the latest.
     *
     * @return list<DebtPayable>
     */
    public function payable(PersonalDebt $debt): array
    {
        return $this->payable[$debt->id] ??= $this->payableOf($debt);
    }

    /**
     * The month of the debt when it makes a line then: a payment is due, or it is a card in use, whatever is owed on it.
     */
    public function lineIn(PersonalDebt $debt, CarbonImmutable $month): ?DebtMonth
    {
        $row = $this->of($debt)->month($month);

        return $row instanceof DebtMonth && ($row->due || $debt->kind->isCard()) ? $row : null;
    }

    /**
     * What the latest due month up to the given one counts, while its interval still covers it, and that interval's plan.
     *
     * @return array{Money, PersonalDebtPlan}|null
     */
    public function coveringIn(PersonalDebt $debt, CarbonImmutable $month): ?array
    {
        $row = $this->of($debt)->coveringIn($month);
        $counted = $row instanceof DebtMonth ? $this->countedIn($debt, $row->month) : null;

        return $row instanceof DebtMonth && $counted instanceof Money ? [$counted, $this->stored($debt)->planIn($row->month)] : null;
    }

    /**
     * Whether the debt grew past what can be counted before the month, so that nothing is known of its payment then.
     */
    public function isUnknownIn(PersonalDebt $debt, CarbonImmutable $month): bool
    {
        // Nothing is owed on a card that is ended, nor on a debt that moved.
        if (array_any([$debt->ended_from, $debt->moved_from], fn (?CarbonImmutable $end): bool => $end instanceof CarbonImmutable && $month >= $end)) {
            return false;
        }

        $forecast = $this->of($debt);
        $last = array_last($forecast->rows());

        return $last instanceof DebtMonth && $month > $last->month && $forecast->outcome !== DebtOutcome::PaidOff;
    }

    /**
     * The first month in which nothing is known of the debt, as of `isUnknownIn()`; null when there is none. It stays unknown
     * after that, also when the debt has moved or ended since.
     */
    public function unknownFrom(PersonalDebt $debt): ?CarbonImmutable
    {
        $next = array_last($this->of($debt)->rows())?->month->addMonth();

        return $next instanceof CarbonImmutable && $this->isUnknownIn($debt, $next) ? $next : null;
    }

    /**
     * @return list<DebtPayable>
     */
    private function payableOf(PersonalDebt $debt): array
    {
        $payable = [];

        foreach ($this->openMonths as $month) {
            $row = $this->of($debt)->month($month);

            if (! $row instanceof DebtMonth) {
                continue;
            }

            $line = $this->openLines[$debt->id][$month->format('Y-m')] ?? null;
            $isDue = $this->lineIn($debt, $month) instanceof DebtMonth;
            $payable[] = new DebtPayable(
                $month,
                $isDue,
                $line?->note,
                $row->plannedMinor,
                $line?->actual_minor,
                // The interest and fee of a card come after the payment, on the next bill.
                $debt->kind->isCard() ? $row->owedMinor : $row->owedMinor + $row->interestMinor + $row->feeMinor,
                $this->lowestIn($debt, $month),
                ! $isDue && $row->owedMinor > 0 && $this->hasInterestIn($debt, $month),
            );
        }

        return $payable;
    }

    /**
     * What the minimums of a collected debt come to in a month, none more than its loan with the interest; null for any other,
     * and while a loan that owes something has none.
     */
    private function lowestIn(PersonalDebt $debt, CarbonImmutable $month): ?int
    {
        if (! $this->isCollected($debt)) {
            return null;
        }

        $lowest = 0;

        foreach ($this->stored($debt)->loans as $loan) {
            $row = $this->loans($debt)->loanIn($loan->id, $month);

            if ($row instanceof LoanMonth) {
                $minimum = $loan->termsIn($month)->toLoanRate()->minimumMinor;

                if ($minimum === 0) {
                    return null;
                }

                $lowest += min($minimum, $row->owedMinor + $row->interestMinor);
            }
        }

        return $lowest;
    }

    private function hasInterestIn(PersonalDebt $debt, CarbonImmutable $month): bool
    {
        $rate = $this->stored($debt)->rates->last(fn (PersonalDebtRate $rate): bool => $rate->valid_from <= $month);

        return $rate instanceof PersonalDebtRate && bccomp(DebtMath::decimal($rate->percent), '0', 4) === 1;
    }

    private function termsOf(PersonalDebt $debt): DebtTerms
    {
        return $this->stored($debt)->terms($this->paid[$debt->id] ?? []);
    }

    private function collectedTermsOf(PersonalDebt $debt): CollectedTerms
    {
        return $this->stored($debt)->collectedTerms($this->paid[$debt->id] ?? []);
    }

    private function isCollected(PersonalDebt $debt): bool
    {
        return $this->stored($debt)->kind === DebtKind::Collected;
    }

    private function stored(PersonalDebt $debt): PersonalDebt
    {
        return array_find($this->debts, fn (PersonalDebt $stored): bool => $stored->id === $debt->id) ?? $debt;
    }
}
