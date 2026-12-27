<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * What happened to a debt or a loan in one month. To the minor unit, always:
 *
 * after = before + started + moved + new + correction + costs - paid
 */
final readonly class HistoryMonth
{
    /**
     * @param  int  $beforeMinor  what the month before ended with, 0 in the first month
     * @param  int  $startedMinor  the first balance of a debt that was there before it was followed
     * @param  int  $movedMinor  what came with debts that moved in, or below 0 what left when it moved itself
     * @param  int  $newMinor  a new debt, what was borrowed, and what was bought on a card
     * @param  int  $correctionMinor  any other difference between what was entered and what was calculated, up or down
     * @param  int  $costsMinor  interest and fees
     * @param  int  $paidMinor  never more than there was to pay
     * @param  int  $overpaidMinor  what was paid beyond that
     * @param  int  $afterMinor  owed after the payment; for a card the next bill
     * @param  int  $plannedMinor  what was to be paid by the plan, as a closed month froze it; for a loan alone the same as `paidMinor`
     * @param  bool  $byPlan  whether the payment is only what is planned: something is, nothing was entered, and no line of it was closed
     * @param  bool  $isExpected  whether what was bought on a card is what is expected, as the next bill is not entered
     */
    public function __construct(
        public CarbonImmutable $month,
        #[SensitiveParameter] public int $beforeMinor,
        #[SensitiveParameter] public int $startedMinor,
        #[SensitiveParameter] public int $movedMinor,
        #[SensitiveParameter] public int $newMinor,
        #[SensitiveParameter] public int $correctionMinor,
        #[SensitiveParameter] public int $costsMinor,
        #[SensitiveParameter] public int $paidMinor,
        #[SensitiveParameter] public int $overpaidMinor,
        #[SensitiveParameter] public int $afterMinor,
        #[SensitiveParameter] public int $plannedMinor,
        public bool $byPlan,
        public bool $isExpected,
    ) {}

    /**
     * How much more is owed than before, without what only began to be followed or was owed elsewhere.
     */
    public function changeMinor(): int
    {
        return $this->afterMinor - $this->beforeMinor - $this->startedMinor - $this->movedMinor;
    }

    /**
     * What was paid beyond the plan, 0 while the month goes by it. What was paid too much is not in it.
     */
    public function abovePlanMinor(): int
    {
        return $this->byPlan ? 0 : max(0, $this->paidMinor - $this->plannedMinor);
    }

    /**
     * Whether less was paid than planned, counting what was paid too much: it was paid all the same.
     */
    public function isBelowPlan(): bool
    {
        return ! $this->byPlan && $this->paidMinor + $this->overpaidMinor < $this->plannedMinor;
    }
}
