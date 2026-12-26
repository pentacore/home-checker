<?php

declare(strict_types=1);

namespace App\Personal\Overview;

/**
 * Why a month has no total: the household's part is not known, a rate cannot be had, a debt is too large to say what is paid on
 * it, or the month is before the first the person opened, so that only what was written down is known of it.
 */
enum Missing: string
{
    case Household = 'household';
    case Rate = 'rate';
    case Debt = 'debt';
    case BeforeStart = 'before_start';
}
