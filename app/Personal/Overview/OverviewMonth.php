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
 * that said. `withoutFigure` names those costs, for whoever sees the household's costs. A person whose transfer is settled, by
 * hand or by the household's closing, is told too when they see them. Never compare an incomplete month
 * with another one, nor one without a total or the running one: the difference would be of what is known and not of what was
 * spent.
 *
 * `sharesUnknown` says that the household is one row because its costs cannot be shared out yet. It is false when the row is all
 * there is to see, as for a contributor or a fixed amount.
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
        public bool $sharesUnknown,
        public bool $countsLedger,
    ) {}
}
