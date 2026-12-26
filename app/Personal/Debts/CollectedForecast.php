<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * Loans that are paid together month by month: the whole debt, and each loan's part of it.
 */
final readonly class CollectedForecast
{
    /**
     * @param  array<string, array<string, LoanMonth>>  $months  by the loan's id and the month (`Y-m`), the earliest first
     * @param  array<string, CarbonImmutable>  $cleared  by the loan's id
     */
    public function __construct(
        #[SensitiveParameter] public DebtForecast $whole,
        #[SensitiveParameter] private array $months,
        #[SensitiveParameter] private array $cleared,
    ) {}

    /**
     * Every month in which the loan owes something.
     *
     * @return list<LoanMonth>
     */
    public function rowsOf(string $loanId): array
    {
        return array_values($this->months[$loanId] ?? []);
    }

    public function loanIn(string $loanId, CarbonImmutable $month): ?LoanMonth
    {
        return $this->months[$loanId][$month->format('Y-m')] ?? null;
    }

    /**
     * The month from whose payment, or balance of 0, the loan owes nothing for good; null when it is never cleared.
     */
    public function clearedIn(string $loanId): ?CarbonImmutable
    {
        return $this->cleared[$loanId] ?? null;
    }
}
