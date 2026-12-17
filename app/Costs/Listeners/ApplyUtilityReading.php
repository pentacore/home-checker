<?php

declare(strict_types=1);

namespace App\Costs\Listeners;

use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\LineConverter;
use App\Costs\MonthAmounts;
use App\Costs\MonthLock;
use App\Costs\MonthRefresher;
use App\Costs\MonthStatus;
use App\Utilities\Events\UtilityReadingSaved;
use Illuminate\Support\Facades\DB;

/**
 * A saved utility reading becomes the actual amount of the utility's line in the household's open month it is for, so
 * the line counts what the reading says and no longer rests on an estimate. A month that is not stored has no line to
 * change, a line that carries a confirmed invoice keeps the invoice's amount, and a closed month is never touched: the reading guard refuses a reading for it first, and a month that was
 * closed after the guard, before this ran, is found closed under the lock and left alone.
 *
 * The reading is also what the later open months estimate from, so those are refreshed too.
 */
final readonly class ApplyUtilityReading
{
    public function __construct(private LineConverter $converter, private MonthRefresher $refresher) {}

    public function handle(UtilityReadingSaved $event): void
    {
        $this->applyToOwnMonth($event);
        $this->refreshLaterMonths($event);
    }

    /**
     * What the reading is the estimate of: the open months after its own, where the utility has no actual yet. The
     * refresher skips a line with an actual and a line a person has touched, and a closed month is never in the query.
     */
    private function refreshLaterMonths(UtilityReadingSaved $event): void
    {
        $reading = $event->reading;

        $months = CostMonth::query()
            ->where('household_id', $reading->item->household_id)
            ->where('status', MonthStatus::Open->value)
            ->where('month', '>', $reading->month->toDateString())
            ->orderBy('month')
            ->get();

        if ($months->isEmpty()) {
            return;
        }

        $amounts = MonthAmounts::for($reading->item->household);

        foreach ($months as $month) {
            $this->refresher->refresh($month, $amounts);
        }
    }

    private function applyToOwnMonth(UtilityReadingSaved $event): void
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

            // A confirmed invoice is the stronger fact: its line keeps the invoice's amount, and its link and note stay true.
            if (! $line instanceof CostMonthLine || $line->invoice_import_id !== null) {
                return;
            }

            $line->actual_minor = $reading->total_minor;
            $this->converter->convert($line);
            $line->save();
        });
    }
}
