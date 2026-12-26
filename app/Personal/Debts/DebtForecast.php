<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Personal\PaymentInterval;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * A debt month by month, and where it ends. What is counted "from now" starts in the first month without a payment.
 */
final readonly class DebtForecast
{
    /** The offset of the first month from the present one on that has no payment yet; null when the rows end before it. */
    private ?int $next;

    /**
     * @param  list<DebtMonth>  $rows  every month from the first, none left out
     * @param  array<int, PaymentInterval>  $intervals  of the due months, by their place in `$rows`
     * @param  int  $endMinor  what is owed after the last row
     * @param  array<string, int>  $paid  by month (`Y-m`)
     */
    public function __construct(
        #[SensitiveParameter] private array $rows,
        #[SensitiveParameter] private array $intervals,
        public DebtOutcome $outcome,
        #[SensitiveParameter] private int $endMinor,
        #[SensitiveParameter] private ?int $settlesAtMinor,
        #[SensitiveParameter] array $paid,
        CarbonImmutable $now,
    ) {
        $next = $rows === [] ? 0 : max(0, $this->offset($now));

        while (isset($rows[$next]) && isset($paid[$rows[$next]->month->format('Y-m')])) {
            $next++;
        }

        $this->next = isset($rows[$next]) ? $next : null;
    }

    /**
     * @return list<DebtMonth>
     */
    public function rows(): array
    {
        return $this->rows;
    }

    public function month(CarbonImmutable $month): ?DebtMonth
    {
        return $this->rows === [] ? null : $this->rows[$this->offset($month)] ?? null;
    }

    /**
     * The latest due month up to the given one, while its interval still covers it.
     */
    public function coveringIn(CarbonImmutable $month): ?DebtMonth
    {
        if ($this->rows === []) {
            return null;
        }

        $offset = $this->offset($month);
        $longest = PaymentInterval::Quarter->months() ?? 1;

        for ($passed = 0; $passed < $longest; $passed++) {
            $interval = $this->intervals[$offset - $passed] ?? null;

            if ($interval instanceof PaymentInterval) {
                return $passed < ($interval->months() ?? 1) ? $this->rows[$offset - $passed] : null;
            }
        }

        return null;
    }

    /**
     * The first month from the present one on that has no payment yet.
     */
    public function nextUnpaid(): ?DebtMonth
    {
        return $this->next === null ? null : $this->rows[$this->next];
    }

    /**
     * The month of `nextUnpaid()`, but null when nothing is left to pay from then on.
     */
    public function nextToPay(): ?DebtMonth
    {
        $next = $this->nextUnpaid();

        if (! $next instanceof DebtMonth || $this->payoffMonth()?->lessThan($next->month) === true) {
            return null;
        }

        return $next->owedMinor === 0 && $this->payments() === 0 ? null : $next;
    }

    /**
     * The first month after whose payment nothing is owed for good.
     */
    public function payoffMonth(): ?CarbonImmutable
    {
        if ($this->outcome !== DebtOutcome::PaidOff || $this->rows === []) {
            return null;
        }

        for ($offset = count($this->rows) - 1; $offset > 0; $offset--) {
            // Interest left waiting by an extra payment is paid in a month that owes nothing else.
            if ($this->rows[$offset]->paidMinor > 0 || $this->rows[$offset - 1]->leftMinor > 0) {
                break;
            }
        }

        return $this->rows[$offset]->month;
    }

    /**
     * The interest still to come; null when the debt is not paid off.
     */
    public function interest(): ?int
    {
        return $this->outcome === DebtOutcome::PaidOff ? $this->interestOf($this->coming()) : null;
    }

    /**
     * The due payments still to come; null when the debt is not paid off.
     */
    public function payments(): ?int
    {
        return $this->outcome === DebtOutcome::PaidOff
            ? count(array_filter($this->coming(), fn (DebtMonth $row): bool => $row->due && $row->plannedMinor > 0))
            : null;
    }

    /**
     * What the bill of a card in use stays at; null when it does not settle, or is still falling at the end.
     */
    public function settlesAt(): ?int
    {
        return $this->settlesAtMinor;
    }

    /**
     * What is owed twelve months on, and the interest until then.
     *
     * @return array{owed: int, interest: int}
     */
    public function after12(): array
    {
        $after = $this->next === null ? null : $this->rows[$this->next + 12] ?? null;

        return [
            'owed' => $after instanceof DebtMonth ? $after->owedMinor : $this->endMinor,
            'interest' => $this->interestOf(array_slice($this->coming(), 0, 12)),
        ];
    }

    /**
     * @return list<DebtMonth>
     */
    private function coming(): array
    {
        return $this->next === null ? [] : array_slice($this->rows, $this->next);
    }

    /**
     * @param  list<DebtMonth>  $rows
     */
    private function interestOf(#[SensitiveParameter] array $rows): int
    {
        return array_sum(array_map(fn (DebtMonth $row): int => $row->interestMinor, $rows));
    }

    /**
     * The place of a month in the rows, which are not empty; below zero before the first.
     */
    private function offset(CarbonImmutable $month): int
    {
        $first = $this->rows[0]->month;

        return ($month->year - $first->year) * 12 + $month->month - $first->month;
    }
}
