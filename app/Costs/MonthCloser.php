<?php

declare(strict_types=1);

namespace App\Costs;

use App\Costs\Exceptions\MonthCannotClose;
use App\Costs\Exceptions\MonthIsClosed;
use App\Costs\Exceptions\MonthIsOpen;
use App\Models\User;
use App\Money\Money;
use Illuminate\Support\Facades\DB;

/**
 * Closes a month, which freezes it, and reopens it, which melts it again.
 *
 * Closing converts every line that still waits for its rate, and refuses, writing nothing, if one cannot be had. It then
 * freezes each line's partner ratio and part, and the month's shared total and calculated transfer, so that what the
 * partner was asked to transfer cannot move when incomes, rules or the rounding step change later. Reopening clears
 * those figures (the rates of the lines stay) and the next close works them out once more. Both run under the month's
 * row lock and look at its status again under it, so two requests racing for the same month end with one winner.
 */
final readonly class MonthCloser
{
    public function __construct(private LineConverter $converter) {}

    /**
     * @throws MonthIsClosed when the month is closed already, also when it was closed while this call waited for the lock
     * @throws MonthCannotClose when a line cannot be converted, takes more from savings than it costs, or the transfer set by hand is above what the month shares
     * @throws Exceptions\MonthCannotBePlanned when a line splits by income and a member has no income in force then
     */
    public function close(CostMonth $month, User $by): CostMonth
    {
        return DB::transaction(function () use ($month, $by): CostMonth {
            $locked = MonthLock::open($month);
            $lines = $locked->lines()->with('item')->get();

            // Nothing is saved until every line has its conversion, so a failure leaves the month as it was.
            $unconverted = [];

            foreach ($lines as $line) {
                if ($line->base_minor === null) {
                    $this->converter->convert($line);
                }

                if ($line->base_minor === null) {
                    $unconverted[] = $line->item_name;
                }
            }

            throw_if($unconverted !== [], MonthCannotClose::rateUnavailable($locked->month, $unconverted));

            $overFunded = [];

            foreach ($lines as $line) {
                if ($line->from_savings_minor > (int) $line->base_minor) {
                    $overFunded[] = $line->item_name;
                }
            }

            throw_if($overFunded !== [], MonthCannotClose::savingsAboveCost($locked->month, $overFunded));

            $locked->setRelation('lines', $lines);
            $view = StoredMonthView::of($locked);
            $totals = $view->totals;

            throw_if($totals->override instanceof Money && $totals->override->minor > $totals->shared->minor, MonthCannotClose::overrideAboveShared($locked->month));

            foreach ($lines as $position => $line) {
                $share = $view->lines[$position]->share;
                $line->partner_ratio = $share->partnerRatio;
                $line->partner_part_minor = $share->partnerPart->minor;
                $line->save();
            }

            $locked->status = MonthStatus::Closed;
            $locked->closed_at = now();
            $locked->closed_by = $by->id;
            $locked->shared_total_minor = $totals->shared->minor;
            $locked->calculated_transfer_minor = $totals->calculatedTransfer->minor;
            $locked->save();

            return $locked->load(['payer', 'partner', 'lines.item']);
        });
    }

    /**
     * @throws MonthIsOpen when the month is open already
     */
    public function reopen(CostMonth $month): CostMonth
    {
        return DB::transaction(function () use ($month): CostMonth {
            $locked = MonthLock::acquire($month);

            throw_if($locked->status === MonthStatus::Open, MonthIsOpen::for($locked->month));

            foreach ($locked->lines()->get() as $line) {
                if ($line->partner_ratio !== null || $line->partner_part_minor !== null) {
                    $line->partner_ratio = null;
                    $line->partner_part_minor = null;
                    $line->save();
                }
            }

            $locked->status = MonthStatus::Open;
            $locked->closed_at = null;
            $locked->closed_by = null;
            $locked->shared_total_minor = null;
            $locked->calculated_transfer_minor = null;
            $locked->save();

            return $locked->load(['payer', 'partner', 'lines.item']);
        });
    }
}
