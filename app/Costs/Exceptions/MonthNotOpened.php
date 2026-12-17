<?php

declare(strict_types=1);

namespace App\Costs\Exceptions;

use App\Costs\MonthKey;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * A change was asked of a month that is only planned: it has no lines to change, no transfer to mark and nothing to
 * close until it is opened. The message is in the language of the caller and is what the API answers with (409).
 */
final class MonthNotOpened extends RuntimeException
{
    public static function for(CarbonInterface $month): self
    {
        return new self(__('The month :month has not been opened yet. Open it first.', ['month' => MonthKey::format($month)]));
    }
}
