<?php

declare(strict_types=1);

namespace App\Statistics;

use App\Costs\Participant;

/**
 * A closed month as MonthCloser froze it: the shared total and, for each person besides the payer, the calculated transfer
 * and the one set by hand with its reason, when there is one. `key` is the month as `YYYY-MM`.
 */
final readonly class ClosedMonth
{
    /**
     * @param  list<Participant>  $participants  By user id.
     */
    public function __construct(
        public int $id,
        public string $key,
        public int $payerId,
        public ?int $sharedMinor,
        public array $participants,
    ) {}
}
