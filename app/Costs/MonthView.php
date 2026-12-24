<?php

declare(strict_types=1);

namespace App\Costs;

use Carbon\CarbonImmutable;

/**
 * A month as it is shown, planned (calculated from the rules, not stored), open or closed: its lines, who pays,
 * and how it splits between everyone in it. `month` is its first day.
 */
final readonly class MonthView
{
    /**
     * @param  list<MonthLineView>  $lines
     */
    public function __construct(
        public CarbonImmutable $month,
        public MonthStatus $status,
        public int $payerId,
        public MonthSplit $split,
        public array $lines,
    ) {}

    public static function fromPlanned(PlannedMonth $month): self
    {
        return new self(
            $month->month,
            MonthStatus::Planned,
            $month->payerId,
            $month->split,
            array_map(fn (PlannedLine $line): MonthLineView => MonthLineView::fromPlanned($line, $month->payerId), $month->lines),
        );
    }
}
