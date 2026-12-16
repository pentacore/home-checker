<?php

declare(strict_types=1);

namespace App\Currency;

use RuntimeException;

final class RateUnavailable extends RuntimeException
{
    public static function for(string $from, string $to, string $date, string $reason): self
    {
        return new self(sprintf('No %s to %s rate for %s: %s.', $from, $to, $date, $reason));
    }
}
