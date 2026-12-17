<?php

declare(strict_types=1);

namespace App\Mortgage;

use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What the home is worth in a month under a scenario: the latest stored valuation of any kind on or before the end of the
 * month, changed by the scenario's `valuation` assumptions. An entry with an amount sets the value from its month; an
 * entry with a yearly growth grows the value its month started with by that percent a year, compounded monthly (a twelfth of
 * the percent each month), exactly and rounded half up once. A later entry replaces an earlier one from its month. The
 * value never passes the largest amount the mortgage holds.
 */
final readonly class ValuationPath
{
    /**
     * @param  list<array{on: string, minor: int}>  $valuations  The stored valuations, earliest first.
     * @param  list<Assumption>  $assumptions  The valuation assumptions, earliest month first (the order of the list for equal months).
     */
    public function __construct(
        private array $valuations,
        private array $assumptions,
        private string $currency,
    ) {}

    /**
     * The value in a month, or null when no valuation has been stored before it and no assumption sets one.
     */
    public function at(CarbonImmutable $month): ?Money
    {
        $minor = $this->minorAt($month, count($this->assumptions));

        return $minor === null ? null : Money::of($minor, $this->currency);
    }

    /**
     * The value in a month under the first `$count` assumptions only.
     */
    private function minorAt(CarbonImmutable $month, int $count): ?int
    {
        for ($index = $count - 1; $index >= 0; $index--) {
            $assumption = $this->assumptions[$index];

            if ($assumption->month->greaterThan($month)) {
                continue;
            }

            if ($assumption->amountMinor !== null) {
                return $assumption->amountMinor;
            }

            $anchor = $this->minorAt($assumption->month, $index);

            if ($anchor === null || $assumption->annualGrowthPercent === null) {
                return null;
            }

            return $this->grown($anchor, $assumption->annualGrowthPercent, (int) $assumption->month->diffInMonths($month));
        }

        $end = $month->endOfMonth()->toDateString();
        $found = null;

        foreach ($this->valuations as $valuation) {
            if ($valuation['on'] <= $end) {
                $found = $valuation['minor'];
            }
        }

        return $found;
    }

    /**
     * The amount after `$months` months of `$percent` a year: `amount x ((1200 + percent) / 1200) ^ months`, with the
     * percent as an integer of ten thousandths so that nothing is approximated, rounded half up once.
     *
     * @param  numeric-string  $percent
     */
    private function grown(int $amount, string $percent, int $months): int
    {
        $numerator = bcadd('12000000', bcmul($percent, '10000', 0), 0);
        $numeratorPower = bcpow($numerator, (string) $months, 0);
        $denominatorPower = bcpow('12000000', (string) $months, 0);
        $product = bcmul((string) $amount, $numeratorPower, 0);
        $rounded = bcdiv(bcadd(bcmul($product, '2', 0), $denominatorPower, 0), bcmul($denominatorPower, '2', 0), 0);

        return bccomp($rounded, (string) MortgageLimits::MAX_MINOR, 0) > 0 ? MortgageLimits::MAX_MINOR : (int) $rounded;
    }
}
