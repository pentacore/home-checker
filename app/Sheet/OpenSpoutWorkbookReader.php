<?php

declare(strict_types=1);

namespace App\Sheet;

use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader;

/**
 * Reads an .xlsx workbook with OpenSpout. A date cell comes back as a date and a plain number, such as the serial of a
 * date without a date format, as a number; a formula cell comes back as the value it was last saved with.
 */
final class OpenSpoutWorkbookReader implements WorkbookReader
{
    public function sheets(string $path): array
    {
        // Empty rows are kept, so a row keeps its place in the tab.
        $reader = new Reader(new Options(SHOULD_PRESERVE_EMPTY_ROWS: true));
        $reader->open($path);

        try {
            $sheets = [];

            foreach ($reader->getSheetIterator() as $sheet) {
                $rows = [];

                foreach ($sheet->getRowIterator() as $row) {
                    // A formula cell's own value is its formula: what the sheet shows is the value saved with it.
                    $rows[] = array_values(array_map(
                        static fn (Cell $cell): mixed => $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue(),
                        $row->cells,
                    ));
                }

                $sheets[$sheet->getName()] = $rows;
            }

            return $sheets;
        } finally {
            $reader->close();
        }
    }
}
