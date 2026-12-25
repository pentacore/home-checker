<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use App\Money\Money;
use App\Personal\Debts\PersonalDebt;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * An expense as it is first entered.
 */
final readonly class ExpenseDraft
{
    /**
     * @param  ?string  $rate  Typed by hand; null for that of the day.
     * @param  ?PersonalDebt  $card  The card that paid it; null for an account or cash.
     */
    public function __construct(
        public CarbonImmutable $spentOn,
        #[SensitiveParameter] public string $description,
        #[SensitiveParameter] public Money $total,
        #[SensitiveParameter] public ?string $rate,
        #[SensitiveParameter] public ?int $categoryId,
        #[SensitiveParameter] public ?PersonalDebt $card,
    ) {}
}
