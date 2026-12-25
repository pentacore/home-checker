<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Costs\MonthStatus;
use App\Models\User;
use App\Money\Money;
use App\Personal\PersonalMonthLine;
use Carbon\CarbonImmutable;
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

    /**
     * @param  list<PersonalDebt>  $debts
     * @param  array<string, array<string, int>>  $paid  by debt id and month (`Y-m`)
     */
    private function __construct(
        #[SensitiveParameter] private readonly array $debts,
        #[SensitiveParameter] private readonly array $paid,
        private readonly CarbonImmutable $now,
    ) {}

    public static function for(User $owner): self
    {
        $debts = $owner->personalDebts()->with(['balances', 'rates', 'plans'])->orderBy('id')->get();
        $lines = PersonalMonthLine::query()->whereIn('personal_debt_id', $debts->modelKeys())->with('month')->get();
        $paid = [];

        foreach ($lines as $line) {
            if ($line->actual_minor !== null || $line->month->status === MonthStatus::Closed) {
                $paid[$line->personal_debt_id ?? ''][$line->month->month->format('Y-m')] = $line->counts() ? $line->effective()->minor : 0;
            }
        }

        return new self(array_values($debts->all()), $paid, CarbonImmutable::now());
    }

    /**
     * @return list<PersonalDebt> in the order they were made, each with its balances, rates and plans
     */
    public function debts(): array
    {
        return $this->debts;
    }

    /**
     * The forecast of one of the debts, by what is stored about it and not by the model given.
     */
    public function of(PersonalDebt $debt): DebtForecast
    {
        return $this->forecasts[$debt->id] ??= DebtProjector::project($this->termsOf($debt), $this->now);
    }

    /**
     * The forecast as it would be with this plan in place of one from the same month and of every later one.
     */
    public function tried(PersonalDebt $debt, #[SensitiveParameter] DebtPlan $plan): DebtForecast
    {
        return DebtProjector::project($this->termsOf($debt)->withPlan($plan, dropLater: true), $this->now);
    }

    /**
     * The lowest payment that pays the debt off, as `DebtProjector::lowestPayment()`. It takes many projections.
     */
    public function lowestPayment(PersonalDebt $debt): ?Money
    {
        $minor = DebtProjector::lowestPayment($this->termsOf($debt), $this->now);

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
        if ($debt->ended_from instanceof CarbonImmutable && $month >= $debt->ended_from) {
            return false;
        }

        $forecast = $this->of($debt);
        $last = array_last($forecast->rows());

        return $last instanceof DebtMonth && $month > $last->month && $forecast->outcome !== DebtOutcome::PaidOff;
    }

    private function termsOf(PersonalDebt $debt): DebtTerms
    {
        return $this->stored($debt)->terms($this->paid[$debt->id] ?? []);
    }

    private function stored(PersonalDebt $debt): PersonalDebt
    {
        return array_find($this->debts, fn (PersonalDebt $stored): bool => $stored->id === $debt->id) ?? $debt;
    }
}
