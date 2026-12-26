<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * All that a debt is projected from.
 */
final readonly class DebtTerms
{
    public ?CarbonImmutable $endedFrom;

    public ?CarbonImmutable $movedFrom;

    /**
     * @param  array<string, int>  $balances  by month (`Y-m`): what was owed before that month's payment, at least one
     * @param  list<DebtRate>  $rates  in any order, no two from the same month
     * @param  list<DebtPlan>  $plans  in any order, no two from the same month
     * @param  array<string, int>  $paid  by month (`Y-m`): what was paid, 0 when nothing was; a month left out goes by the plan
     * @param  CarbonImmutable|null  $endedFrom  the first month a card is no longer used
     * @param  CarbonImmutable|null  $movedFrom  the first month it is part of another debt
     */
    public function __construct(
        public DebtKind $kind,
        public string $currency,
        #[SensitiveParameter] public array $balances,
        #[SensitiveParameter] public array $rates,
        #[SensitiveParameter] public array $plans,
        #[SensitiveParameter] public array $paid,
        ?CarbonImmutable $endedFrom,
        ?CarbonImmutable $movedFrom = null,
    ) {
        $this->endedFrom = $endedFrom?->startOfMonth();
        $this->movedFrom = $movedFrom?->startOfMonth();
    }

    /**
     * The same debt as if it had never moved.
     */
    public function withoutMove(): self
    {
        return new self($this->kind, $this->currency, $this->balances, $this->rates, $this->plans, $this->paid, $this->endedFrom);
    }

    /**
     * The same debt with this plan, which replaces one from the same month, and with `$dropLater` every later one too.
     */
    public function withPlan(#[SensitiveParameter] DebtPlan $plan, bool $dropLater): self
    {
        return new self($this->kind, $this->currency, $this->balances, $this->rates, $plan->putInto($this->plans, $dropLater), $this->paid, $this->endedFrom, $this->movedFrom);
    }
}
