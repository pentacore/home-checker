<?php

declare(strict_types=1);

namespace App\Invoices\Exceptions;

use RuntimeException;

/**
 * The household has taken in as many invoice files in the last 24 hours as `invoices.max_files_per_day` allows, or this
 * upload would go past it. Answered 429 with `Retry-After`, the seconds until enough of the window's imports have aged
 * out for the upload to fit.
 */
final class DailyLimitReached extends RuntimeException
{
    public function __construct(public readonly int $retryAfterSeconds, int $maxFiles)
    {
        parent::__construct(__('The household can read at most :max invoices in 24 hours. Try again later.', ['max' => $maxFiles]));
    }
}
