<?php

declare(strict_types=1);

namespace App\Personal\Debts;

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
        $kept = array_filter($this->plans, fn (DebtPlan $other): bool => $other->from < $plan->from || (! $dropLater && $other->from > $plan->from));

        return new self($this->currency, $this->loans, [...array_values($kept), $plan], $this->paid);
    }
}
