<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Costs\MonthKey;
use App\Households\Household;
use App\Sheet\ParityMonth;
use App\Sheet\ParityReport;
use App\Sheet\SheetData;
use App\Sheet\SheetImporter;
use App\Sheet\SheetImportFailed;
use App\Sheet\WorkbookReader;
use Carbon\CarbonImmutable;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use InvalidArgumentException;
use Throwable;

#[Signature('homechecker:import-sheet {file : The .xlsx export of the household sheet} {--household= : Id of the household to import into; the only household by default} {--through= : The last month to migrate as YYYY-MM; last month by default} {--dry-run : Run the whole import, show the report and write nothing}')]
#[Description('Import the household sheet once: incomes, costs, and a closed month for every month before the current one')]
class ImportSheetCommand extends Command
{
    /**
     * Prints how each month compares with the sheet. Exit code 1 when nothing could be imported, or when a month's total
     * differs from the sheet's by more than its rounding: nothing is written then.
     */
    public function handle(SheetImporter $importer, WorkbookReader $reader): int
    {
        try {
            $through = $this->through();
            $household = $this->household();
            $file = (string) $this->argument('file');

            if (! is_file($file)) {
                throw SheetImportFailed::because(__('The file :file does not exist.', ['file' => $file]));
            }

            $data = SheetData::fromSheets($this->read($reader, $file));
            $this->printGroupColumns($data);
            $report = $importer->import($data, $household, $through, (bool) $this->option('dry-run'));
        } catch (SheetImportFailed $sheetImportFailed) {
            $this->components->error($sheetImportFailed->getMessage());

            return self::FAILURE;
        }

        $this->printReport($report);

        if ($report->hasUnexplainedDifference()) {
            $months = collect($report->months)->filter(fn (ParityMonth $month): bool => $month->unexplained)->map(fn (ParityMonth $month): string => MonthKey::format($month->month))->implode(', ');
            $this->components->error(__('The totals of :months do not match the sheet and cannot be explained. Nothing was written.', ['months' => $months]));

            return self::FAILURE;
        }

        if (! $report->written) {
            $this->components->info(__('Dry run: nothing was written.'));

            return self::SUCCESS;
        }

        $this->components->info(__('Imported :count months from the sheet.', ['count' => count($report->months)]));

        return self::SUCCESS;
    }

    /**
     * Says which group columns of the overview are set against the lines, and warns for each one the header lacks:
     * a missing column is not compared, so it could hide a difference.
     */
    private function printGroupColumns(SheetData $data): void
    {
        $this->line((string) __('Group columns compared: :columns', ['columns' => $data->groupColumns === [] ? '-' : implode(', ', $data->groupColumns)]));

        foreach ($data->missingGroupColumns() as $column) {
            $this->components->warn((string) __('The group column :column was not found in Översikt and is not compared.', ['column' => $column]));
        }
    }

    /**
     * @return array<string, list<list<mixed>>>
     *
     * @throws SheetImportFailed
     */
    private function read(WorkbookReader $reader, string $file): array
    {
        try {
            return $reader->sheets($file);
        } catch (Throwable $throwable) {
            throw SheetImportFailed::because(__('The workbook could not be read: :reason', ['reason' => $throwable->getMessage()]));
        }
    }

    /**
     * @throws SheetImportFailed
     */
    private function through(): CarbonImmutable
    {
        $option = $this->option('through');

        if ($option === null) {
            return CarbonImmutable::now()->startOfMonth()->subMonthNoOverflow();
        }

        try {
            return MonthKey::parse((string) $option);
        } catch (InvalidArgumentException) {
            throw SheetImportFailed::because(__('":value" is not a month as YYYY-MM.', ['value' => (string) $option]));
        }
    }

    /**
     * @throws SheetImportFailed
     */
    private function household(): Household
    {
        $option = $this->option('household');

        if ($option !== null) {
            $household = is_numeric($option) ? Household::query()->find((int) $option) : null;

            return $household ?? throw SheetImportFailed::because(__('Household :id does not exist.', ['id' => (string) $option]));
        }

        $households = Household::query()->orderBy('id')->limit(2)->get();

        throw_if($households->isEmpty(), SheetImportFailed::because(__('There is no household to import into.')));
        throw_if($households->count() > 1, SheetImportFailed::because(__('There is more than one household. Choose one with --household=<id>.')));

        return $households->firstOrFail();
    }

    private function printReport(ParityReport $report): void
    {
        $this->table(
            [__('Month'), __('Sheet total'), __('App total'), __('Sheet transfer'), __('App transfer'), __('Overridden'), __('Explanation')],
            collect($report->months)->map(fn (ParityMonth $month): array => [
                MonthKey::format($month->month),
                SheetData::formatKronor($month->sheetTotal),
                SheetData::formatKronor($month->appTotal),
                SheetData::formatKronor($month->sheetTransfer),
                SheetData::formatKronor($month->appCalculatedTransfer),
                $month->overridden ? __('Yes') : __('No'),
                $month->explanation ?? '',
            ])->all(),
        );
    }
}
