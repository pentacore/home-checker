<?php

declare(strict_types=1);

namespace App\Costs\Exceptions;

use App\Costs\MonthKey;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * A change was asked of a closed month: it is frozen until it is reopened. The message is in the language of the
 * caller and is what the API answers with (409).
 */
final class MonthIsClosed extends RuntimeException
{
    public static function for(CarbonInterface $month): self
    {
        return new self(__('The month :month is closed. Reopen it before changing it.', ['month' => MonthKey::format($month)]));
    }
}
