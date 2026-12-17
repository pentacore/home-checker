<?php

declare(strict_types=1);

namespace App\Statistics;

use App\Costs\MonthKey;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * A range of months, both ends included, by the first day of each: at most `MAX_MONTHS` of them, whatever asked for it.
 */
final readonly class MonthRange
{
    /** The most months a statistic covers: 20 years. */
    public const int MAX_MONTHS = 240;

    private function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
    ) {}

    /**
     * The range from one month to another, refused as a validation error on `$field` when it runs backwards or holds more than
     * `MAX_MONTHS` months. This is the one place that cap is decided, for a range the caller gave and one that was filled in.
     *
     * @throws ValidationException
     */
    public static function between(CarbonImmutable $from, CarbonImmutable $to, string $field): self
    {
        $range = new self($from->startOfMonth(), $to->startOfMonth());

        if ($range->from->greaterThan($range->to)) {
            throw ValidationException::withMessages([$field => __('The last month must not be before the first month.')]);
        }

        if ($range->count() > self::MAX_MONTHS) {
            throw ValidationException::withMessages([$field => __('A range holds at most :months months.', ['months' => self::MAX_MONTHS])]);
        }

        return $range;
    }

    /**
     * How many months the range holds.
     */
    public function count(): int
    {
        return ($this->to->year - $this->from->year) * 12 + ($this->to->month - $this->from->month) + 1;
    }

    public function fromKey(): string
    {
        return MonthKey::format($this->from);
    }

    public function toKey(): string
    {
        return MonthKey::format($this->to);
    }
}
