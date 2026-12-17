<?php

declare(strict_types=1);

namespace App\Costs\Exceptions;

use App\Costs\MonthKey;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * A month was opened that the household has already opened. The message is in the language of the caller and is what
 * the API answers with (409).
 */
final class MonthAlreadyExists extends RuntimeException
{
    public static function for(CarbonInterface $month): self
    {
        return new self(__('The month :month has already been opened.', ['month' => MonthKey::format($month)]));
    }
}
