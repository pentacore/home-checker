<?php

declare(strict_types=1);

namespace App\Costs\Listeners;

use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\LineConverter;
use App\Costs\MonthLock;
use App\Costs\MonthStatus;
use App\Utilities\Events\UtilityReadingSaved;
use Illuminate\Support\Facades\DB;

/**
 * A saved utility reading becomes the actual amount of the utility's line in the household's open month it is for, so
 * the line counts what the reading says and no longer rests on an estimate. A month that is not stored has no line to
 * change, and a closed month is never touched: the reading guard refuses a reading for it first, and a month that was
 * closed after the guard, before this ran, is found closed under the lock and left alone.
 */
final readonly class ApplyUtilityReading
{
    public function __construct(private LineConverter $converter) {}

    public function handle(UtilityReadingSaved $event): void
    {
        $reading = $event->reading;
        $item = $reading->item;

        $month = CostMonth::query()
            ->where('household_id', $item->household_id)
            ->where('month', $reading->month->toDateString())
            ->where('status', MonthStatus::Open->value)
            ->first();

        if (! $month instanceof CostMonth) {
            return;
        }

        DB::transaction(function () use ($month, $item, $reading): void {
            $locked = MonthLock::acquire($month);

            if ($locked->status !== MonthStatus::Open) {
                return;
            }

            $line = $locked->lines()->where('cost_item_id', $item->id)->lockForUpdate()->first();

            if (! $line instanceof CostMonthLine) {
                return;
            }

            $line->actual_minor = $reading->total_minor;
            $this->converter->convert($line);
            $line->save();
        });
    }
}
