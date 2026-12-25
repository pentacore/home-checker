<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Money\Money;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * A debt as it is first entered. Its rate and plan start in the month of the balance, and all amounts are in its currency.
 */
final readonly class DebtDraft
{
    public CarbonImmutable $month;

    /**
     * @param  Money  $balance  what is owed before the payment of `$month`
     * @param  bool  $choosesCategory  whether `$categoryId` was chosen, null for none; otherwise the debt gets the category of debts
     */
    public function __construct(
        #[SensitiveParameter] public string $name,
        public DebtKind $kind,
        #[SensitiveParameter] public Money $balance,
        CarbonImmutable $month,
        #[SensitiveParameter] public DebtRate $rate,
        #[SensitiveParameter] public DebtPlan $plan,
        #[SensitiveParameter] public ?string $comment,
        public bool $shared,
        #[SensitiveParameter] public ?int $categoryId = null,
        public bool $choosesCategory = false,
    ) {
        $this->month = $month->startOfMonth();
    }
}
