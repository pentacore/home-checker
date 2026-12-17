<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * A projection as the API shows it: the months of a window of it, never more than `MAX_MONTHS` (50 years) of months, or
 * `MAX_PART_MONTHS` (10 years) when the rows of each part come with them, so that a response stays small whichever loan is
 * asked about. The payoff month and the total interest always cover the whole projection, not the window.
 */
final readonly class ProjectionView
{
    /** The most months listed in a response. */
    public const int MAX_MONTHS = 600;

    /** The most months listed when every month carries the rows of its parts. */
    public const int MAX_PART_MONTHS = 120;

    /**
     * @param  list<array{month: CarbonImmutable, balance: Money, lump_sum: Money, interest: Money, amortisation: Money, payment: Money}>  $months  The listed months.
     * @param  array<string, list<ProjectedMonth>>  $partRows  The parts' rows of the listed months by month (`Y-m-d`); empty unless asked for.
     */
    public function __construct(
        public MortgageScenario $scenario,
        public Projection $projection,
        public array $months,
        public array $partRows,
        public ?CarbonImmutable $nextFrom,
    ) {}

    /**
     * The window of a projection from `$from` (its first month when null), with the part rows when asked for.
     */
    public static function of(MortgageScenario $scenario, Projection $projection, ?CarbonImmutable $from, bool $withParts, ?int $cap = null): self
    {
        $limit = $cap ?? ($withParts ? self::MAX_PART_MONTHS : self::MAX_MONTHS);
        $listed = [];
        $next = null;

        foreach ($projection->totals() as $totals) {
            if ($from instanceof CarbonImmutable && $totals['month']->lessThan($from)) {
                continue;
            }

            if (count($listed) >= $limit) {
                $next = $totals['month'];
                break;
            }

            $listed[] = $totals;
        }

        $partRows = [];

        if ($withParts && $listed !== []) {
            $first = $listed[0]['month'];
            $last = $listed[count($listed) - 1]['month'];

            foreach ($projection->months as $row) {
                if ($row->month->greaterThanOrEqualTo($first) && $row->month->lessThanOrEqualTo($last)) {
                    $partRows[$row->month->toDateString()][] = $row;
                }
            }
        }

        return new self($scenario, $projection, $listed, $partRows, $next);
    }
}
