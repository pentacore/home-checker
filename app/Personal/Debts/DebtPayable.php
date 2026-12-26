<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * What can be chosen as paid on a debt in an open month, and what is entered there now.
 */
final readonly class DebtPayable
{
    /**
     * @param  bool  $due  whether the month has a payment by the plan; without one, what is paid is an extra payment
     * @param  int|null  $actualMinor  what was really paid; null when nothing is entered
     * @param  int  $allMinor  what leaves nothing owed after the payment: the debt with the interest and fee of the month, the bill of a card
     * @param  int|null  $lowestMinor  what the minimums of a collected debt come to; null for any other, and while a loan that owes has none
     * @param  bool  $interestWaits  whether the debt gets interest that is not in `$allMinor`, as it is paid with the next payment due
     */
    public function __construct(
        public CarbonImmutable $month,
        public bool $due,
        #[SensitiveParameter] public ?string $note,
        #[SensitiveParameter] public int $plannedMinor,
        #[SensitiveParameter] public ?int $actualMinor,
        #[SensitiveParameter] public int $allMinor,
        #[SensitiveParameter] public ?int $lowestMinor,
        public bool $interestWaits,
    ) {}
}
