<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;
use InvalidArgumentException;

/**
 * Splits costs between the payer and the partner, and adds a month up. Pure: money in, money out.
 *
 * Each line's partner part is rounded half up to the öre; the transfer is the sum of the partner parts rounded up
 * once to the household's step; the payer carries the shared amount less that transfer. Nothing is rounded
 * twice, so every total can be explained line by line.
 */
final class SplitCalculator
{
    /**
     * Splits one line: the shared amount is the cost less what comes from savings, the partner's part is that at
     * `$partnerRatio` (a decimal string from 0 to 1) rounded half up to a whole minor unit, and the payer's part is the rest.
     *
     * The rule is the one the ratio was taken from; the ratio alone decides the split.
     *
     * @throws InvalidArgumentException when the savings are above the cost, below zero, or the ratio is not from 0 to 1
     */
    public static function lineShare(Money $base, Money $fromSavings, SplitRule $rule, string $partnerRatio): LineShare
    {
        throw_if($fromSavings->minor < 0, InvalidArgumentException::class, 'Savings cannot be below zero.');

        $shared = $base->minus($fromSavings);

        throw_if($shared->minor < 0, InvalidArgumentException::class, 'Savings cannot be above the cost.');
        throw_if(
            preg_match('/^\d+(?:\.\d+)?$/D', $partnerRatio) !== 1 || ! is_numeric($partnerRatio) || bccomp($partnerRatio, '1', 20) > 0,
            InvalidArgumentException::class,
            sprintf('"%s" is not a ratio from 0 to 1 as a decimal string (%s).', $partnerRatio, $rule->value),
        );

        $partnerPart = $shared->multiplyBy($partnerRatio);

        return new LineShare($shared, $partnerPart, $shared->minus($partnerPart), $partnerRatio);
    }

    /**
     * Adds a month up. `$total` is the full cost of the month and `$fromSavings` the part of it that is paid from
     * savings, so the shared amount is their difference and must be what the lines share. The calculated transfer is the
     * partner parts rounded up to a multiple of `$rounding`; an `$override` replaces it as the transfer and says why
     * in `$reason`, and the calculated one is kept beside it.
     *
     * @param  list<LineShare>  $shares
     *
     * @throws InvalidArgumentException when the lines do not share exactly what the month shares
     */
    public static function monthTotals(array $shares, Money $total, Money $fromSavings, Money $rounding, ?Money $override, ?string $reason): MonthTotals
    {
        $shared = $total->minus($fromSavings);
        $linesShared = Money::zero($total->currency);
        $partnerParts = Money::zero($total->currency);

        foreach ($shares as $share) {
            $linesShared = $linesShared->plus($share->shared);
            $partnerParts = $partnerParts->plus($share->partnerPart);
        }

        throw_unless($linesShared->equals($shared), InvalidArgumentException::class, 'The lines do not share what the month shares.');

        $calculated = $partnerParts->ceilToMultipleOf($rounding);
        $transfer = $override ?? $calculated;

        return new MonthTotals(
            total: $total,
            fromSavings: $fromSavings,
            shared: $shared,
            partnerParts: $partnerParts,
            calculatedTransfer: $calculated,
            transfer: $transfer,
            payerRemainder: $shared->minus($transfer),
            overrideReason: $override instanceof Money ? $reason : null,
            override: $override,
        );
    }
}
