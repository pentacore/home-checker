<?php

declare(strict_types=1);

namespace App\Personal\Debts;

/**
 * How the payment of a debt is worked out: the same amount with interest and fee in it, a fixed amortisation with them on
 * top, the whole bill of a card, a percent of the bill with a floor, or the minimums of collected loans.
 */
enum PaymentWay: string
{
    case Same = 'same';
    case Straight = 'straight';
    case Full = 'full';
    case Lowest = 'lowest';
    case Minimum = 'minimum';

    public function fits(DebtKind $kind): bool
    {
        return match ($this) {
            self::Same => true,
            self::Straight => ! $kind->isCard() && $kind !== DebtKind::Collected,
            self::Full, self::Lowest => $kind->isCard(),
            self::Minimum => $kind === DebtKind::Collected,
        };
    }
}
