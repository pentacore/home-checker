<?php

declare(strict_types=1);

namespace App\Households;

use App\Money\Money;

/**
 * A member's share of one cost of a month, after what is paid from savings. `lacksFigure` says that nothing is known about the
 * cost yet, so that it counts as zero.
 */
final readonly class HouseholdPartLine
{
    public function __construct(
        public string $name,
        public ?int $categoryId,
        public Money $share,
        public bool $lacksFigure,
    ) {}
}
