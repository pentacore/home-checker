<?php

declare(strict_types=1);

namespace App\Personal\Debts;

use Carbon\CarbonImmutable;
use SensitiveParameter;

/**
 * What the months of a history come to: how what is owed has changed, and what it has cost. There is no sum of months that are
 * not known, so then all is null.
 */
final readonly class HistoryFigures
{
    /**
     * @param  list<HistoryMonth>|null  $months  up to the present one and the earliest first; null when they are not all known
     */
    public function __construct(#[SensitiveParameter] private ?array $months, private CarbonImmutable $present) {}

    /**
     * How much more is owed after the present month than after the month `from`, but for what only began to be followed in
     * between.
     *
     * @param  int|null  $months  how many, the present one with them; null for all that are listed
     * @return array{from: CarbonImmutable, change: int}|null null also when no month is listed
     */
    public function period(?int $months): ?array
    {
        if ($this->months === null || $this->months === []) {
            return null;
        }

        $first = $this->months[0]->month;
        $first = $months === null ? $first : max($first, $this->present->subMonths($months - 1));

        $counted = array_filter($this->months, fn (HistoryMonth $month): bool => $month->month >= $first);

        return ['from' => $first->subMonth(), 'change' => array_sum(array_map(fn (HistoryMonth $month): int => $month->changeMinor(), $counted))];
    }

    /**
     * Interest and fees from January up to the present month.
     */
    public function costsThisYear(): ?int
    {
        if ($this->months === null) {
            return null;
        }

        return array_sum(array_map(fn (HistoryMonth $month): int => $month->month->year === $this->present->year ? $month->costsMinor : 0, $this->months));
    }
}
