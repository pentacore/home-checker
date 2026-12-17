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
                [self::AUGUST, 6994 - 2520, 2520, 6994, 5200, 0, 0, 0, 1794],
                [self::SEPTEMBER, 19462 - $partner(18200, 1262), $partner(18200, 1262), 19462, 5200, 13000, 433, 385, 444],
                [CarbonImmutable::parse('2026-10-01'), 17067 - $partner(14190, 2877), $partner(14190, 2877), 17067, 5200, 8990, 653, 440, 1784],
                [self::NOVEMBER, 17507 - $partner(14630, 2877), $partner(14630, 2877), 17507, 5650, 8980, 653, 440, 1784],
                [self::DECEMBER, 17497 - $partner(14620, 2877), $partner(14620, 2877), 17497, 5650, 8970, 653, 440, 1784],
                // A forecast row: never migrated.
                [self::JANUARY, 17487 - $partner(14610, 2877), $partner(14610, 2877), 17487, 5650, 8960, 653, 440, 1784],
            ],
            'Ekonomi' => [
                ['', 'Sam', 'Alex', 'Totalt'],
                ['Inkomst', 41000.0, 22000.0, 63000],
                ['Andel Lån/Avgift', 41000 / 63000, $share, 1],
                ['Andel Annat', 0.5, 0.5, 1],
            ],
            'Lägenhet' => [
                ['Månad', 'Totalt', 'Avgift till förening', 'Bränsle', 'Inglasning', 'Parkering'],
                [self::AUGUST, 5200, 4000.0, 912.4, 287.35, null],
                [self::SEPTEMBER, 5200, 4000, 912.4, 287.35, null],
                [CarbonImmutable::parse('2026-10-01'), 5200, 4000, 912.4, 287.35, null],
                [self::NOVEMBER, 5650, 4150.0, 912.4, 287.35, 300.0],
                [null, null],
            ],
            'Lån' => [
                ['Månad', 'Lån', 'Ränta %', 'Total', 'Ränta Kr', 'Amortering', 'Övrigt', 'Kommentar'],
                [self::AUGUST, 2000000.0, 0.03, 0, 0, 0.0, null, null],
                // The hardcoded bill of 17 000 less 4 000 from savings.
                [self::SEPTEMBER, 2000000, 0.03, 13000, 5000.0, 4000.0, -4000, 'Från sparande'],
                [self::OCTOBER, 1996000, 0.03, 8990, 4990.0, 4000.0, null, null],
                [self::NOVEMBER, 1992000, 0.03, 8980, 4980.0, 4000.0, null, null],
                [self::DECEMBER, 1988000, 0.03, 8970, 4970.0, 4000.0, null, null],
            ],
            'El' => [
                ['Månad', 'total', 'Elpris', 'Rörliga kostnader', 'Påslag', 'kr/kwh', 'använding', 'Elnät', 'kr/kwh', 'tot elhandel'],
                [self::AUGUST, 0, 0.0, 0.0, 0.0, 0, 0.0, 0.0, 0, 0],
                [self::SEPTEMBER, 433, 60.0, 7.0, 6.0, 73.0, 200.0, 250.0, 2.165, 182.5],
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
                [self::AUGUST, 1794, 299.0, 0.0, 145.0, 1350.0],
                [self::SEPTEMBER, 444, 299.0, 0.0, 145.0, null],
                [self::OCTOBER, 1784, 299.0, 0.0, 145.0, 1340.0],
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
