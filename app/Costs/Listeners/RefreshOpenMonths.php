<?php

declare(strict_types=1);

namespace App\Costs\Listeners;

use App\Costs\CostMonth;
use App\Costs\Events\CostRulesChanged;
use App\Costs\MonthAmounts;
use App\Costs\MonthRefresher;
use App\Costs\MonthStatus;

/**
 * A change of the cost rules reaches every open month of the household at or after the month it takes effect in. It
 * runs in the request that changed the rule, inside its transaction if there is one, and never touches a closed month.
 */
final readonly class RefreshOpenMonths
{
    public function __construct(private MonthRefresher $refresher) {}

    public function handle(CostRulesChanged $event): void
    {
        $months = CostMonth::query()
            ->where('household_id', $event->household->id)
            ->where('status', MonthStatus::Open->value)
            ->where('month', '>=', $event->fromMonth->startOfMonth()->toDateString())
            ->orderBy('month')
            ->get();

        if ($months->isEmpty()) {
            return;
        }

        // The household's rules and the mortgage's projection are read once for all the months.
        $amounts = MonthAmounts::for($event->household);

        foreach ($months as $month) {
            $this->refresher->refresh($month, $amounts);
        }
    }
}
