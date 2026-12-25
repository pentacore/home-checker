<?php

declare(strict_types=1);

namespace Tests\Support;

use Carbon\CarbonImmutable;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;

/**
 * A synthetic household workbook in the shape of the real sheet (the tabs, the header rows, the columns and the
 * quirks), with invented figures only. The real export is personal data and never enters the repository.
 *
 * The quirks it keeps: the first month has no loan and a partner amount at a fixed 36 %; the second month's loan is a
 * hardcoded bill with a savings offset; the electricity and water tabs have a row for the first three months only, the
 * later months looking up the last row; the apartment tab has no row for the last month; a kindergarten fee is blank
 * for one month; a parking fee starts in November.
 */
final class FakeWorkbook
{
    private const int AUGUST = 46235;

    private const int SEPTEMBER = 46266;

    private const int OCTOBER = 46296;

    private const int NOVEMBER = 46327;

    private const int DECEMBER = 46357;

    private const int JANUARY = 46388;

    /**
     * The cached values of every tab, row by row, as a workbook reader returns them. The row of a month has the month
     * as an Excel serial (October is a real date instead, as both occur). Row 0 of each tab is the header.
     *
     * @return array<string, list<list<mixed>>>
     */
    public static function sheets(): array
    {
        $share = 22000 / 63000;
        $partner = static fn (int $housingAndLoan, int $rest): int => (int) (ceil((($housingAndLoan * $share) + ($rest * 0.5)) / 100) * 100);

        return [
            'Översikt' => [
                ['Månad', 'Sam', 'Alex', 'Totalt', 'Avgift', 'Lån', 'El', 'Vatten', 'Övrigt'],
                // August: the partner amount is a fixed 36 % of the total, rounded up to ten.
                [self::AUGUST, 7141 - 2580, 2580, 7141, 5200, 0, 0, 0, 1941],
                [self::SEPTEMBER, 19494 - $partner(18200, 1294), $partner(18200, 1294), 19494, 5200, 13000, 448, 385, 461],
                [CarbonImmutable::parse('2026-10-01'), 16815 - $partner(13791, 3024), $partner(13791, 3024), 16815, 5200, 8591, 653, 440, 1931],
                [self::NOVEMBER, 17256 - $partner(14232, 3024), $partner(14232, 3024), 17256, 5650, 8582, 653, 440, 1931],
                [self::DECEMBER, 17247 - $partner(14223, 3024), $partner(14223, 3024), 17247, 5650, 8573, 653, 440, 1931],
                // A forecast row: never migrated.
                [self::JANUARY, 17238 - $partner(14214, 3024), $partner(14214, 3024), 17238, 5650, 8564, 653, 440, 1931],
            ],
            'Ekonomi' => [
                ['', 'Sam', 'Alex', 'Totalt'],
                ['Inkomst', 41000.0, 22000.0, 63000],
                ['Andel Lån/Avgift', 41000 / 63000, $share, 1],
                ['Andel Annat', 0.5, 0.5, 1],
            ],
            'Lägenhet' => [
                ['Månad', 'Totalt', 'Avgift till förening', 'Bränsle', 'Inglasning', 'Parkering'],
                [self::AUGUST, 5200, 4073.0, 912.4, 214.35, null],
                [self::SEPTEMBER, 5200, 4073, 912.4, 214.35, null],
                [CarbonImmutable::parse('2026-10-01'), 5200, 4073, 912.4, 214.35, null],
                [self::NOVEMBER, 5650, 4223.0, 912.4, 214.35, 300.0],
                [null, null],
            ],
            'Lån' => [
                ['Månad', 'Lån', 'Ränta %', 'Total', 'Ränta Kr', 'Amortering', 'Övrigt', 'Kommentar'],
                [self::AUGUST, 2000000.0, 0.03, 0, 0, 0.0, null, null],
                // The hardcoded bill of 16 500 less 3 500 from savings.
                [self::SEPTEMBER, 2000000, 0.03, 13000, 5000.0, 3600.0, -3500, 'Från sparande'],
                [self::OCTOBER, 1996400, 0.03, 8591, 4991.0, 3600.0, null, null],
                [self::NOVEMBER, 1992800, 0.03, 8582, 4982.0, 3600.0, null, null],
                [self::DECEMBER, 1989200, 0.03, 8573, 4973.0, 3600.0, null, null],
            ],
            'El' => [
                ['Månad', 'total', 'Elpris', 'Rörliga kostnader', 'Påslag', 'kr/kwh', 'använding', 'Elnät', 'kr/kwh', 'tot elhandel'],
                [self::AUGUST, 0, 0.0, 0.0, 0.0, 0, 0.0, 0.0, 0, 0],
                [self::SEPTEMBER, 448, 60.0, 7.0, 6.0, 73.0, 200.0, 265.0, 2.24, 182.5],
                [self::OCTOBER, 653, 80.0, 8.0, 6.0, 94.0, 300.0, 300.0, 2.176666667, 352.5],
                [null, 0, null, null, null, 0, 0.0, 0.0, 0, 0],
            ],
            'Vatten' => [
                ['Månad', 'kr/m3', 'använding', 'total'],
                [self::AUGUST, 110.0, 0.0, 0],
                [self::SEPTEMBER, 110.0, 3.5, 385.0],
                [self::OCTOBER, 110.0, 4.0, 440.0],
                [null, null, null, null],
            ],
            'Försäkringar & Tjänster' => [
                ['Månad', 'Total', 'Bredband', 'Hemförsäkring', 'Barnförsäkring', 'Förskola'],
                [self::AUGUST, 1941, 329.0, 0.0, 132.0, 1480.0],
                [self::SEPTEMBER, 461, 329.0, 0.0, 132.0, null],
                [self::OCTOBER, 1931, 329.0, 0.0, 132.0, 1470.0],
                [null, null],
            ],
        ];
    }

    /**
     * Writes the tabs as a real .xlsx file.
     *
     * @param  array<string, list<list<mixed>>>  $sheets
     */
    public static function write(array $sheets, string $path): void
    {
        $writer = new Writer;
        $writer->openToFile($path);

        $first = true;

        foreach ($sheets as $name => $rows) {
            $sheet = $first ? $writer->getCurrentSheet() : $writer->addNewSheetAndMakeItCurrent();
            $sheet->setName($name);
            $first = false;

            foreach ($rows as $row) {
                $writer->addRow(Row::fromValues($row));
            }
        }

        $writer->close();
    }
}
