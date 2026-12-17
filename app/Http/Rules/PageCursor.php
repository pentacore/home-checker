<?php

declare(strict_types=1);

namespace App\Http\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * A `cursor` query parameter that is one a cursor paginator of this application wrote: base64 of a JSON object with
 * exactly the keys the listing orders by (a day or a time, and the id) and `_pointsToNextItems`, each of the shape the
 * paginator writes. The paginator trusts what it reads: a cursor with a missing key or a value of another shape reaches
 * the database or throws, so a crafted one is refused here, before it gets that far.
 */
final readonly class PageCursor implements ValidationRule
{
    /**
     * @param  string  $column  The column the listing orders by before the id.
     * @param  'date'|'datetime'  $orderedBy  What it holds: a date column is written `Y-m-d 00:00:00` by the paginator, a timestamp column `Y-m-d H:i:s`.
     */
    private function __construct(private string $column, private string $orderedBy) {}

    /**
     * The cursor of a listing ordered by a date column (`Y-m-d 00:00:00`) and then `id`.
     */
    public static function byDate(string $column): self
    {
        return new self($column, 'date');
    }

    /**
     * The cursor of a listing ordered by a timestamp column and then `id`.
     */
    public static function byTime(string $column): self
    {
        return new self($column, 'datetime');
    }

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! $this->isAcceptable($value)) {
            $fail(__('The cursor is not one this list handed out.'));
        }
    }

    private function isAcceptable(string $encoded): bool
    {
        $decoded = base64_decode(str_replace(['-', '_'], ['+', '/'], $encoded), true);

        if ($decoded === false) {
            return false;
        }

        $parameters = json_decode($decoded, true);

        if (! is_array($parameters)) {
            return false;
        }

        $keys = array_keys($parameters);
        sort($keys);

        $expected = [$this->column, 'id', '_pointsToNextItems'];
        sort($expected);

        if ($keys !== $expected) {
            return false;
        }

        $id = $parameters['id'];
        $moment = $parameters[$this->column];

        return is_bool($parameters['_pointsToNextItems'])
            && is_int($id) && $id >= 1
            && is_string($moment) && $this->isMoment($moment);
    }

    /**
     * A real day (or moment) from 2000 on, written `Y-m-d H:i:s`, with the time of day at midnight for a date column.
     */
    private function isMoment(string $moment): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})$/D', $moment, $parts) !== 1) {
            return false;
        }

        [, $year, $month, $day, $hour, $minute, $second] = array_map(intval(...), $parts);

        if ($year < 2000 || ! checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return false;
        }

        return $this->orderedBy === 'datetime' || ($hour === 0 && $minute === 0 && $second === 0);
    }
}
