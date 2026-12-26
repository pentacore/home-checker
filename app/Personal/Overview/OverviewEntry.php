<?php

declare(strict_types=1);

namespace App\Personal\Overview;

use App\Money\Money;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * One thing in a row, with what it counts there. `id` is that of the expense, the ledger entry, the payment, the debt or the
 * line that was added to the month by itself; null for what is the household's. `calculated` says that it is of a month that is
 * not opened, the person's own or the household's.
 *
 * `covered` is only for the payment of a card's bill: the part of it that is purchases written down already, which `amount`
 * is without.
 */
final readonly class OverviewEntry
{
    /**
     * @param  'expense'|'ledger'|'payment'|'debt'|'line'|'household'  $source
     */
    public function __construct(
        public ?CarbonImmutable $day,
        #[SensitiveParameter] public string $name,
        #[SensitiveParameter] public Money $amount,
        #[SensitiveParameter] public string $source,
        public int|string|null $id,
        public bool $calculated,
        #[SensitiveParameter] public ?Money $covered = null,
    ) {}
}
