<?php

declare(strict_types=1);

namespace App\Costs;

use Illuminate\Support\Facades\DB;

/**
 * Brings an open month in line with the cost rules as they stand now, so a rule change reaches the month it is
 * effective in: lines without an actual take the planned amount and split rule of the version in force, an item that
 * has come into force gets a line, and an untouched rule line whose item is no longer in force goes.
 *
 * A cost linked to the mortgage is planned at the mortgage's payment for the month where the mortgage has one, and at its
 * version otherwise; the line remembers which (`planned_from_mortgage`).
 *
 * A line with an actual and a line that is not a rule line are never touched, nor is a closed month. A line a person
 * has put a note, a part from savings or a rate of their own on is not untouched either: it stays even when its item
 * has ended. Names and the group stay as they were when the line was made.
 */
final readonly class MonthRefresher
{
    public function __construct(private LineConverter $converter) {}

    /**
     * Refreshes the month in one transaction, on the month as it is stored now: a month that has been closed since is left alone.
     *
     * A caller that refreshes several months of one household passes the `MonthAmounts` it built once, so that the household's
     * rules, readings and mortgage projection are not loaded again for each month; they must have been built after the change
     * that made the refresh necessary.
     */
    public function refresh(CostMonth $month, ?MonthAmounts $shared = null): void
    {
        DB::transaction(function () use ($month, $shared): void {
            $locked = CostMonth::query()->with('household')->whereKey($month->id)->lockForUpdate()->first();

            if (! $locked instanceof CostMonth || $locked->status !== MonthStatus::Open) {
                return;
            }

            $amounts = [];
            foreach (($shared ?? MonthAmounts::for($locked->household))->forMonth($locked->month) as $position => $amount) {
                $amounts[$amount->item->id] = [$position, $amount];
            }

            $lines = $locked->lines()->get();

            foreach ($lines as $line) {
                if ($line->source !== LineSource::Rule || $line->cost_item_id === null || $line->actual_minor !== null) {
                    continue;
                }

                if (! isset($amounts[$line->cost_item_id])) {
                    if (! $this->carriesWhatSomeoneTyped($line)) {
                        $line->delete();
                    }

                    continue;
                }

                $amount = $amounts[$line->cost_item_id][1];
                $line->planned_minor = $amount->original->minor;
                $line->planned_from_mortgage = $amount->basis === 'mortgage';
                $line->split_rule = $amount->splitRule;

                // A line still waiting for its conversion gets another try.
                if ($line->isDirty() || $line->base_minor === null) {
                    $this->converter->convert($line);
                    $line->save();
                }
            }

            $present = $lines->pluck('cost_item_id')->filter()->flip();

            foreach ($amounts as $itemId => [$position, $amount]) {
                if ($present->has($itemId)) {
                    continue;
                }

                $line = CostMonthLine::forPlannedAmount($amount, $locked->month, $position);
                $line->setRelation('month', $locked);
                $this->converter->convert($line);
                $locked->lines()->save($line);
            }
        });
    }

    /**
     * Whether a person has put something on the line besides its amount: a note, a part from savings or a rate of their own.
     */
    private function carriesWhatSomeoneTyped(CostMonthLine $line): bool
    {
        return $line->note !== null || $line->from_savings_minor > 0 || $line->rate_overridden;
    }
}
