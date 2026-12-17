<?php

declare(strict_types=1);

namespace App\Mortgage;

use Carbon\CarbonImmutable;

/**
 * Scenarios projected side by side, as the API shows them: each one's months of the same window (at most
 * `ProjectionView::MAX_MONTHS`), its payoff month and total interest over its whole projection, and what each costs more
 * or less than the first.
 */
final readonly class ComparisonView
{
    /**
     * @param  list<ProjectionView>  $views  The first is the one the others are compared against.
     */
    public function __construct(
        public array $views,
        public ?CarbonImmutable $nextFrom,
    ) {}

    /**
     * The scenarios' projections, in the order given, listed from `$from` (the earliest month of any of them when null).
     *
     * @param  list<array{0: MortgageScenario, 1: Projection}>  $projections
     */
    public static function of(array $projections, ?CarbonImmutable $from): self
    {
        $first = $from;

        if (! $first instanceof CarbonImmutable) {
            foreach ($projections as [, $projection]) {
                $month = $projection->months[0]->month ?? null;

                if ($month instanceof CarbonImmutable && (! $first instanceof CarbonImmutable || $month->lessThan($first))) {
                    $first = $month;
                }
            }
        }

        $views = [];
        $next = null;

        foreach ($projections as [$scenario, $projection]) {
            $view = ProjectionView::of($scenario, $projection, $first, false);
            $views[] = $view;

            if ($view->nextFrom instanceof CarbonImmutable && (! $next instanceof CarbonImmutable || $view->nextFrom->lessThan($next))) {
                $next = $view->nextFrom;
            }
        }

        return new self($views, $next);
    }

    /**
     * How many whole months a view's payoff is after the first view's (negative when it is paid off sooner); null when one of
     * the two is not paid off within the projection.
     */
    public function payoffDifferenceMonths(ProjectionView $view): ?int
    {
        $own = $view->projection->payoffMonth();
        $base = $this->views[0]->projection->payoffMonth();

        if (! $own instanceof CarbonImmutable || ! $base instanceof CarbonImmutable) {
            return null;
        }

        return ($own->year * 12 + $own->month) - ($base->year * 12 + $base->month);
    }
}
