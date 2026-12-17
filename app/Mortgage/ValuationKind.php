<?php

declare(strict_types=1);

namespace App\Mortgage;

/**
 * What a valuation of the property is: the price paid (`purchase`), a bank's or valuer's revaluation (`revaluation`) or an
 * owner's own guess (`estimate`).
 */
enum ValuationKind: string
{
    case Purchase = 'purchase';
    case Revaluation = 'revaluation';
    case Estimate = 'estimate';

    /**
     * Whether a valuation of this kind is one the amortisation requirement is measured against. An estimate never changes it.
     */
    public function countsForAmortisation(): bool
    {
        return match ($this) {
            self::Purchase, self::Revaluation => true,
            self::Estimate => false,
        };
    }
}
