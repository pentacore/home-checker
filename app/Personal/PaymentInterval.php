<?php

declare(strict_types=1);

namespace App\Personal;

/**
 * How often a personal payment falls due.
 */
enum PaymentInterval: string
{
    case Month = 'month';
    case Quarter = 'quarter';
    case HalfYear = 'half_year';
    case Year = 'year';
    case Once = 'once';

    /**
     * The months from one due month to the next; null for a payment that is made once. `MONTHS` in
     * `resources/js/lib/personal.ts` has the same.
     */
    public function months(): ?int
    {
        return match ($this) {
            self::Month => 1,
            self::Quarter => 3,
            self::HalfYear => 6,
            self::Year => 12,
            self::Once => null,
        };
    }
}
