<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Money\Currencies;
use App\Money\Money;
use Carbon\CarbonImmutable;
use JsonException;
use OverflowException;
use Throwable;

/**
 * Turns what a provider answered into an `ExtractedInvoice`, trusting nothing. Pure and never throwing: a field that is
 * wrong or cannot be read becomes null, and the flags say what was not trusted (`total_missing`, `currency_unknown`,
 * `date_out_of_range`, `total_not_positive`).
 *
 * Amounts are decimal strings or numbers in the main unit of the currency (kronor), with `.` or `,` as the decimal
 * mark and spaces or the other mark as thousands separators. They are turned into minor units through string
 * arithmetic (bcmath, in `Money`), never float multiplication, and rounded half up.
 */
final class InvoiceNormaliser
{
    /**
     * The fields of a provider answer that are read. Anything else is dropped, also from `raw`.
     */
    private const array FIELDS = [
        'supplier', 'document_type', 'invoice_number', 'period_start', 'period_end', 'issue_date', 'due_date',
        'currency', 'total', 'vat', 'kwh', 'price_per_kwh', 'price_per_kwh_unit', 'grid_fee', 'quantity', 'unit',
    ];

    /**
     * The same cap as a ledger entry: no invoice is above it, and a sum of such amounts stays far below 64 bits.
     */
    private const int MAX_MINOR = 99_999_999_999;

    private const int MIN_YEAR = 2000;

    private const int YEARS_AHEAD = 2;

    private const int MAX_TEXT = 255;

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public static function fromProvider(array $payload): ExtractedInvoice
    {
        $flags = [];
        $ambiguous = false;

        $currency = self::currency($payload['currency'] ?? null);

        if ($currency === null) {
            $flags[] = 'currency_unknown';
        }

        $documentType = self::documentType($payload['document_type'] ?? null);
        $credit = $documentType === 'credit_note';
        $threeDigits = $currency !== null && Currencies::fractionDigits($currency) >= 3;

        $total = null;
        $read = self::decimal($payload['total'] ?? null, $threeDigits);

        if ($read['ambiguous']) {
            $ambiguous = true;
            $flags[] = 'total_missing';
        } elseif ($read['value'] === null) {
            $flags[] = 'total_missing';
        } else {
            $totalDecimal = self::magnitude($read['value'], $credit);

            if ($totalDecimal === null || bccomp($totalDecimal, '0', 10) <= 0) {
                $flags[] = 'total_not_positive';
            } elseif ($currency !== null) {
                $total = self::money($totalDecimal, $currency);

                if (! $total instanceof Money) {
                    $flags[] = 'total_missing';
                } elseif ($total->minor <= 0) {
                    $total = null;
                    $flags[] = 'total_not_positive';
                }
            }
        }

        $vat = self::optionalMoney($payload['vat'] ?? null, $currency, $credit, $ambiguous);
        $gridFee = self::optionalMoney($payload['grid_fee'] ?? null, $currency, $credit, $ambiguous);
        $kwh = self::quantity($payload['kwh'] ?? null, $ambiguous);
        $pricePerKwhOre = self::pricePerKwhOre($payload['price_per_kwh'] ?? null, $payload['price_per_kwh_unit'] ?? null, $ambiguous);
        $quantity = self::quantity($payload['quantity'] ?? null, $ambiguous);

        if ($ambiguous) {
            $flags[] = 'amount_ambiguous';
        }

        $dates = [];
        $badDate = false;

        foreach (['period_start', 'period_end', 'issue_date', 'due_date'] as $field) {
            [$dates[$field], $bad] = self::date($payload[$field] ?? null);
            $badDate = $badDate || $bad;
        }

        if ($badDate) {
            $flags[] = 'date_out_of_range';
        }

        // A period that ends before it starts cannot be trusted at either end, so both are dropped. A due date before
        // the issue date is odd but may be right, so both are kept and the review shows the flag.
        if ($dates['period_start'] instanceof CarbonImmutable && $dates['period_end'] instanceof CarbonImmutable && $dates['period_end']->lt($dates['period_start'])) {
            $dates['period_start'] = $dates['period_end'] = null;
            $flags[] = 'period_reversed';
        }

        if ($dates['issue_date'] instanceof CarbonImmutable && $dates['due_date'] instanceof CarbonImmutable && $dates['due_date']->lt($dates['issue_date'])) {
            $flags[] = 'due_before_issue';
        }

        return new ExtractedInvoice(
            supplier: self::text($payload['supplier'] ?? null),
            documentType: $documentType,
            invoiceNumber: self::text($payload['invoice_number'] ?? null),
            periodStart: $dates['period_start'],
            periodEnd: $dates['period_end'],
            issueDate: $dates['issue_date'],
            dueDate: $dates['due_date'],
            total: $total,
            vat: $vat,
            kwh: $kwh,
            pricePerKwhOre: $pricePerKwhOre,
            gridFee: $gridFee,
            quantity: $quantity,
            unit: self::text($payload['unit'] ?? null, 32),
            flags: array_values(array_unique($flags)),
            raw: self::raw($payload),
        );
    }

