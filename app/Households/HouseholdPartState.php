<?php

declare(strict_types=1);

namespace App\Households;

/**
 * What can be said about a member's part of a month of the household: it is an amount, it cannot be told yet, or the
 * member neither pays the bills nor contributes that month.
 */
enum HouseholdPartState: string
{
    case Amount = 'amount';
    case NotReady = 'not_ready';
    case NoPart = 'no_part';
}
