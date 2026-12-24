<?php

declare(strict_types=1);

namespace App\Costs;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use InvalidArgumentException;

/**
 * The `YYYY-MM` text a month goes by in the API and in routes, and the first day of the month it stands for.
 *
 * The year starts with 1 to 9: Postgres has no year 0, and a month before year 1000 is no month of this household.
 */
final class MonthKey
{
    /**
     * The first day of the first month `PATTERN` takes, so no request can ask for an earlier one. A contribution that has
     * always applied starts here: from any later day the household would have months in which nobody but the payer takes part.
     */
    public const string FIRST_DAY = '1000-01-01';

    /** The pattern of a month key: a year from 1000, a month from 01 to 12, nothing before or after. */
    public const string PATTERN = '/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D';

    /** The same pattern as a route constraint, which takes no delimiters or anchors. */
    public const string ROUTE_PATTERN = '[1-9][0-9]{3}-(?:0[1-9]|1[0-2])';

    /**
     * The first day of the month of a `YYYY-MM` key, at midnight in the application's timezone.
     *
     * @throws InvalidArgumentException when the value is not a month key
     */
    public static function parse(string $key): CarbonImmutable
    {
        throw_if(preg_match(self::PATTERN, $key) !== 1, InvalidArgumentException::class, sprintf('"%s" is not a month as YYYY-MM.', $key));

        return CarbonImmutable::createFromFormat('!Y-m-d', $key.'-01') ?: throw new InvalidArgumentException(sprintf('"%s" is not a month as YYYY-MM.', $key));
    }

    /**
     * The `YYYY-MM` key of the month a date is in.
     */
    public static function format(CarbonInterface $month): string
    {
        return $month->format('Y-m');
    }
}
