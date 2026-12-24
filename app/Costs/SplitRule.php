<?php

declare(strict_types=1);

namespace App\Costs;

/**
 * How a cost is split between the people who share the costs, the payer among them.
 */
enum SplitRule: string
{
    case IncomeShare = 'income_share';
    case Equal = 'equal';

    /**
     * Each non-payer sharer's ratio of a cost as a decimal string with ten decimals, keyed by user id. They never add
     * up to more than 1: the income shares of all sharers are exactly 1 together and none is below zero.
     *
     * @param  array<int, string>  $incomeShares  The sharers' income shares, keyed by user id (the shape of `IncomeShare::fromIncomes`).
     * @param  list<int>  $sharerIds  The payer among them.
     * @return array<int, string>
     */
    public function ratios(array $incomeShares, array $sharerIds, int $payerId): array
    {
        if ($this === self::Equal) {
            return MonthSplitter::equalRatios($sharerIds, $payerId);
        }

        $ratios = [];

        foreach ($sharerIds as $sharerId) {
            if ($sharerId !== $payerId) {
                $ratios[$sharerId] = $incomeShares[$sharerId];
            }
        }

        return $ratios;
    }
}
