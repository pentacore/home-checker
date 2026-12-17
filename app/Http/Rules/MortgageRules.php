<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Mortgage\MortgageLimits;

/**
 * The validation rules the mortgage requests share, so that a date, an amount or a rate is held to the same bounds
 * everywhere (a real date within a sane range, an amount a column can hold, a rate that is a percentage).
 */
final class MortgageRules
{
    /** A percent from 0 to 100 with up to four decimals, as a string: `3`, `3.05`, `100.0000`. */
    public const string RATE_PATTERN = '/^(?:100(?:\.0{1,4})?|\d{1,2}(?:\.\d{1,4})?)$/D';

    /**
     * A real date as `Y-m-d`, from 1900 to 2100.
     *
     * @return list<string>
     */
    public static function date(): array
    {
        return [
            'string',
            'date_format:Y-m-d',
            'regex:/^[1-9]\d{3}-\d{2}-\d{2}$/D',
            'after_or_equal:'.MortgageLimits::EARLIEST_DATE,
            'before_or_equal:'.MortgageLimits::LATEST_DATE,
        ];
    }

    /**
     * A real date as `Y-m-d` that is the first day of a month, from 1900 to 2100.
     *
     * @return list<string>
     */
    public static function firstOfMonth(): array
    {
        return [...self::date(), 'regex:/^\d{4}-\d{2}-01$/D'];
    }

    /**
     * A whole number of minor units from `$min` to the largest amount the mortgage holds.
     *
     * @return list<string>
     */
    public static function minor(int $min = 0): array
    {
        return ['integer', 'min:'.$min, 'max:'.MortgageLimits::MAX_MINOR];
    }

    /**
     * A percent string from 0 to 100 with up to four decimals; a number is refused, since it could be a float.
     *
     * @return list<string>
     */
    public static function rate(): array
    {
        return ['string', 'regex:'.self::RATE_PATTERN];
    }

    /**
     * A rate that passed `rate()` as the four decimal string the database holds, so that what the audit trail records is
     * what is stored: `"4"` becomes `"4.0000"`.
     */
    public static function normaliseRate(mixed $rate): string
    {
        return is_string($rate) && is_numeric($rate) ? bcadd($rate, '0', 4) : '0.0000';
    }

    /**
     * A free text note.
     *
     * @return list<string>
     */
    public static function note(): array
    {
        return ['string', 'max:'.MortgageLimits::NOTE_MAX_LENGTH];
    }
}
