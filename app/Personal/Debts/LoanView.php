<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Money\Money;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * A loan of a collected debt as it is shown, by the forecast of the debt today and counted from the same month as `DebtView`.
 */
final readonly class LoanView
{
    /**
     * @param  Money  $left  its part of what is left of the debt: what is owed before the first payment still to come, or its first balance when it starts after that month
     * @param  LoanRate  $terms  in force in that month, or the first when it has not started
     * @param  Money|null  $gets  its share of that payment; null when it owes nothing then
     * @param  CarbonImmutable|null  $payoffMonth  from whose payment, or balance of 0, it owes nothing for good; null when it never is cleared
     * @param  CarbonImmutable|null  $clearedIn  the same month once it is cleared, null until then
     * @param  bool  $isCleared  whether the month of its last payment has passed, or a balance of 0 was entered for the present month or an earlier one
     * @param  bool  $isOwn  whether the owner looks; anyone else is not told what came with a move
     */
    private function __construct(
        #[SensitiveParameter] public DebtLoan $loan,
        #[SensitiveParameter] public Money $left,
        #[SensitiveParameter] public LoanRate $terms,
        #[SensitiveParameter] public ?Money $gets,
        public ?CarbonImmutable $payoffMonth,
        public ?CarbonImmutable $clearedIn,
        public bool $isCleared,
        public bool $isOwn,
    ) {}

    /**
     * @param  CollectedForecast  $forecast  of the debt it belongs to
     * @param  CarbonImmutable  $month  the present one
     */
    public static function of(#[SensitiveParameter] CollectedForecast $forecast, #[SensitiveParameter] DebtLoan $loan, string $currency, CarbonImmutable $month, bool $isOwn): self
    {
        $next = $forecast->whole->nextUnpaid()?->month;
        $row = $next instanceof CarbonImmutable ? $forecast->loanIn($loan->id, $next) : null;
        $left = match (true) {
            ! $next instanceof CarbonImmutable => $forecast->endOf($loan->id),
            $loan->startsFrom() > $next => $loan->balances->firstOrFail()->balance_minor,
            default => $row->owedMinor ?? 0,
        };
        $counted = $next ?? $month;
        $terms = $loan->terms->last(fn (DebtLoanTerms $terms): bool => $terms->valid_from <= $counted) ?? $loan->terms->firstOrFail();
        $payoff = $forecast->clearedIn($loan->id);
        // In a month it is cleared by a balance of 0 it owes nothing, and so has no row.
        $isCleared = $payoff instanceof CarbonImmutable
            && ($payoff < $month || ($payoff->equalTo($month) && ! $forecast->loanIn($loan->id, $payoff) instanceof LoanMonth));

        return new self(
            $loan,
            Money::of($left, $currency),
            $terms->toLoanRate(),
            $row instanceof LoanMonth ? Money::of($row->paidMinor, $currency) : null,
            $payoff,
            $isCleared ? $payoff : null,
            $isCleared,
            $isOwn,
        );
    }
}
