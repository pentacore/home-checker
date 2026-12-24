<?php

declare(strict_types=1);

namespace App\Costs;

use App\Money\Money;
use InvalidArgumentException;

/**
 * Splits costs between the payer and any number of others, and adds a month up. Pure: money in, money out.
 *
 * Each line gives every non-payer sharer a part, rounded half up to the öre. Fixed contributions lower the costs of all
 * sharers in proportion to their parts; what is left of a sharer's parts is rounded up once to the household's step.
 * The payer carries the shared amount less all transfers.
 */
final class MonthSplitter
{
    /**
     * The ratio of each non-payer when the sharers, the payer among them, divide a cost equally: one over their number
     * as a decimal string with ten decimals, rounded half up.
     *
     * @param  list<int>  $sharerIds
     * @return array<int, string>
     */
    public static function equalRatios(array $sharerIds, int $payerId): array
    {
        $ratios = [];

        foreach ($sharerIds as $sharerId) {
            if ($sharerId !== $payerId) {
                // Half of the last decimal is added before bcmath truncates, which is the rounding.
                $ratios[$sharerId] = bcadd(bcdiv('1', (string) count($sharerIds), 11), '0.00000000005', 10);
            }
        }

        return $ratios;
    }

    /**
     * Splits one line: the shared amount is the cost less what comes from savings, each non-payer's part is that at
     * their ratio (a decimal string from 0 to 1) rounded half up to a whole minor unit, and the payer's part is the rest.
     *
     * @param  array<int, string>  $ratios  Keyed by user id, non-payer sharers only.
     *
     * @throws InvalidArgumentException when the savings are above the cost or below zero, a ratio is not from 0 to 1,
     *                                  or the ratios add up to more than 1
     */
    public static function line(Money $base, Money $fromSavings, array $ratios): LineSplit
    {
        throw_if($fromSavings->minor < 0, InvalidArgumentException::class, 'Savings cannot be below zero.');

        $shared = $base->minus($fromSavings);

        throw_if($shared->minor < 0, InvalidArgumentException::class, 'Savings cannot be above the cost.');

        $parts = [];
        $payerPart = $shared;
        $sum = '0';

        foreach ($ratios as $userId => $ratio) {
            throw_if(
                preg_match('/^\d+(?:\.\d+)?$/D', $ratio) !== 1 || ! is_numeric($ratio) || bccomp($ratio, '1', 20) > 0,
                InvalidArgumentException::class,
                sprintf('"%s" is not a ratio from 0 to 1 as a decimal string.', $ratio),
            );

            $sum = bcadd($sum, $ratio, 20);
            $parts[$userId] = $shared->multiplyBy($ratio);
            $payerPart = $payerPart->minus($parts[$userId]);
        }

        throw_if(bccomp($sum, '1', 20) > 0, InvalidArgumentException::class, 'The ratios add up to more than 1.');

        return new LineSplit($shared, $parts, $ratios, $payerPart);
    }

    /**
     * Adds a month up. `$total` is the full cost of the month and `$fromSavings` the part of it that is paid from
     * savings, so the shared amount is their difference and must be what the lines share.
     *
     * A sharer's calculated transfer is their parts less their reduction, rounded up to a multiple of `$rounding`; a
     * fixed contribution is not rounded, and a closed month's stored figure stands as it is. An override replaces only
     * that person's transfer: it enters neither the reduction nor another person's figures.
     *
     * @param  list<LineSplit>  $lines
     * @param  list<Participant>  $participants  The non-payers.
     *
     * @throws InvalidArgumentException when the lines do not share exactly what the month shares, a line has a part
     *                                  for someone who is not on a share, or a fixed contribution has no amount or
     *                                  one below zero
     */
    public static function month(array $lines, Money $total, Money $fromSavings, Money $rounding, array $participants): MonthSplit
    {
        $zero = Money::zero($total->currency);
        $shared = $total->minus($fromSavings);
        $linesShared = $zero;

        foreach ($lines as $line) {
            $linesShared = $linesShared->plus($line->shared);
        }

        throw_unless($linesShared->equals($shared), InvalidArgumentException::class, 'The lines do not share what the month shares.');

        usort($participants, fn (Participant $a, Participant $b): int => $a->userId <=> $b->userId);

        $fixedTotal = $zero;
        $onShare = [];

        foreach ($participants as $participant) {
            if ($participant->kind === ContributionKind::Share) {
                $onShare[$participant->userId] = true;
            }

            if ($participant->kind === ContributionKind::Fixed) {
                $fixedTotal = $fixedTotal->plus(self::fixedAmount($participant));
            }
        }

        // A part nobody transfers would silently fall on the payer.
        foreach ($lines as $line) {
            throw_if(array_diff_key($line->parts, $onShare) !== [], InvalidArgumentException::class, 'A line has a part for someone who is not on a share.');
        }

        // The fixed contributions can lower the costs to nothing, never below.
        $lowering = $fixedTotal->minor > $shared->minor ? $shared : $fixedTotal;
        $transfers = [];
        $payerRemainder = $shared;

        foreach ($participants as $participant) {
            $parts = $zero;

            foreach ($lines as $line) {
                $parts = $parts->plus($line->parts[$participant->userId] ?? $zero);
            }

            $reduction = self::reduction($lowering, $parts, $shared);
            $calculated = $participant->frozen ?? ($participant->kind === ContributionKind::Fixed
                ? self::fixedAmount($participant)
                : $parts->minus($reduction)->ceilToMultipleOf($rounding));
            $effective = $participant->override ?? $calculated;
            $payerRemainder = $payerRemainder->minus($effective);

            $transfers[] = new MemberTransfer(
                userId: $participant->userId,
                kind: $participant->kind,
                parts: $parts,
                reduction: $reduction,
                calculated: $calculated,
                override: $participant->override,
                overrideReason: $participant->override instanceof Money ? $participant->overrideReason : null,
                effective: $effective,
                receivedAt: $participant->receivedAt,
            );
        }

        return new MonthSplit($total, $fromSavings, $shared, $fixedTotal, $transfers, $payerRemainder);
    }

    private static function fixedAmount(Participant $participant): Money
    {
        throw_unless($participant->fixed instanceof Money, InvalidArgumentException::class, 'A fixed contribution needs an amount.');

        throw_if($participant->fixed->minor < 0, InvalidArgumentException::class, 'A fixed contribution cannot be below zero.');

        return $participant->fixed;
    }

    /**
     * A sharer's part of what the fixed contributions lower the costs by: `$lowering * $parts / $shared`, rounded half
     * up to a whole minor unit. None of the three is below zero.
     */
    private static function reduction(Money $lowering, Money $parts, Money $shared): Money
    {
        if ($shared->isZero()) {
            return $shared;
        }

        // Twice the fraction plus one half, over twice the divisor: bcdiv truncates, which is then the rounding.
        $twice = bcmul(bcmul((string) $lowering->minor, (string) $parts->minor, 0), '2', 0);
        $divisor = bcmul((string) $shared->minor, '2', 0);

        return Money::of((int) bcdiv(bcadd($twice, (string) $shared->minor, 0), $divisor, 0), $shared->currency);
    }
}
