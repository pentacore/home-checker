<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use SensitiveParameter;

/**
 * One of several loans that are paid together.
 */
final readonly class LoanTerms
{
    /**
     * @param  array<string, int>  $balances  by month (`Y-m`): what was owed before that month's payment, at least one; the
     *                                        loan starts in the month of the first
     * @param  list<LoanRate>  $rates  in any order, no two from the same month
     */
    public function __construct(
        public string $id,
        #[SensitiveParameter] public array $balances,
        #[SensitiveParameter] public array $rates,
    ) {}
}
