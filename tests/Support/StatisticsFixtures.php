<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Households\Household;
use DateTimeImmutable;

/**
 * Closed months with the lines they froze, the way `MonthCloser` leaves them, for the tests of the statistics pages.
 */
final class StatisticsFixtures
{
    /**
     * A stored month of the household with its lines: closed and frozen, unless `open` is set in `$attributes`.
     *
     * Each line is `name`, `group`, `base` (minor units, SEK) and optionally `partner` (its frozen partner part) and `savings`.
     * The month's shared total and calculated transfer follow the lines; the shared total can be given in `$attributes`, and so can an
     * override with its reason (`override_minor`, `override_reason`).
     *
     * @param  list<array<string, mixed>>  $lines
     * @param  array<string, mixed>  $attributes
     */
    public static function month(Household $household, string $month, array $lines, array $attributes = []): CostMonth
    {
        $open = (bool) ($attributes['open'] ?? false);
        unset($attributes['open']);
        $transfer = array_intersect_key($attributes, ['override_minor' => true, 'override_reason' => true]);
        $attributes = array_diff_key($attributes, $transfer);

        $shared = array_sum(array_map(fn (array $line): int => $line['base'] - ($line['savings'] ?? 0), $lines));
        $partner = array_sum(array_map(fn (array $line): int => $line['partner'] ?? 0, $lines));

        $row = CostMonth::factory()->for($household)->participant($open ? $transfer : ['calculated_minor' => $partner, ...$transfer])->create([
            'month' => $month.'-01',
            ...($open ? [] : ['shared_total_minor' => $shared]),
            ...$attributes,
        ]);

        if (! $open) {
            $row->forceFill(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $row->payer_id])->save();
        }

        foreach ($lines as $position => $line) {
            $factory = CostMonthLine::factory()->for($row, 'month');
            ($open ? $factory : $factory->frozen('0.5000000000', $line['partner'] ?? 0))->create([
                'cost_item_id' => isset($line['item']) ? $line['item']->id : null,
                'item_name' => $line['name'],
                'group_name' => $line['group'],
                'currency' => 'SEK',
                'planned_minor' => $line['base'],
                'actual_minor' => null,
                'base_minor' => $line['base'],
                'from_savings_minor' => $line['savings'] ?? 0,
                'sort_order' => $position,
            ]);
        }

        return $row;
    }

    /**
     * Closed months from `$from` to `$to` (`YYYY-MM`), each with the same three lines in two groups; the rent rises by 1 000
     * kronor a month after `$raiseAfter`.
     */
    public static function months(Household $household, string $from, string $to, ?string $raiseAfter = null): void
    {
        $cursor = new DateTimeImmutable($from.'-01');
        $last = new DateTimeImmutable($to.'-01');

        while ($cursor <= $last) {
            $key = $cursor->format('Y-m');
            $rent = 784550 + ($raiseAfter !== null && $key > $raiseAfter ? 100000 : 0);

            self::month($household, $key, [
                ['name' => 'Avgift', 'group' => 'Boende', 'base' => $rent, 'partner' => 290000],
                ['name' => 'El', 'group' => 'Boende', 'base' => 120000, 'partner' => 45000, 'savings' => 20000],
                ['name' => 'Mat', 'group' => 'Mat', 'base' => 500000, 'partner' => 250000],
            ]);

            $cursor = $cursor->modify('+1 month');
        }
    }
}
