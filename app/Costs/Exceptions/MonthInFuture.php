<?php

declare(strict_types=1);

namespace App\Costs\Exceptions;

use App\Costs\MonthKey;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * A month was opened that has not begun: only the current month and earlier ones can be opened. The message is in the
 * language of the caller and is what the API answers with (422).
 */
final class MonthInFuture extends RuntimeException
{
    public static function for(CarbonInterface $month): self
    {
        return new self(__('The month :month has not begun, so it cannot be opened yet.', ['month' => MonthKey::format($month)]));
    }
}
