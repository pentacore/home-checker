<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use InvalidArgumentException;
use SensitiveParameter;

/**
 * What a loan costs each month when the same amount is to pay it off in a given time, and what is left of it on the way. A pure
 * calculation in whole minor units, for a lender that shows only the original amount, the interest and the time. The amount is
 * rounded to the nearest one, so a little can be left when the time is over; the lender may round in another way or add fees.
 */
final readonly class LoanInstalment
{
    public const int MAX_MONTHS = 600;

    private function __construct(
        #[SensitiveParameter] public int $monthlyMinor,
        #[SensitiveParameter] public int $leftMinor,
    ) {}

    /**
     * @param  string  $percent  the nominal yearly interest, with at most four decimals
     * @param  int  $months  all of the time, from the first payment to the last
     * @param  int  $paid  how many of the payments are made, each of the same amount
     */
    public static function of(#[SensitiveParameter] int $originalMinor, #[SensitiveParameter] string $percent, int $months, int $paid = 0): self
    {
        throw_if($originalMinor < 1, InvalidArgumentException::class, 'A loan is above zero from the start.');
        throw_if($months < 1 || $months > self::MAX_MONTHS, InvalidArgumentException::class, 'A loan is paid off in 1 to '.self::MAX_MONTHS.' months.');
        throw_if($paid < 0 || $paid > $months, InvalidArgumentException::class, 'The payments made are at most as many as the months.');

        $monthly = self::monthly($originalMinor, $percent, $months);

        return new self($monthly, $paid === $months ? 0 : self::left($originalMinor, $percent, $monthly, $paid));
    }

    /**
     * original x r / (1 - (1 + r)^-months), rounded half up and at least 1. With r as the fraction t / q it is the original x t x
     * (q + t)^months over q x ((q + t)^months - q^months), so that all but the last division is exact.
     */
    private static function monthly(#[SensitiveParameter] int $originalMinor, #[SensitiveParameter] string $percent, int $months): int
    {
        $rate = bcmul(DebtMath::decimal($percent), '10000', 0);
        $whole = bcdiv(DebtMath::MONTHLY, '2', 0);

        if ($rate === '0') {
            return max(1, self::rounded((string) $originalMinor, (string) $months));
        }

        $grown = bcpow(bcadd($whole, $rate, 0), (string) $months, 0);

        return max(1, self::rounded(
            bcmul(bcmul((string) $originalMinor, $rate, 0), $grown, 0),
            bcmul($whole, bcsub($grown, bcpow($whole, (string) $months, 0), 0), 0),
        ));
    }

    /**
     * What is owed after so many payments: each month's interest is added, rounded as in the projection of a loan, and the
     * payment is taken away.
     */
    private static function left(#[SensitiveParameter] int $originalMinor, #[SensitiveParameter] string $percent, #[SensitiveParameter] int $monthlyMinor, int $paid): int
    {
        $owed = $originalMinor;

        for ($payment = 0; $payment < $paid; $payment++) {
            $owed = max(0, $owed + DebtMath::part($owed, $percent, DebtMath::MONTHLY) - $monthlyMinor);
        }

        return $owed;
    }

    /**
     * A quotient of whole numbers, rounded half up.
     *
     * @param  numeric-string  $dividend
     * @param  numeric-string  $divisor
     */
    private static function rounded(#[SensitiveParameter] string $dividend, #[SensitiveParameter] string $divisor): int
    {
        // Twice the dividend plus the divisor, over twice the divisor: bcdiv truncates, which is then the rounding.
        return (int) bcdiv(bcadd(bcmul($dividend, '2', 0), $divisor, 0), bcmul($divisor, '2', 0), 0);
    }
}
