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
 *
 * Meant to be asked for every month: an answer is kept, and a growth that is asked for month after month is carried on from
 * the powers of the month before instead of raised again, so a hundred years cost a hundred small multiplications.
 */
final class ValuationPath
{
    /**
     * @param  list<array{on: string, minor: int, counts: bool}>  $valuations  The stored valuations, earliest first.
     * @param  list<Assumption>  $assumptions  The valuation assumptions, earliest month first (the order of the list for equal months).
     */
    public function __construct(
        private readonly array $valuations,
        private readonly array $assumptions,
        private readonly string $currency,
    ) {}

    /** @var array<string, int|null> The value of each month asked for. */
    private array $answers = [];

    /** @var array<int, int|null> The value each assumption starts from, by its place in the list. */
    private array $anchors = [];

    /** @var array<int, array{months: int, numerator: numeric-string, denominator: numeric-string}> The powers of the ratio of each growth, as far as it has been asked for. */
    private array $powers = [];

    /**
     * The value in a month, or null when no valuation has been stored before it and no assumption sets one.
     */
    public function at(CarbonImmutable $month): ?Money
    {
        $key = $month->toDateString();

        if (! array_key_exists($key, $this->answers)) {
            $this->answers[$key] = $this->minorAt($month, count($this->assumptions));
        }

        $minor = $this->answers[$key];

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

            if (! array_key_exists($index, $this->anchors)) {
                $this->anchors[$index] = $this->minorAt($assumption->month, $index);
            }

            $anchor = $this->anchors[$index];

            if ($anchor === null || $assumption->annualGrowthPercent === null) {
                return null;
            }

            return $this->grown($index, $anchor, $assumption->annualGrowthPercent, (int) $assumption->month->diffInMonths($month));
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
     * percent as an integer of ten thousandths so that nothing is approximated, rounded half up once. The powers of the
     * growth `$index` are kept: a later month is reached by multiplying on, an earlier one is raised again.
     *
     * @param  numeric-string  $percent
     */
    private function grown(int $index, int $amount, string $percent, int $months): int
    {
        $numerator = bcadd('12000000', bcmul($percent, '10000', 0), 0);
        $state = $this->powers[$index] ?? null;

        if ($state === null || $state['months'] > $months) {
            $state = ['months' => $months, 'numerator' => bcpow($numerator, (string) $months, 0), 'denominator' => bcpow('12000000', (string) $months, 0)];
        } else {
            while ($state['months'] < $months) {
                $state['numerator'] = bcmul($state['numerator'], $numerator, 0);
                $state['denominator'] = bcmul($state['denominator'], '12000000', 0);
                $state['months']++;
            }
        }

        $this->powers[$index] = $state;
        $product = bcmul((string) $amount, $state['numerator'], 0);
        $rounded = bcdiv(bcadd(bcmul($product, '2', 0), $state['denominator'], 0), bcmul($state['denominator'], '2', 0), 0);

        return bccomp($rounded, (string) MortgageLimits::MAX_MINOR, 0) > 0 ? MortgageLimits::MAX_MINOR : (int) $rounded;
    }
}
