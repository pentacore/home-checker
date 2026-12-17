<?php

declare(strict_types=1);

namespace App\Mortgage\Listeners;

use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\MonthAmounts;
use App\Costs\MonthRefresher;
use App\Costs\MonthStatus;
use App\Mortgage\Events\MortgageActualSaved;

/**
 * The bank's saved figures reach the Loan line, the cost linked to the mortgage. They change the balance every later month
 * starts from, so the open months from the actual's month on are planned again by the refresher, which also settles the
 * actual of the line: when every part that is active in a month has reported, the sum is what the Loan line counts as paid (its
 * actual, set through the line editor and marked `actual_from_mortgage`), and a corrected sum replaces it; when not every part
 * has, a line the bank's figures set goes back to its plan. The same refresh runs when an actual is deleted.
 *
 * Only a line the bank's figures set is moved: an actual a person typed (even an equal one), an invoice's and a closed
 * month's are never touched. A household with no cost linked to the mortgage has nothing here to change.
 */
final readonly class ApplyMortgageActual
{
    public function __construct(private MonthRefresher $refresher) {}

    public function handle(MortgageActualSaved $event): void
    {
        $mortgage = $event->actual->part->mortgage;
        $household = $mortgage->household;

        if (! CostItem::query()->where('household_id', $household->id)->where('mortgage_id', $mortgage->id)->exists()) {
            return;
        }

        // The projection is worked out once for all the months.
        $amounts = MonthAmounts::for($household);

        $months = CostMonth::query()
            ->where('household_id', $household->id)
            ->where('status', MonthStatus::Open->value)
            ->where('month', '>=', $event->actual->month->toDateString())
            ->orderBy('month')
            ->get();

        foreach ($months as $open) {
            $this->refresher->refresh($open, $amounts);
        }
    }
}
