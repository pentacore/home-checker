<?php

declare(strict_types=1);

namespace App\Sheet;

/**
 * Reads a workbook file into the cached values of its tabs. Formulas are never evaluated: a cell is the value the
 * spreadsheet program saved with it.
 */
interface WorkbookReader
{
    /**
     * Every tab of the workbook, in order, by name: its rows from the first, each a list of cell values from the first
     * column. A cell is a number, a string, a date (`DateTimeInterface`) or null when it is empty.
     *
     * @return array<string, list<list<mixed>>>
     */
    public function sheets(string $path): array;
}
