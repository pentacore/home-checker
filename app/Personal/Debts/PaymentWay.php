<?php

declare(strict_types=1);

namespace App\Personal\Debts;

/**
 * How the payment of a debt is worked out: the same amount with interest and fee in it, a fixed amortisation with them on
 * top, the whole bill of a card, or a percent of the bill with a floor.
 */
enum PaymentWay: string
{
    case Same = 'same';
    case Straight = 'straight';
    case Full = 'full';
    case Lowest = 'lowest';

    public function fits(DebtKind $kind): bool
    {
        return match ($this) {
            self::Same => true,
            self::Straight => ! $kind->isCard(),
            self::Full, self::Lowest => $kind->isCard(),
        };
    }
}
