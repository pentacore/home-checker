<?php

declare(strict_types=1);

namespace App\Costs;

use App\Households\Household;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Brings an open month in line with the cost rules as they stand now, so a rule change reaches the month it is
 * effective in: lines without an actual take the planned amount and split rule of the version in force, an item that
 * has come into force gets a line, and an untouched rule line whose item is no longer in force goes.
 *
 * A cost linked to the mortgage is planned at the mortgage's payment for the month where the mortgage has one, and at its
 * version otherwise; the line remembers which (`planned_from_mortgage`).
 *
 * A line with an actual and a line that is not a rule line are never touched, nor is a closed month; the exception is a line
 * whose actual the bank's figures set (`actual_from_mortgage`), which follows them: it takes a corrected sum, and goes back to
 * its plan when not every active part has reported any more. Where every part has, a line without an actual takes the sum.
 * A line a person has put a note, a part from savings or a rate of their own on is not untouched either: it stays even when
 * its item has ended. Names and the group stay as they were when the line was made.
 */
final readonly class MonthRefresher
{
    public function __construct(private LineConverter $converter, private LineEditor $editor) {}

    /**
     * Refreshes the month in one transaction, on the month as it is stored now: a month that has been closed since is left alone.
     * The rules are read under the month's lock.
     */
    public function refresh(CostMonth $month): void
    {
        DB::transaction(function () use ($month): void {
            Household::lockBeforeMonths($month->household_id);
            $this->refreshUnderLock($month, null);
        });
    }

    /**
     * Refreshes several months of one household in one transaction, reading the household's rules, readings and mortgage
     * projection once for all of them. Every month is locked first, in month order, and only then are the rules read: a
     * rule change that commits before this holds the locks is in what it reads, and one that commits later refreshes the
     * months again behind these locks, so a plan built on rules from before another change never overwrites that change's
     * own refresh (DECISIONS.md, "Lock order"). A month that has been closed since is left alone.
     *
     * @param  Collection<int, CostMonth>  $months
     */
    public function refreshAll(Household $household, Collection $months): void
    {
        if ($months->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($household, $months): void {
            Household::lockBeforeMonths($household->id);
            CostMonth::query()->whereKey($months->modelKeys())->orderBy('month')->lockForUpdate()->pluck('id');

            $amounts = MonthAmounts::for($household);

            foreach ($months->sortBy(fn (CostMonth $month): string => $month->month->toDateString()) as $month) {
                $this->refreshUnderLock($month, $amounts);
            }
        });
    }

    /**
     * Brings one month in line with the amounts, read under its lock when none are given. Runs inside a transaction.
     */
    private function refreshUnderLock(CostMonth $month, ?MonthAmounts $shared): void
    {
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
            // A line the bank's figures set (`actual_from_mortgage`) follows them; any other actual is a person's or an
            // invoice's and is never touched.
            $bank = $line->actual_from_mortgage && $line->actual_minor !== null;

            if ($line->source !== LineSource::Rule || $line->cost_item_id === null || ($line->actual_minor !== null && ! $bank)) {
                continue;
            }

            if (! isset($amounts[$line->cost_item_id])) {
                if (! $bank && ! $this->carriesWhatSomeoneTyped($line)) {
                    $line->delete();
                }

                continue;
            }

            $amount = $amounts[$line->cost_item_id][1];

            // The item is not (or no longer) planned from the mortgage in this month: what the bank said stays.
            if ($bank && $amount->basis !== 'mortgage') {
                continue;
            }

            $line->planned_minor = $amount->original->minor;
            $line->planned_from_mortgage = $amount->basis === 'mortgage';
            $line->split_rule = $amount->splitRule;

            // A line still waiting for its conversion gets another try.
            if ($line->isDirty() || $line->base_minor === null) {
                $this->converter->convert($line);
                $line->save();
            }

            $this->followBank($line, $amount);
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
    }

    /**
     * The bank's sum is the actual of the Loan line when every part that is active in the month has reported, and the line is
     * the plan otherwise: a line the bank's figures set follows them (a corrected sum replaces it, a deleted actual clears it),
     * a line with no actual takes the sum. A line with an invoice, and one with more from savings than the sum, are left as they
     * are. Goes through the line editor, which keeps the audit trail and the conversion.
     */
    private function followBank(CostMonthLine $line, PlannedAmount $amount): void
    {
        if ($amount->basis !== 'mortgage' || $line->invoice_import_id !== null) {
            return;
        }

        $bank = $amount->actual?->minor;

        if ($bank === $line->actual_minor) {
            return;
        }

        try {
            $this->editor->update($line, ['actual_minor' => $bank, 'actual_from_mortgage' => true]);
        } catch (ValidationException) {
            // More from savings than the bank's amount: the line stays as it is, for a person to correct.
        }
    }

    /**
     * Whether a person has put something on the line besides its amount: a note, a part from savings or a rate of their own.
     */
    private function carriesWhatSomeoneTyped(CostMonthLine $line): bool
    {
        return $line->note !== null || $line->from_savings_minor > 0 || $line->rate_overridden;
    }
}
