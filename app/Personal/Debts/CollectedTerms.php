<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * All that loans which are paid together are projected from.
 */
final readonly class CollectedTerms
{
    /**
     * @param  list<LoanTerms>  $loans  in the order they were added, at least one
     * @param  list<DebtPlan>  $plans  in any order, no two from the same month; `Same` or `Minimum`, due every month
     * @param  array<string, int>  $paid  by month (`Y-m`): what was paid, 0 when nothing was; a month left out goes by the plan
     */
    public function __construct(
        public string $currency,
        #[SensitiveParameter] public array $loans,
        #[SensitiveParameter] public array $plans,
        #[SensitiveParameter] public array $paid,
    ) {}

    /**
     * The same loans with this plan, which replaces one from the same month, and with `$dropLater` every later one too.
     */
    public function withPlan(#[SensitiveParameter] DebtPlan $plan, bool $dropLater): self
    {
        return new self($this->currency, $this->loans, $plan->putInto($this->plans, $dropLater), $this->paid);
    }

    /**
     * The loans that owe something in a month from the given one on that is paid by the minimums, and have none then.
     *
     * @param  CollectedForecast  $forecast  of these terms
     * @return list<string> their ids
     */
    public function loansWithoutMinimum(#[SensitiveParameter] CollectedForecast $forecast, CarbonImmutable $from): array
    {
        $plans = DebtMath::byMonth($this->plans);

        if (! array_any($plans, fn (DebtPlan $plan): bool => $plan->way === PaymentWay::Minimum)) {
            return [];
        }

        $without = [];

        foreach ($this->loans as $loan) {
            $rates = DebtMath::byMonth($loan->rates);

            if (array_any($forecast->rowsOf($loan->id), fn (LoanMonth $row): bool => $row->month >= $from
                && $this->inForce($rates, $row->month)?->minimumMinor === 0
                && $this->inForce($plans, $row->month)?->way === PaymentWay::Minimum)) {
                $without[] = $loan->id;
            }
        }

        return $without;
    }

    /**
     * @template T of DebtPlan|LoanRate
     *
     * @param  list<T>  $entries  the earliest first
     * @return T|null
     */
    private function inForce(#[SensitiveParameter] array $entries, CarbonImmutable $month): DebtPlan|LoanRate|null
    {
        return array_find(array_reverse($entries), fn (DebtPlan|LoanRate $entry): bool => $entry->from <= $month);
    }
}
