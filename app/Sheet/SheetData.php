<?php

declare(strict_types=1);

namespace App\Sheet;

use App\Money\Money;
use App\Utilities\ElectricityInputs;
use App\Utilities\MeteredInputs;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * What the household workbook says, read from the cached values of its tabs and in kronor turned into minor units.
 *
 * The workbook has seven tabs, each with a header row and then a row per month, the month in column A (a date, or its
 * Excel serial). Översikt holds the totals and the partner's amount of each month (and a column per group, found by
 * its header: see `GROUP_COLUMNS`), Ekonomi the two incomes (row 2,
 * the payer in B and the partner in C), Lägenhet and Försäkringar & Tjänster a column per cost from column C, Lån the
 * loan (Total in D, interest in E, amortisation in F, other in G, a comment in H), El the electricity inputs (price in
 * C to E, kWh in G, grid fee in H) and Vatten the water inputs (price in B, usage in C).
 *
 * Months are keyed by their first day as `Y-m-d`.
 */
final readonly class SheetData
{
    public const string OVERVIEW = 'Översikt';

    public const string INCOMES = 'Ekonomi';

    public const string HOUSING = 'Lägenhet';

    public const string LOAN = 'Lån';

    public const string ELECTRICITY = 'El';

    public const string WATER = 'Vatten';

    public const string SERVICES = 'Försäkringar & Tjänster';

    /**
     * The group columns of Översikt that the import sets against the app's lines, found by their header (row 1) and not
     * by position: a column whose header is not there is not compared.
     *
     * @var list<string>
     */
    public const array GROUP_COLUMNS = ['Avgift', 'Lån', 'El', 'Vatten', 'Övrigt'];

    /** The currency of the sheet. */
    public const string CURRENCY = 'SEK';

    /** Day zero of the Excel date serials, for every date from March 1900 on. */
    private const string EPOCH = '1899-12-30';

    /**
     * @param  array<string, array{partner: Money, total: Money, electricity: Money, water: Money, groups: array<string, Money>}>  $overview  The total and the partner's amount the sheet gives each month, what its overview shows for the electricity and the water, and the amount of each group column it has (`GROUP_COLUMNS`, by header; a blank cell is zero).
     * @param  array<string, array<string, Money|null>>  $housing  The apartment costs: by column name, by month; null is a blank cell.
     * @param  array<string, array<string, Money|null>>  $services  The insurance and service costs, the same way.
     * @param  array<string, array{planned: Money, total: Money, savings: Money, hardcoded: bool, comment: string|null}>  $loan  By month. `planned` is what the loan costs by the rules: the tab's total, or for a month the sheet hardcodes interest plus amortisation rounded to a whole krona. `total` is the tab's total and `savings` the part of the bill that is paid from savings; a hardcoded month's bill is `total` plus `savings`.
     * @param  array<string, ElectricityInputs>  $electricity  The inputs of each month that has a row in the El tab.
     * @param  array<string, MeteredInputs>  $water  The inputs of each month that has a row in the Vatten tab.
     * @param  list<string>  $groupColumns  The `GROUP_COLUMNS` the overview's header has, in that order; the others are not compared.
     */
    private function __construct(
        public CarbonImmutable $firstMonth,
        public Money $payerIncome,
        public Money $partnerIncome,
        public array $overview,
        public array $housing,
        public array $services,
        public array $loan,
        public array $electricity,
        public array $water,
        public array $groupColumns,
    ) {}

    /**
     * The `GROUP_COLUMNS` the overview's header does not have, which the import cannot compare.
     *
     * @return list<string>
     */
    public function missingGroupColumns(): array
    {
        return array_values(array_diff(self::GROUP_COLUMNS, $this->groupColumns));
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheets  The tabs as a `WorkbookReader` gives them.
     *
     * @throws SheetImportFailed when a tab is missing or a cell that should be a number is not
     */
    public static function fromSheets(array $sheets): self
    {
        $overviewRows = self::rows($sheets, self::OVERVIEW);
        $incomeRow = self::rows($sheets, self::INCOMES)[1] ?? [];

        $overview = [];
        $groupColumns = self::groupColumns($overviewRows[0] ?? []);

        foreach (self::monthRows($overviewRows) as $key => [$number, $row]) {
            $groups = [];

            foreach ($groupColumns as $name => $column) {
                $groups[$name] = self::cell(self::OVERVIEW, $row, $column, $number) ?? Money::zero(self::CURRENCY);
            }

            $overview[$key] = [
                'partner' => self::cell(self::OVERVIEW, $row, 2, $number) ?? Money::zero(self::CURRENCY),
                'total' => self::cell(self::OVERVIEW, $row, 3, $number) ?? Money::zero(self::CURRENCY),
                'electricity' => self::cell(self::OVERVIEW, $row, 6, $number) ?? Money::zero(self::CURRENCY),
                'water' => self::cell(self::OVERVIEW, $row, 7, $number) ?? Money::zero(self::CURRENCY),
                'groups' => $groups,
            ];
        }

        $first = array_key_first($overview);

        return new self(
            firstMonth: CarbonImmutable::parse($first ?? throw SheetImportFailed::noRow(CarbonImmutable::now()->startOfMonth())),
            payerIncome: self::cell(self::INCOMES, $incomeRow, 1, 2) ?? throw SheetImportFailed::notANumber(self::INCOMES, 'B2'),
            partnerIncome: self::cell(self::INCOMES, $incomeRow, 2, 2) ?? throw SheetImportFailed::notANumber(self::INCOMES, 'C2'),
            overview: $overview,
            housing: self::columns($sheets, self::HOUSING),
            services: self::columns($sheets, self::SERVICES),
            loan: self::loan($sheets),
            electricity: self::electricity($sheets),
            water: self::water($sheets),
            groupColumns: array_values(array_filter(self::GROUP_COLUMNS, static fn (string $name): bool => isset($groupColumns[$name]))),
        );
    }

    /**
     * An amount in kronor as money, rounded half up to the öre through its decimal text: a float is never multiplied.
     *
     * @throws SheetImportFailed when the value is not a number
     */
    public static function kronorToMoney(int|float|string $value): Money
    {
        if (is_int($value)) {
            return Money::of($value * 100, self::CURRENCY);
        }

        // A float carries binary noise past its 15th digit: eight decimals show the number the sheet holds.
        $text = is_float($value) && is_finite($value) ? number_format($value, 8, '.', '') : str_replace(',', '.', mb_trim((string) $value));

        if (preg_match('/^(-?)(\d+(?:\.\d+)?)$/D', $text, $parts) !== 1 || ! is_numeric($parts[2])) {
            throw SheetImportFailed::notANumber('', (string) $value);
        }

        // Adding half an öre and cutting the rest rounds half up.
        $minor = (int) bcadd(bcmul($parts[2], '100', 8), '0.5', 0);

        return Money::of($parts[1] === '-' ? -$minor : $minor, self::CURRENCY);
    }

    /**
     * An amount as whole kronor, or with its öre when it has some: `2520`, `6993.75`.
     */
    public static function formatKronor(Money $money): string
    {
        $whole = intdiv(abs($money->minor), 100);
        $ore = abs($money->minor) % 100;

        return ($money->minor < 0 ? '-' : '').$whole.($ore === 0 ? '' : sprintf('.%02d', $ore));
    }

    /**
     * The first day of the month a date cell is in, or null when the cell is not a date: a date, or an Excel serial.
     */
    public static function monthOf(mixed $cell): ?CarbonImmutable
    {
        if ($cell instanceof DateTimeInterface) {
            return CarbonImmutable::create((int) $cell->format('Y'), (int) $cell->format('n'), 1)->startOfDay();
        }

        if ((is_int($cell) || is_float($cell)) && $cell >= 1 && $cell < 2958466) {
            return CarbonImmutable::createFromFormat('!Y-m-d', self::EPOCH)->addDays((int) floor($cell))->startOfMonth();
        }

        return null;
    }

    /**
     * The rows of a tab.
     *
     * @param  array<string, list<list<mixed>>>  $sheets
     * @return list<list<mixed>>
     *
     * @throws SheetImportFailed when the workbook has no such tab
     */
    private static function rows(array $sheets, string $tab): array
    {
        return $sheets[$tab] ?? throw SheetImportFailed::missingTab($tab);
    }

    /**
     * Where each of `GROUP_COLUMNS` is in the overview's header row, by its name; a name the header does not have (in
     * the first column it appears in from column E) is left out.
     *
     * @param  list<mixed>  $header
     * @return array<string, int>
     */
    private static function groupColumns(array $header): array
    {
        $columns = [];

        foreach ($header as $column => $label) {
            $name = is_string($label) ? mb_trim($label) : null;

            if ($column >= 4 && in_array($name, self::GROUP_COLUMNS, true) && ! isset($columns[$name])) {
                $columns[$name] = $column;
            }
        }

        return $columns;
    }

    /**
     * The rows that start with a month, by the month's key, each with its row number as the sheet shows it, the header
     * row left out. A month with more than one row keeps the last.
     *
     * @param  list<list<mixed>>  $rows
     * @return array<string, array{int, list<mixed>}>
     */
    private static function monthRows(array $rows): array
    {
        $byMonth = [];

        foreach (array_slice($rows, 1, null, true) as $index => $row) {
            $month = self::monthOf($row[0] ?? null);

            if ($month instanceof CarbonImmutable) {
                $byMonth[$month->toDateString()] = [$index + 1, $row];
            }
        }

        return $byMonth;
    }

    /**
     * An amount in a cell, or null when it is blank.
     *
     * @param  list<mixed>  $row
     * @param  int  $position  The row number as the sheet shows it, for a message.
     *
     * @throws SheetImportFailed when the cell holds something that is not a number
     */
    private static function cell(string $tab, array $row, int $column, int $position): ?Money
    {
        $value = self::value($tab, $row, $column, $position);

        return $value === null ? null : self::kronorToMoney($value);
    }

    /**
     * A number in a cell as it stands, or null when the cell is blank.
     *
     * @param  list<mixed>  $row
     *
     * @throws SheetImportFailed when the cell holds something that is not a number
     */
    private static function value(string $tab, array $row, int $column, int $position): int|float|string|null
    {
        $value = $row[$column] ?? null;

        if ($value === null || (is_string($value) && mb_trim($value) === '')) {
            return null;
        }

        if (is_int($value) || is_float($value) || (is_string($value) && is_numeric(str_replace(',', '.', mb_trim($value))))) {
            return $value;
        }

        throw SheetImportFailed::notANumber($tab, self::letter($column).$position);
    }

    /**
     * A non-negative decimal as text, for an input: `212.345`. A blank cell is zero.
     *
     * @param  list<mixed>  $row
     *
     * @throws SheetImportFailed when the cell is not a number, or is negative
     */
    private static function decimal(string $tab, array $row, int $column, int $position): string
    {
        $value = self::value($tab, $row, $column, $position);

        if ($value === null) {
            return '0';
        }

        $text = is_float($value) ? number_format($value, 10, '.', '') : str_replace(',', '.', mb_trim((string) $value));

        if (preg_match('/^\d+(?:\.\d+)?$/D', $text) !== 1) {
            throw SheetImportFailed::notANumber($tab, self::letter($column).$position);
        }

        return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
    }

    /**
     * The columns of a tab of costs from column C on, named by the header, with each month's cell.
     *
     * @param  array<string, list<list<mixed>>>  $sheets
     * @return array<string, array<string, Money|null>>
     */
    private static function columns(array $sheets, string $tab): array
    {
        $rows = self::rows($sheets, $tab);
        $columns = [];

        foreach (array_slice($rows[0] ?? [], 2, null, true) as $index => $header) {
            $name = is_string($header) ? mb_trim($header) : '';

            if ($name === '') {
                continue;
            }

            $columns[$name] = [];

            foreach (array_slice($rows, 1, null, true) as $number => $row) {
                $month = self::monthOf($row[0] ?? null);

                if ($month instanceof CarbonImmutable) {
                    $columns[$name][$month->toDateString()] = self::cell($tab, $row, $index, $number + 1);
                }
            }
        }

        return $columns;
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheets
     * @return array<string, array{planned: Money, total: Money, savings: Money, hardcoded: bool, comment: string|null}>
     */
    private static function loan(array $sheets): array
    {
        $loan = [];
        $rows = self::rows($sheets, self::LOAN);

        foreach (array_slice($rows, 1, null, true) as $number => $row) {
            $month = self::monthOf($row[0] ?? null);
            $total = self::cell(self::LOAN, $row, 3, $number + 1);

            if (! $month instanceof CarbonImmutable || ! $total instanceof Money) {
                continue;
            }

            // The tab's total sums everything from the interest on; a bill typed over the formula does not add up to it.
            $sum = Money::zero(self::CURRENCY);

            foreach (array_keys(array_slice($row, 4, null, true)) as $column) {
                $sum = $sum->plus(is_numeric($row[$column] ?? null) ? self::kronorToMoney($row[$column]) : Money::zero(self::CURRENCY));
            }

            $hardcoded = self::wholeKronor($sum)->minor !== $total->minor;
            $other = self::cell(self::LOAN, $row, 6, $number + 1) ?? Money::zero(self::CURRENCY);
            $interest = self::cell(self::LOAN, $row, 4, $number + 1) ?? Money::zero(self::CURRENCY);
            $amortisation = self::cell(self::LOAN, $row, 5, $number + 1) ?? Money::zero(self::CURRENCY);
            $comment = is_string($row[7] ?? null) && mb_trim($row[7]) !== '' ? mb_trim($row[7]) : null;

            $loan[$month->toDateString()] = [
                'planned' => $hardcoded ? self::wholeKronor($interest->plus($amortisation)) : $total,
                'total' => $total,
                'savings' => Money::of(max(0, -$other->minor), self::CURRENCY),
                'hardcoded' => $hardcoded,
                'comment' => $comment,
            ];
        }

        return $loan;
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheets
     * @return array<string, ElectricityInputs>
     */
    private static function electricity(array $sheets): array
    {
        $inputs = [];

        foreach (array_slice(self::rows($sheets, self::ELECTRICITY), 1, null, true) as $number => $row) {
            $month = self::monthOf($row[0] ?? null);

            if (! $month instanceof CarbonImmutable) {
                continue;
            }

            $inputs[$month->toDateString()] = new ElectricityInputs(
                spotOre: self::decimal(self::ELECTRICITY, $row, 2, $number + 1),
                variableOre: self::decimal(self::ELECTRICITY, $row, 3, $number + 1),
                markupOre: self::decimal(self::ELECTRICITY, $row, 4, $number + 1),
                kwh: self::decimal(self::ELECTRICITY, $row, 6, $number + 1),
                gridFeeMinor: (self::cell(self::ELECTRICITY, $row, 7, $number + 1) ?? Money::zero(self::CURRENCY))->minor,
            );
        }

        return $inputs;
    }

    /**
     * @param  array<string, list<list<mixed>>>  $sheets
     * @return array<string, MeteredInputs>
     */
    private static function water(array $sheets): array
    {
        $inputs = [];

        foreach (array_slice(self::rows($sheets, self::WATER), 1, null, true) as $number => $row) {
            $month = self::monthOf($row[0] ?? null);

            if (! $month instanceof CarbonImmutable) {
                continue;
            }

            $inputs[$month->toDateString()] = new MeteredInputs(
                unitPriceMinor: (self::cell(self::WATER, $row, 1, $number + 1) ?? Money::zero(self::CURRENCY))->minor,
                quantity: self::decimal(self::WATER, $row, 2, $number + 1),
            );
        }

        return $inputs;
    }

    /**
     * Rounded half up to a whole krona.
     */
    private static function wholeKronor(Money $money): Money
    {
        return Money::of(intdiv($money->minor + 50, 100) * 100, $money->currency);
    }

    private static function letter(int $column): string
    {
        return substr('ABCDEFGHIJKLMNOPQRSTUVWXYZ', $column, 1);
    }
}
