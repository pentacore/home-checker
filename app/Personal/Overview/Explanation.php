<?php

declare(strict_types=1);

namespace App\Personal\Overview;

use App\Money\Money;
use SensitiveParameter;

/**
 * Why the total of a month is not what left Kvar. To the öre, in every month that has a total:
 *
 * total = out − laidOut − lentAndRepaid + shareOfOthers + cardPurchases − billsLeftOut + changed
 *
 * `out` is everything that lowered Kvar, the household's part included, also when that is below zero; in a closed month as it
 * was frozen. Money that came in is not in it. `laidOut` is the shares others have of what the person paid, by card or not.
 * `lentAndRepaid` is loans given and repayments made. `shareOfOthers` is the person's share of what others paid.
 * `cardPurchases` is what the person's cards paid in full, and `billsLeftOut` the part of the cards' bills that is purchases
 * written down already. `changed` is the household's part, the expenses and the moves out as they are now, less what the closed
 * month froze; zero in any other month.
 */
final readonly class Explanation
{
    public function __construct(
        #[SensitiveParameter] public Money $out,
        #[SensitiveParameter] public Money $laidOut,
        #[SensitiveParameter] public Money $lentAndRepaid,
        #[SensitiveParameter] public Money $shareOfOthers,
        #[SensitiveParameter] public Money $cardPurchases,
        #[SensitiveParameter] public Money $billsLeftOut,
        #[SensitiveParameter] public Money $changed,
    ) {}
}
