<?php

declare(strict_types=1);

namespace App\Personal;

use App\Money\Money;
use SensitiveParameter;

/**
 * The pay of a personal month, in the household's currency. `source` is where the planned pay comes from, and it is null
 * when that is nowhere. `actual` is what was really paid that month, typed by the person, and wins over the planned one.
 */
final readonly class PayLine
{
    public function __construct(
        #[SensitiveParameter] public ?Money $planned,
        #[SensitiveParameter] public ?Money $actual,
        public PaySource $source,
    ) {}

    /**
     * What the month counts; null when no pay is known.
     */
    public function effective(): ?Money
    {
        return $this->actual ?? $this->planned;
    }
}
