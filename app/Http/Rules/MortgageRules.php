<?php

declare(strict_types=1);

namespace App\Http\Rules;

use App\Costs\MonthKey;
use App\Mortgage\MortgageLimits;
use Closure;

/**
 * The validation rules the mortgage requests share, so that a date, an amount or a rate is held to the same bounds
 * everywhere (a real date within a sane range, an amount a column can hold, a rate that is a percentage).
 */
final class MortgageRules
{
    /** A percent from 0 to 100 with up to four decimals, as a string: `3`, `3.05`, `100.0000`. */
    public const string RATE_PATTERN = '/^(?:100(?:\.0{1,4})?|\d{1,2}(?:\.\d{1,4})?)$/D';

    /** A percent from 0 to 100 with up to two decimals, as a string: `0`, `50`, `1.5`, `100.00`. */
    public const string PERCENT_PATTERN = '/^(?:100(?:\.0{1,2})?|\d{1,2}(?:\.\d{1,2})?)$/D';

    /** A percent from -100 to 100 with up to four decimals, as a string: a change of a rate (`-0.5`) or a growth. */
    public const string SIGNED_RATE_PATTERN = '/^-?(?:100(?:\.0{1,4})?|\d{1,2}(?:\.\d{1,4})?)$/D';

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
     * @return list<string|Closure(string, mixed, Closure(string): mixed): void>
     */
    public static function minor(int $min = 0): array
    {
        return ['integer', self::wholeNumber(), 'min:'.$min, 'max:'.MortgageLimits::MAX_MINOR];
    }

    /**
     * A whole number written as one: a JSON integer or a string of digits. Laravel's `integer` rule also lets through `5.0`,
     * `"+5"`, `" 5"` and `"5 "`, which the code that reads the value afterwards (`Assumption::fromArray()`) does not take,
     * so this rule says the same as that code. Use it next to `integer`, `min` and `max`, which say what is left of it.
     *
     * @return Closure(string, mixed, Closure(string): mixed): void
     */
    public static function wholeNumber(): Closure
    {
        return static function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_int($value) && (! is_string($value) || preg_match('/^\d{1,18}$/D', $value) !== 1)) {
                // The validator fills `:attribute` with the field's display name, as for the built-in `integer` rule next to this one,
                // so a value both refuse (5.5) gets the same message once instead of two that name the field differently.
                $fail('validation.integer')->translate();
            }
        };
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
     * A percent string from 0 to 100 with up to two decimals (a loan to value edge, a required percent); a number is refused,
     * since it could be a float.
     *
     * @return list<string>
     */
    public static function percent(): array
    {
        return ['string', 'regex:'.self::PERCENT_PATTERN];
    }

    /**
     * A percent string from `-100` to `100` with up to four decimals, for a change of a rate or a yearly growth.
     *
     * @return list<string>
     */
    public static function signedRate(): array
    {
        return ['string', 'regex:'.self::SIGNED_RATE_PATTERN];
    }

    /**
     * A month as `YYYY-MM` (`MonthKey::PATTERN`) from 1900 to 2100, the form the projection's `from` and `until` go by.
     *
     * @return list<string|Closure(string, mixed, Closure(string): mixed): void>
     */
    public static function monthKey(): array
    {
        return [
            'string',
            'regex:'.MonthKey::PATTERN,
            static function (string $attribute, mixed $value, Closure $fail): void {
                $year = is_string($value) ? (int) mb_substr($value, 0, 4) : 0;

                if ($year < 1900 || $year > 2100) {
                    $fail('validation.date_format')->translate(['format' => 'Y-m']);
                }
            },
        ];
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
     * A percent that passed `percent()` as the two decimal string the database holds: `"1.5"` becomes `"1.50"`.
     */
    public static function normalisePercent(mixed $percent): string
    {
        return is_string($percent) && is_numeric($percent) ? bcadd($percent, '0', 2) : '0.00';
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