    /**
     * The upper-cased code, if it is a real currency (checked against ICU through `Currencies`).
     */
    private static function currency(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $code = mb_strtoupper(self::clean($value));

        return Currencies::exists($code) ? $code : null;
    }

    /**
     * An amount of money that is not the total: empty when absent, unreadable, negative (the magnitude of a credit
     * note's) or without a known currency, and without its own flag, because only the total decides whether the
     * invoice is usable. An ambiguous reading ("1.234") is empty and raises `$ambiguous`.
     */
    private static function optionalMoney(mixed $value, ?string $currency, bool $credit, bool &$ambiguous): ?Money
    {
        $read = self::decimal($value, $currency !== null && Currencies::fractionDigits($currency) >= 3);
        $ambiguous = $ambiguous || $read['ambiguous'];

        if ($read['value'] === null) {
            return null;
        }

        $decimal = self::magnitude($read['value'], $credit);

        if ($decimal === null || $currency === null || bccomp($decimal, '0', 10) < 0) {
            return null;
        }

        return self::money($decimal, $currency);
    }

    /**
     * The magnitude of a credit note's amount (a credit is printed negative as often as positive); any other amount as
     * it is, so a negative one is still caught.
     *
     * @return ?numeric-string
     */
    private static function magnitude(string $decimal, bool $credit): ?string
    {
        $magnitude = $credit ? ltrim($decimal, '-') : $decimal;

        return is_numeric($magnitude) ? $magnitude : null;
    }

    /**
     * A decimal in the main unit as minor units, rounded half up (away from zero) in `Money`, or null when it is
     * above the cap or does not fit an integer.
     */
    private static function money(string $decimal, string $currency): ?Money
    {
        try {
            $unit = Money::of(10 ** Currencies::fractionDigits($currency), $currency);
            $money = $unit->multiplyBy($decimal);
        } catch (OverflowException) {
            return null;
        }

        return abs($money->minor) > self::MAX_MINOR ? null : $money;
    }

    /**
     * A non-negative decimal string without trailing zeros ("812,50" becomes "812.5"), or null. An ambiguous reading
     * ("1.234", which is 1.234 or 1 234) is null and raises `$ambiguous`.
     */
    private static function quantity(mixed $value, bool &$ambiguous): ?string
    {
        $read = self::decimal($value, false);
        $ambiguous = $ambiguous || $read['ambiguous'];
        $decimal = $read['value'];

        if ($decimal === null || bccomp($decimal, '0', 10) < 0 || strlen($decimal) > 30) {
            return null;
        }

        $decimal = ltrim($decimal, '+');

        if (str_contains($decimal, '.')) {
            $decimal = rtrim(rtrim($decimal, '0'), '.');
        }

        return $decimal === '' ? '0' : $decimal;
    }

    /**
     * The energy price in öre per kWh. The provider gives the price as printed and the unit it is printed in (`ore` or
     * `kr`); the conversion is done here, in string arithmetic, so the model never converts. A price whose unit is
     * missing or is neither is null: öre and kronor differ by a factor of 100 and the text does not say which.
     */
    private static function pricePerKwhOre(mixed $price, mixed $unit, bool &$ambiguous): ?string
    {
        $price = self::quantity($price, $ambiguous);
        $unit = self::text($unit, 32);

        if ($price === null || $unit === null || ! is_numeric($price)) {
            return null;
        }

        $unit = str_replace(['/kwh', ' ', '.'], '', mb_strtolower($unit));

        if (in_array($unit, ['ore', 'öre'], true)) {
            return $price;
        }

        if (! in_array($unit, ['kr', 'kronor', 'sek'], true)) {
            return null;
        }

        $ore = bcmul($price, '100', 10);

        return str_contains($ore, '.') ? rtrim(rtrim($ore, '0'), '.') : $ore;
    }

