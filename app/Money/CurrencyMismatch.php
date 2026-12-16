<?php

declare(strict_types=1);

namespace App\Money;

use RuntimeException;

final class CurrencyMismatch extends RuntimeException
{
    public static function between(string $left, string $right): self
    {
        return new self(sprintf('Cannot combine %s with %s; convert first.', $left, $right));
    }
}
