<?php

declare(strict_types=1);

use App\Sheet\OpenSpoutWorkbookReader;
use App\Sheet\SheetData;
use App\Sheet\WorkbookReader;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Tests\Support\FakeWorkbook;

beforeEach(function (): void {
    $this->path = tempnam(sys_get_temp_dir(), 'reader').'.xlsx';
});

afterEach(function (): void {
    File::delete($this->path);
});

it('reads cached values and date serials from an xlsx', function (): void {
    $writer = new Writer;
    $writer->openToFile($this->path);
    $writer->getCurrentSheet()->setName('Första');
    $writer->addRow(Row::fromValues(['Månad', 'Belopp', 'Dubbelt']));
    $writer->addRow(new Row([
        Cell::fromValue(46235),
        Cell::fromValue(12.5),
        new FormulaCell('=B2*2', 25),
    ]));
    $writer->addRow(new Row([
        Cell::fromValue(CarbonImmutable::parse('2026-09-01'), (new Style)->withFormat('yyyy-mm-dd')),
        Cell::fromValue(null),
        Cell::fromValue('Från sparande'),
    ]));
    $writer->addNewSheetAndMakeItCurrent()->setName('Andra');
    $writer->addRow(Row::fromValues(['x']));
    $writer->close();

    // The writer saves a formula without the value a spreadsheet program would save with it: add it.
    $zip = new ZipArchive;
    $zip->open($this->path);
    $zip->addFromString('xl/worksheets/sheet1.xml', str_replace('<f>B2*2</f>', '<f>B2*2</f><v>25</v>', (string) $zip->getFromName('xl/worksheets/sheet1.xml')));
    $zip->close();

    $sheets = resolve(OpenSpoutWorkbookReader::class)->sheets($this->path);

    expect(array_keys($sheets))->toBe(['Första', 'Andra'])
        ->and($sheets['Första'][0])->toBe(['Månad', 'Belopp', 'Dubbelt'])
        // The serial of a date stays a number, and the formula gives the value it was last saved with.
        ->and($sheets['Första'][1])->toBe([46235, 12.5, 25])
        ->and($sheets['Första'][2][0])->toBeInstanceOf(DateTimeInterface::class)
        ->and($sheets['Första'][2][0]->format('Y-m-d'))->toBe('2026-09-01')
        ->and($sheets['Första'][2][2])->toBe('Från sparande')
        ->and($sheets['Andra'])->toBe([['x']]);
});

it('is the reader the app uses', function (): void {
    expect(resolve(WorkbookReader::class))->toBeInstanceOf(OpenSpoutWorkbookReader::class);
});

it('gives the same workbook data from a file as from the cached values', function (): void {
    FakeWorkbook::write(FakeWorkbook::sheets(), $this->path);

    $fromFile = SheetData::fromSheets(resolve(WorkbookReader::class)->sheets($this->path));

    expect($fromFile)->toEqual(SheetData::fromSheets(FakeWorkbook::sheets()));
});
