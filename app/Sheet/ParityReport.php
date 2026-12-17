<?php

declare(strict_types=1);

namespace App\Sheet;

/**
 * The imported months set against the sheet, in month order. `written` says whether the import was kept: a dry run, and
 * an import with a difference nobody can explain, are rolled back.
 */
final readonly class ParityReport
{
    /**
     * @param  list<ParityMonth>  $months
     */
    public function __construct(
        public array $months,
        public bool $written,
    ) {}

    /**
     * Whether a month's total differs from the sheet by more than the sheet's own rounding.
     */
    public function hasUnexplainedDifference(): bool
    {
        return array_any($this->months, fn (ParityMonth $month): bool => $month->unexplained);
    }

    /**
     * The same report, saying whether the import was kept.
     */
    public function withWritten(bool $written): self
    {
        return new self($this->months, $written);
    }
}