    /**
     * A canonical decimal string (`-?digits` with an optional `.digits`) from a number or from text such as "1 234,50",
     * "1.234,50" or "1,234.50", or null when it is none. The last of `.` and `,` is the decimal mark when both occur;
     * a mark that repeats separates thousands. A single mark is the decimal mark, except when exactly three digits
     * follow it and what is before it could be one group of thousands ("1.234", "12,345"): that is 1.234 or 1 234 and
     * the text does not say which, so it is `ambiguous` and has no value. A currency with three decimals of its own
     * (`$threeDecimals`) reads it as decimals; "0,123" can only be decimals. A number (int, float) is never ambiguous.
     *
     * @return array{value: ?numeric-string, ambiguous: bool}
     */
    private static function decimal(mixed $value, bool $threeDecimals): array
    {
        $none = ['value' => null, 'ambiguous' => false];

        if (is_int($value)) {
            return ['value' => (string) $value, 'ambiguous' => false];
        }

        if (is_float($value)) {
            // number_format never prints an exponent, and goes through no multiplication.
            return ['value' => is_finite($value) ? number_format($value, 10, '.', '') : null, 'ambiguous' => false];
        }

        if (! is_string($value) || strlen($value) > 40) {
            return $none;
        }

        $text = preg_replace('/[\s\x{00A0}\x{202F}\x{2009}]+/u', '', $value);
        $text = is_string($text) ? str_replace("\u{2212}", '-', $text) : '';

        if (preg_match('/^([+-]?)(\d[\d.,]*)$/', $text, $parts) !== 1) {
            return $none;
        }

        [, $sign, $digits] = $parts;

        if (! $threeDecimals && preg_match('/^[1-9]\d{0,2}[.,]\d{3}$/', $digits) === 1) {
            return ['value' => null, 'ambiguous' => true];
        }

        $number = self::unseparated($digits);
        $decimal = $number === null ? null : ($sign === '-' ? '-' : '').$number;

        return ['value' => is_numeric($decimal) ? $decimal : null, 'ambiguous' => false];
    }

    /**
     * Digits with `.` and `,` marks as a plain `digits` or `digits.digits`, or null when the marks make no sense.
     */
    private static function unseparated(string $digits): ?string
    {
        $lastPoint = strrpos($digits, '.');
        $lastComma = strrpos($digits, ',');

        if ($lastPoint === false && $lastComma === false) {
            return $digits;
        }

        if ($lastPoint !== false && $lastComma !== false) {
            $position = max($lastPoint, $lastComma);
            $other = $lastPoint > $lastComma ? ',' : '.';
            $whole = substr($digits, 0, $position);
            $fraction = substr($digits, $position + 1);

            return preg_match('/^\d{1,3}(?:'.preg_quote($other, '/').'\d{3})+$/', $whole) === 1 && preg_match('/^\d+$/', $fraction) === 1
                ? str_replace($other, '', $whole).'.'.$fraction
                : null;
        }

        $mark = $lastPoint !== false ? '.' : ',';

        if (substr_count($digits, $mark) > 1) {
            return preg_match('/^\d{1,3}(?:'.preg_quote($mark, '/').'\d{3})+$/', $digits) === 1 ? str_replace($mark, '', $digits) : null;
        }

        return preg_match('/^\d+[.,]\d+$/', $digits) === 1 ? str_replace(',', '.', $digits) : null;
    }

    /**
     * A `Y-m-d` day from the year 2000 to two years ahead; null when absent. The flag is raised for anything that is
     * given but is no such day.
     *
     * @return array{0: ?CarbonImmutable, 1: bool}
     */
    private static function date(mixed $value): array
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return [null, false];
        }

        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value = trim($value)) !== 1) {
            return [null, true];
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value);
        } catch (Throwable) {
            return [null, true];
        }

        // "2026-02-31" is read as 3 March: only a day that prints as it was written is a day.
        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $value) {
            return [null, true];
        }

        if ($date->year < self::MIN_YEAR || $date->year > CarbonImmutable::now()->year + self::YEARS_AHEAD) {
            return [null, true];
        }

        return [$date, false];
    }

    private static function documentType(mixed $value): string
    {
        $type = str_replace([' ', '-'], '_', mb_strtolower(self::text($value) ?? ''));

        return in_array($type, ExtractedInvoice::DOCUMENT_TYPES, true) ? $type : 'other';
    }

    /**
     * Trimmed text without control, format (zero width, direction overrides) and unassigned characters (a null byte cannot be stored in the database), or null when empty or no
     * text or number.
     */
    private static function text(mixed $value, int $max = self::MAX_TEXT): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value)) {
            return null;
        }

        $text = mb_substr(self::clean($value), 0, $max);

        return $text === '' ? null : $text;
    }

    private static function clean(string $value): string
    {
        // Control, format (zero width, bidi overrides) and unassigned characters, as `InvoiceUploader::cleanName()` strips them;
        // `\s` is kept, and `trim()` below takes the ends, so that the duplicate check compares what a person reads.
        $text = preg_replace('/(?!\s)\p{C}/u', '', mb_scrub($value));

        return trim(is_string($text) ? $text : '');
    }

    /**
     * The provider's answer as JSON, known fields only and scalars only, for the audit.
     *
     * @param  array<array-key, mixed>  $payload
     */
    private static function raw(array $payload): string
    {
        $kept = [];

        foreach (self::FIELDS as $field) {
            if (! array_key_exists($field, $payload)) {
                continue;
            }

            $value = $payload[$field];
            $kept[$field] = is_string($value) ? mb_substr(self::clean($value), 0, 1000) : (is_scalar($value) ? $value : null);
        }

        try {
            return json_encode($kept, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        } catch (JsonException) {
            return '{}';
        }
    }
}
