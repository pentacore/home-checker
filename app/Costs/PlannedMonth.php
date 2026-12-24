<?php

declare(strict_types=1);

namespace App\Costs;

use Carbon\CarbonImmutable;

/**
 * A month calculated from the rules and not stored: its lines, in item name order, and how they split. `month`
 * is its first day.
 */
final readonly class PlannedMonth
{
    /**
     * @param  list<PlannedLine>  $lines
     */
    public function __construct(
        public CarbonImmutable $month,
        public array $lines,
        public MonthSplit $split,
        public int $payerId,
    ) {}
}
