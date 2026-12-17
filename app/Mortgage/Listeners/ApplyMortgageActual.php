<?php

declare(strict_types=1);

namespace App\Mortgage\Listeners;

use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\LineEditor;
use App\Costs\MonthAmounts;
use App\Costs\MonthLock;
use App\Costs\MonthRefresher;
use App\Costs\MonthStatus;
use App\Money\Money;
use App\Mortgage\Events\MortgageActualSaved;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The bank's saved figures reach the Loan line, the cost linked to the mortgage. They change the balance every later month
 * starts from, so the open months from the actual's month on are planned again (the refresher leaves a line with an actual,
 * a line a person has touched and a closed month as they are). And when every part that is active in the actual's month has
 * reported, the sum is what the Loan line of that month, if the month is open, counts as paid: its actual, set through the
 * line editor like any other change of a line.
 *
 * It waits for the last part: while one part is still to report the line stays at the plan. It never overwrites a line that
 * already has an actual (typed by hand, or set by an earlier actual or a utility reading), a line that carries an invoice, or a
 * month that is not open: replacing an actual later does not move a line that has taken the earlier one, which is corrected
 * through the line. A household with no cost linked to the mortgage has nothing here to change.
 */
final readonly class ApplyMortgageActual
{
    public function __construct(private LineEditor $editor, private MonthRefresher $refresher) {}

    public function handle(MortgageActualSaved $event): void
    {
        $mortgage = $event->actual->part->mortgage;
        $household = $mortgage->household;
        $month = $event->actual->month;

        $item = CostItem::query()->where('household_id', $household->id)->where('mortgage_id', $mortgage->id)->first();

        if (! $item instanceof CostItem) {
            return;
        }

        // The projection is worked out once for the refresh and for the sum of the month.
        $amounts = MonthAmounts::for($household);

        $months = CostMonth::query()
            ->where('household_id', $household->id)
            ->where('status', MonthStatus::Open->value)
            ->where('month', '>=', $month->toDateString())
            ->orderBy('month')
            ->get();

        foreach ($months as $open) {
            $this->refresher->refresh($open, $amounts);
        }

        $paid = $this->paidIn($amounts, $item, $month);
        $own = $months->first(fn (CostMonth $open): bool => $open->month->toDateString() === $month->toDateString());

        if ($paid instanceof Money && $own instanceof CostMonth) {
            $this->setActual($own, $item, $paid);
        }
    }

    /**
     * What the bank was paid in the month, when every part that is active in it has reported: the month's planned amount of
     * the item carries it as the amount already paid.
     */
    private function paidIn(MonthAmounts $amounts, CostItem $item, CarbonImmutable $month): ?Money
    {
        foreach ($amounts->forMonth($month) as $amount) {
            if ($amount->item->id === $item->id) {
                return $amount->actual;
            }
        }

        return null;
    }

    /**
     * Sets the actual of the item's line in the month under the month's lock, unless the month has been closed since, or the
     * line has an actual or an invoice.
     */
    private function setActual(CostMonth $month, CostItem $item, Money $paid): void
    {
        DB::transaction(function () use ($month, $item, $paid): void {
            $locked = MonthLock::acquire($month);

            if ($locked->status !== MonthStatus::Open) {
                return;
            }

            $line = $locked->lines()->where('cost_item_id', $item->id)->lockForUpdate()->first();

            if (! $line instanceof CostMonthLine || $line->actual_minor !== null || $line->invoice_import_id !== null) {
                return;
            }

            try {
                $this->editor->update($line, ['actual_minor' => $paid->minor]);
            } catch (ValidationException) {
                // More from savings than the bank's amount: the line stays as it is, for a person to correct.
            }
        });
    }
}
