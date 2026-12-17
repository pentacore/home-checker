<?php

declare(strict_types=1);

namespace App\Mortgage;

/**
 * The bounds the mortgage API holds every amount and date to, so that nothing a client sends overflows a column, a
 * calculation or a calendar. The database says the same (the migration's check constraints use the same numbers).
 */
final class MortgageLimits
{
    /** The most a valuation, a balance or an amortisation can be, in minor units (1e12 is 10 000 000 000 kr). */
    public const int MAX_MINOR = 1_000_000_000_000;

    /** The earliest date a month or a valuation can be given for. */
    public const string EARLIEST_DATE = '1900-01-01';

    /** The latest date a month, a valuation or the end of a rate binding can be given for. */
    public const string LATEST_DATE = '2100-12-31';

    /** The longest a note can be. */
    public const int NOTE_MAX_LENGTH = 1000;

    /** The highest sort order of a part. */
    public const int MAX_SORT_ORDER = 1_000_000;
}
