<?php

declare(strict_types=1);

namespace App\Personal\Debts;

/**
 * What sort of debt it is. A card's bill already holds its interest; the others get theirs at each payment.
 * `Collected` is several loans with one payment for all, projected by `CollectedProjector`.
 */
enum DebtKind: string
{
    case Card = 'card';
    case Student = 'student';
    case Instalment = 'instalment';
    case Loan = 'loan';
    case Collected = 'collected';

    public function isCard(): bool
    {
        return $this === self::Card;
    }
}
