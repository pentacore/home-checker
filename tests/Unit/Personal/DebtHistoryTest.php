<?php

declare(strict_types=1);

use App\Personal\Debts\HistoryMonth;
use Carbon\CarbonImmutable;

/** A month that began and ended with 1 000, paid with 100 unless said. */
function historyMonth(int $started = 0, int $moved = 0, int $new = 0, int $paid = 10000, int $overpaid = 0, int $planned = 10000, bool $byPlan = false): HistoryMonth
{
    return new HistoryMonth(CarbonImmutable::parse('2026-12-01'), 100000, $started, $moved, $new, 0, 0, $paid, $overpaid, 100000 + $started + $moved + $new - $paid, $planned, $byPlan, false);
}

it('leaves what started to be followed and what moved out of the change', function (): void {
    expect(historyMonth()->changeMinor())->toBe(-10000)
        ->and(historyMonth(new: 25000)->changeMinor())->toBe(15000)
        ->and(historyMonth(started: 500000)->changeMinor())->toBe(-10000)
        ->and(historyMonth(moved: 500000)->changeMinor())->toBe(-10000)
        ->and(historyMonth(moved: -100000, paid: 0)->changeMinor())->toBe(0);
});

it('compares what was paid with the plan only when it is known', function (): void {
    expect(historyMonth(paid: 15000)->abovePlanMinor())->toBe(5000)
        ->and(historyMonth(paid: 15000)->isBelowPlan())->toBeFalse()
        ->and(historyMonth(paid: 4000)->abovePlanMinor())->toBe(0)
        ->and(historyMonth(paid: 4000)->isBelowPlan())->toBeTrue()
        ->and(historyMonth()->abovePlanMinor())->toBe(0)
        ->and(historyMonth()->isBelowPlan())->toBeFalse()
        ->and(historyMonth(paid: 15000, byPlan: true)->abovePlanMinor())->toBe(0)
        ->and(historyMonth(paid: 4000, byPlan: true)->isBelowPlan())->toBeFalse();
});

it('takes nothing paid too much as above the plan, and no one who paid it as below', function (): void {
    expect(historyMonth(paid: 4000, overpaid: 11000)->abovePlanMinor())->toBe(0)
        ->and(historyMonth(paid: 4000, overpaid: 6000)->isBelowPlan())->toBeFalse()
        ->and(historyMonth(paid: 4000, overpaid: 5999)->isBelowPlan())->toBeTrue();
});
