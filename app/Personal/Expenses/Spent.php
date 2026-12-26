<?php

declare(strict_types=1);

namespace App\Personal\Expenses;

use SensitiveParameter;

/**
 * What some purchases come to, in the household's base currency: `moneyMinor` left the person's money, `upcomingMinor` is the
 * part of it whose day has not come, and `onCardMinor` is what a card paid instead.
 */
final readonly class Spent
{
    public function __construct(
        #[SensitiveParameter] public int $moneyMinor,
        #[SensitiveParameter] public int $upcomingMinor,
        #[SensitiveParameter] public int $onCardMinor,
    ) {}

    public static function nothing(): self
    {
        return new self(0, 0, 0);
    }
}
