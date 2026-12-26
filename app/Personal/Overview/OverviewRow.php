<?php

declare(strict_types=1);

namespace App\Personal\Overview;

use App\Money\Money;
use SensitiveParameter;

/**
 * What went to one category in a month, or to something that has none. The amount is that of its entries together, and can be
 * below zero for what is the household's.
 */
final readonly class OverviewRow
{
    /**
     * @param  int|null  $categoryId  set for a `Category` alone
     * @param  list<OverviewEntry>  $entries  by day, then what has no day, the largest first; none for a `Ledger`
     */
    public function __construct(
        public RowKind $kind,
        public ?int $categoryId,
        #[SensitiveParameter] public Money $amount,
        #[SensitiveParameter] public array $entries,
    ) {}
}
