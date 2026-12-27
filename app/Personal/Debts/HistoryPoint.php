<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * What all debts come to after one month, in the currency of the household.
 */
final readonly class HistoryPoint
{
    /**
     * @param  list<string>  $missing  the names of the debts that were there, but have no figure; also in a month to come
     */
    public function __construct(
        public CarbonImmutable $month,
        #[SensitiveParameter] public int $minor,
        public HistoryPointKind $kind,
        #[SensitiveParameter] public array $missing,
    ) {}
}
