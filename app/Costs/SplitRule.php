<?php

declare(strict_types=1);

namespace App\Costs;

/**
 * How a cost is split between the payer and the partner.
 */
enum SplitRule: string
{
    case IncomeShare = 'income_share';
    case Equal = 'equal';

    /**
     * The partner's share of a cost as a decimal string with ten decimals.
     *
     * @param  array<int, string>  $incomeShares  The members' income shares, keyed by user id (the shape of `IncomeShare::forMonth`).
     */
    public function partnerRatio(array $incomeShares, int $partnerId): string
    {
        return match ($this) {
            self::Equal => '0.5000000000',
            self::IncomeShare => $incomeShares[$partnerId],
        };
    }
}
