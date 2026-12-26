<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use SensitiveParameter;

/**
 * How much of what is paid to a card is purchases that are written down already, so that they are not counted again with the
 * bill. A purchase is covered by what is paid from the month after it, and waits for the next payment when that is not enough.
 */
final class CardCover
{
    /**
     * Give both from the first purchase on: what is left out is neither waiting nor paid. All amounts are in one currency.
     *
     * @param  array<string, int>  $purchases  by month (`Y-m`)
     * @param  array<string, int>  $payments  by month (`Y-m`)
     * @return array<string, int> the covered part of each payment, in month order
     */
    public static function of(#[SensitiveParameter] array $purchases, #[SensitiveParameter] array $payments): array
    {
        $months = array_keys($purchases + $payments);
        sort($months, SORT_STRING);
        $waiting = 0;
        $covered = [];

        foreach ($months as $month) {
            if (isset($payments[$month])) {
                $covered[$month] = min($waiting, $payments[$month]);
                $waiting -= $covered[$month];
            }

            $waiting += $purchases[$month] ?? 0;
        }

        return $covered;
    }
}
