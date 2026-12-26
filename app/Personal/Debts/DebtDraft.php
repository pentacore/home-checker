<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use App\Money\Money;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * A debt as it is first entered. Its rate and plan start in the month of the balance, and all amounts are in its currency.
 */
final readonly class DebtDraft
{
    public CarbonImmutable $month;

    /**
     * @param  Money  $balance  what is owed before the payment of `$month`
     * @param  bool  $choosesCategory  whether `$categoryId` was chosen, null for none; otherwise it is not given, and the debt gets the category of debts
     * @param  bool  $isNew  whether it was taken in `$month`, and not only followed from then
     *
     * @throws InvalidArgumentException when a category is given that is not said to be chosen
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
        public bool $isNew = false,
    ) {
        throw_if($categoryId !== null && ! $choosesCategory, InvalidArgumentException::class, 'A category is given and not chosen.');

        $this->month = $month->startOfMonth();
    }
}
