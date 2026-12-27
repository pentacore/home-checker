<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A mortgage projected month by month under a scenario: a row per part and month from the part's opening month until its
 * balance is zero, 100 years, or the month asked for.
 */
final readonly class Projection
{
    /**
     * @param  list<ProjectedMonth>  $months  By month, then in the order of the parts.
     */
    public function __construct(
        public array $months,
        public string $currency,
        private ValuationPath $valuations,
    ) {}

    /**
     * Each month's figures added up over the parts, the month's balance being the balance at its end. A payment is the
     * interest plus the amortisation (the Loan line); a lump sum is shown apart.
     *
     * @return list<array{month: CarbonImmutable, balance: Money, lump_sum: Money, interest: Money, amortisation: Money, payment: Money}>
     */
    public function totals(): array
    {
        $groups = [];

        foreach ($this->months as $row) {
            $key = $row->month->toDateString();
            $groups[$key] ??= ['month' => $row->month, 'balance' => 0, 'lump_sum' => 0, 'interest' => 0, 'amortisation' => 0];
            $groups[$key]['balance'] = $this->add($groups[$key]['balance'], $row->balanceEnd->minor);
            $groups[$key]['lump_sum'] = $this->add($groups[$key]['lump_sum'], $row->lumpSum->minor);
            $groups[$key]['interest'] = $this->add($groups[$key]['interest'], $row->interest->minor);
            $groups[$key]['amortisation'] = $this->add($groups[$key]['amortisation'], $row->amortisation->minor);
        }

        ksort($groups);

        return array_values(array_map(fn (array $group): array => [
            'month' => $group['month'],
            'balance' => Money::of($group['balance'], $this->currency),
            'lump_sum' => Money::of($group['lump_sum'], $this->currency),
            'interest' => Money::of($group['interest'], $this->currency),
            'amortisation' => Money::of($group['amortisation'], $this->currency),
            'payment' => Money::of($this->add($group['interest'], $group['amortisation']), $this->currency),
        ], $groups));
    }

    /**
     * The month of the last payment: the month in which the last part's balance reaches zero. Null when a balance is left at
     * the end of the projection, and when there is nothing to project.
     */
    public function payoffMonth(): ?CarbonImmutable
    {
        // A part with no term or no balance has no rows (the projector leaves it out), so it is not in `$last` and cannot keep
        // a payoff from being reported: only parts that were projected count. A mortgage of such parts alone has no rows
        // and no payoff.
        $last = [];

        foreach ($this->months as $row) {
            if (! isset($last[$row->partId]) || $row->month->greaterThan($last[$row->partId]->month)) {
                $last[$row->partId] = $row;
            }
        }

        if ($last === []) {
            return null;
        }

        $payoff = null;

        foreach ($last as $row) {
            if (! $row->balanceEnd->isZero()) {
                return null;
            }

            $payoff = $payoff === null || $row->month->greaterThan($payoff) ? $row->month : $payoff;
        }

        return $payoff;
    }

    /**
     * What is owed on each part at the start of a month, before anything is paid in it, by the id of the part and in the
     * order of the parts: zero for a part paid off before, and no entry for a part that has not opened (or is not projected).
     *
     * @return array<int, Money>
     */
    public function balancesAtStartOf(CarbonImmutable $month): array
    {
        $month = $month->startOfMonth();
        $balances = [];

        foreach ($this->months as $row) {
            if ($row->month->lessThan($month)) {
                $balances[$row->partId] = $row->balanceEnd;
            } elseif ($row->month->equalTo($month)) {
                $balances[$row->partId] = $row->balanceStart;
            }
        }

        return $balances;
    }

    /**
     * The interest of every month of the projection, the bank's figure for a month that has one.
     */
    public function totalInterest(): Money
    {
        $sum = '0';

        foreach ($this->months as $row) {
            $sum = bcadd($sum, (string) $row->interest->minor, 0);
        }

        return Money::of((int) $sum, $this->currency);
    }

    /**
     * What the home is worth in a month under the scenario, or null when nothing says.
     */
    public function valuationAt(CarbonImmutable $month): ?Money
    {
        return $this->valuations->at($month->startOfMonth());
    }

    private function add(int $a, int $b): int
    {
        return (int) bcadd((string) $a, (string) $b, 0);
    }
}
