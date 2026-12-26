<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * A collected debt as it is first entered, with the loans it starts with. Its plan starts in the month of their balances, and
 * all amounts are in its currency.
 */
final readonly class CollectedDraft
{
    public CarbonImmutable $month;

    /**
     * @param  CarbonImmutable  $month  the one whose payment the balances of the loans are before
     * @param  non-empty-list<LoanDraft>  $loans  in the order they are shown, which decides between loans at the same rate
     * @param  bool  $choosesCategory  whether `$categoryId` was chosen, null for none; otherwise it is not given, and the debt gets the category of debts
     *
     * @throws InvalidArgumentException when a category is given that is not said to be chosen
     */
    public function __construct(
        #[SensitiveParameter] public string $name,
        public string $currency,
        CarbonImmutable $month,
        #[SensitiveParameter] public array $loans,
        #[SensitiveParameter] public DebtPlan $plan,
        #[SensitiveParameter] public ?string $comment,
        public bool $shared,
        #[SensitiveParameter] public ?int $categoryId = null,
        public bool $choosesCategory = false,
    ) {
        throw_if($categoryId !== null && ! $choosesCategory, InvalidArgumentException::class, 'A category is given and not chosen.');

        $this->month = $month->startOfMonth();
    }
}
