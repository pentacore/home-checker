<?php

declare(strict_types=1);

namespace App\Sheet;

use App\Costs\MonthKey;
use App\Money\Money;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * The sheet cannot be imported: the workbook is not the household sheet, or the household is not ready for it. The
 * message names what is wrong, in the language of the console, and nothing has been written.
 */
final class SheetImportFailed extends RuntimeException
{
    /**
     * A reason a household cannot take the import that is already worded, such as why a month cannot be planned.
     */
    public static function because(string $reason): self
    {
        return new self($reason);
    }

    public static function missingTab(string $tab): self
    {
        return new self(__('The workbook has no tab called :tab.', ['tab' => $tab]));
    }

    public static function notANumber(string $tab, string $cell): self
    {
        return new self(__('The cell :cell on the tab :tab is not a number.', ['cell' => $cell, 'tab' => $tab]));
    }

    public static function noRow(CarbonInterface $month): self
    {
        return new self(__('The sheet has no row for :month.', ['month' => MonthKey::format($month)]));
    }

    public static function alreadyHasCosts(): self
    {
        return new self(__('The household already has cost items, so the sheet cannot be imported into it.'));
    }

    public static function differentIncome(string $name, Money $existing, Money $sheet, CarbonInterface $month): self
    {
        return new self(__(':name already has an income that differs from the sheet (:existing against :sheet from :month). Delete that income on the household settings page (an income can be deleted while it starts after the latest stored month) and import again. An income that a stored month rests on cannot be deleted: import the sheet before entering incomes by hand.', [
            'name' => $name,
            'existing' => SheetData::formatKronor($existing),
            'sheet' => SheetData::formatKronor($sheet),
            'month' => MonthKey::format($month),
        ]));
    }

    public static function duplicateName(string $name): self
    {
        return new self(__('Two costs in the sheet are both called :name.', ['name' => $name]));
    }

    public static function notKronor(string $currency): self
    {
        return new self(__('The sheet is in kronor, but the household counts in :currency.', ['currency' => $currency]));
    }

    public static function monthFailed(CarbonInterface $month, string $reason): self
    {
        return new self(__('The month :month could not be imported: :reason', ['month' => MonthKey::format($month), 'reason' => $reason]));
    }

    public static function notDividedBetweenTwo(string $name, CarbonInterface $month): self
    {
        return new self(__('The sheet divides every month between the payer and :name, but in :month :name is not on a share of the costs, or is not the only one who contributes. Change the contributions and import again.', [
            'name' => $name,
            'month' => MonthKey::format($month),
        ]));
    }

    public static function monthExists(CarbonInterface $month): self
    {
        return new self(__('The household already has the month :month, which the import would make again. The sheet cannot be imported over it.', ['month' => MonthKey::format($month)]));
    }

    public static function noMonthToImport(CarbonInterface $first, CarbonInterface $last): self
    {
        return new self(__('The sheet starts in :first, so there is no month to import up to :last.', ['first' => MonthKey::format($first), 'last' => MonthKey::format($last)]));
    }
}
