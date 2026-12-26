<?php

declare(strict_types=1);

namespace App\Currency;

use RuntimeException;

/**
 * No exchange rate could be had. The message is English and for logs; `from`, `to` and `date` say which rate, so a
 * caller can answer in the user's language without the rate source's raw reason. `outage` says that the source itself did not
 * answer, so that asking for another rate now would be as much in vain, and as slow.
 */
final class RateUnavailable extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?string $from = null,
        public readonly ?string $to = null,
        public readonly ?string $date = null,
        public readonly bool $outage = false,
    ) {
        parent::__construct($message);
    }

    public static function for(string $from, string $to, string $date, string $reason, bool $outage = false): self
    {
        return new self(sprintf('No %s to %s rate for %s: %s.', $from, $to, $date, $reason), $from, $to, $date, $outage);
    }
}
