<?php

declare(strict_types=1);

namespace App\Costs;

use Carbon\CarbonImmutable;

/**
 * A month as it is shown, planned (calculated from the rules, not stored), open or closed: its lines, what they add
 * up to, and who the two people are. `month` is its first day; `transferReceivedAt` is when the partner's transfer was
 * marked as received, null until then and always while planned.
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
        public int $partnerId,
        public MonthTotals $totals,
        public array $lines,
        public ?CarbonImmutable $transferReceivedAt,
    ) {}

    public static function fromPlanned(PlannedMonth $month): self
    {
        return new self(
            $month->month,
            MonthStatus::Planned,
            $month->payerId,
            $month->partnerId,
            $month->totals,
            array_map(MonthLineView::fromPlanned(...), $month->lines),
            null,
        );
    }
}
