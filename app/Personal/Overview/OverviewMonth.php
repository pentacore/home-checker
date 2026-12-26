<?php

declare(strict_types=1);

namespace App\Personal\Overview;

use App\Money\Money;
use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * Where one person's money went in a month. The rows are what is known; as long as anything is `missing` there is neither a
 * total nor an explanation. `running` says that it is the present month.
 *
 * `incomplete` says that a cost of the household has no figure yet and counts as zero, as in Kvar: the total is shown, with
 * that said. `withoutFigure` names those costs, for whoever sees the household's costs. Never compare an incomplete month
 * with another one, nor one without a total or the running one: the difference would be of what is known and not of what was
 * spent.
 */
final readonly class OverviewMonth
{
    /**
     * @param  list<OverviewRow>  $rows  the largest first, then what has no category, then the adjustment
     * @param  list<Missing>  $missing
     * @param  list<string>  $withoutFigure
     */
    public function __construct(
        public CarbonImmutable $month,
        #[SensitiveParameter] public array $rows,
        #[SensitiveParameter] public ?Money $total,
        #[SensitiveParameter] public array $missing,
        public bool $incomplete,
        #[SensitiveParameter] public array $withoutFigure,
        public bool $running,
        #[SensitiveParameter] public ?Explanation $explanation,
    ) {}
}
