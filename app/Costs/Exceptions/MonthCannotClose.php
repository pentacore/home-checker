<?php

declare(strict_types=1);

namespace App\Costs\Exceptions;

use App\Costs\MonthKey;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * A month cannot be closed yet: a line has no exchange rate, a line takes more from savings than it costs, or the
 * transfer set by hand is above what the month shares. The message names what is wrong, in the language of the
 * caller, and is what the API answers with (422); `lines` are the names of the lines concerned.
 */
final class MonthCannotClose extends RuntimeException
{
    /**
     * @param  list<string>  $lines
     */
    private function __construct(string $message, public readonly array $lines = [])
    {
        parent::__construct($message);
    }

    /**
     * @param  list<string>  $lines  The lines that still wait for their conversion to the base currency.
     */
    public static function rateUnavailable(CarbonInterface $month, array $lines): self
    {
        return new self(__('The month :month cannot be closed: no exchange rate is available right now for :lines. Try again later or type a rate by hand.', [
            'month' => MonthKey::format($month),
            'lines' => implode(', ', $lines),
        ]), $lines);
    }

    /**
     * @param  list<string>  $lines  The lines whose part from savings is above their cost.
     */
    public static function savingsAboveCost(CarbonInterface $month, array $lines): self
    {
        return new self(__('The month :month cannot be closed: the part paid from savings is above the cost for :lines.', [
            'month' => MonthKey::format($month),
            'lines' => implode(', ', $lines),
        ]), $lines);
    }

    public static function overrideAboveShared(CarbonInterface $month): self
    {
        return new self(__('The month :month cannot be closed: the transfer set by hand is larger than the shared amount of the month.', [
            'month' => MonthKey::format($month),
        ]));
    }
}
