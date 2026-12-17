<?php

declare(strict_types=1);

namespace App\Costs\Exceptions;

use App\Costs\MonthKey;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * A month was reopened that is open already. The message is in the language of the caller and is what the API answers
 * with (409).
 */
final class MonthIsOpen extends RuntimeException
{
    public static function for(CarbonInterface $month): self
    {
        return new self(__('The month :month is open already.', ['month' => MonthKey::format($month)]));
    }
}
