<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Money\Money;
use Carbon\CarbonImmutable;

/**
 * What a person needs next to an extracted invoice to confirm it: the item it most likely belongs to, the month it is
 * for and where that month stands, whether it repeats an invoice that was already confirmed, and how its amount
 * compares with the previous month's. All of it is a suggestion; nothing is saved.
 */
final class InvoiceReview
{
    /** The share, in percent, the amount may differ from the previous month's before the review points it out. */
    private const int DEVIATION_PERCENT = 50;

    /**
     * @return array{suggested_item_id: int|null, month: string|null, duplicate_of_import: int|null, duplicate_line: int|null, previous_amount: Money|null, deviation_percent: string|null, month_status: 'planned'|'open'|'closed'|null}
     */
    public static function for(InvoiceImport $import): array
    {
        $invoice = $import->extractedInvoice();
        $empty = ['suggested_item_id' => null, 'month' => null, 'duplicate_of_import' => null, 'duplicate_line' => null, 'previous_amount' => null, 'deviation_percent' => null, 'month_status' => null];

        if (! $invoice instanceof ExtractedInvoice) {
            return $empty;
        }

        $household = $import->household;
        $month = $invoice->month();
        $item = (new InvoiceMatcher)->suggest($household, $invoice);
        $duplicate = self::duplicateOf($import, $invoice);
        $previous = $month instanceof CarbonImmutable && $item instanceof CostItem ? self::previousAmount($item, $month) : null;
        $stored = $month instanceof CarbonImmutable ? CostMonth::query()->where('household_id', $household->id)->where('month', $month->toDateString())->first() : null;

        return [
            'suggested_item_id' => $item?->id,
            'month' => $month?->format('Y-m'),
            'duplicate_of_import' => $duplicate?->id,
            'duplicate_line' => $duplicate?->cost_month_line_id,
            'previous_amount' => $previous,
            'deviation_percent' => self::deviation($invoice->total, $previous),
            'month_status' => $month instanceof CarbonImmutable ? ($stored instanceof CostMonth ? $stored->status->value : 'planned') : null,
        ];
    }

    /**
     * The confirmed import of the household this invoice repeats: the same supplier (as `InvoiceMatcher::supplierKey()`
     * reads it), invoice number and period. An invoice with no supplier or no number repeats nothing.
     */
    public static function duplicateOf(InvoiceImport $import, ExtractedInvoice $invoice): ?InvoiceImport
    {
        $key = InvoiceMatcher::supplierKey($invoice->supplier ?? '');

        if ($key === '' || $invoice->invoiceNumber === null) {
            return null;
        }

        $candidates = InvoiceImport::query()
            ->where('household_id', $import->household_id)
            ->where('status', InvoiceImportStatus::Confirmed->value)
            ->whereKeyNot($import->id)
            ->whereRaw("lower(extracted->>'invoice_number') = ?", [mb_strtolower($invoice->invoiceNumber)])
            ->orderBy('id')
            ->get();

        foreach ($candidates as $candidate) {
            $other = $candidate->extractedInvoice();

            if ($other instanceof ExtractedInvoice
                && InvoiceMatcher::supplierKey($other->supplier ?? '') === $key
                && $other->periodStart?->toDateString() === $invoice->periodStart?->toDateString()
                && $other->periodEnd?->toDateString() === $invoice->periodEnd?->toDateString()) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * What the item's line of the month before counted: its actual amount, else the planned one. Null when that month
     * is not stored or has no line of the item.
     */
    private static function previousAmount(CostItem $item, CarbonImmutable $month): ?Money
    {
        $line = CostMonthLine::query()
            ->whereIn('cost_month_id', CostMonth::query()->select('id')->where('household_id', $item->household_id)->where('month', $month->subMonthNoOverflow()->toDateString()))
            ->where('cost_item_id', $item->id)
            ->first();

        return $line?->effective();
    }

    /**
     * How far the invoice's total is from the previous amount, in percent of it with one decimal and a sign, when that
     * is more than 50 % and both are in the same currency; otherwise null.
     */
    private static function deviation(?Money $total, ?Money $previous): ?string
    {
        if (! $total instanceof Money || ! $previous instanceof Money || $total->currency !== $previous->currency || $previous->minor <= 0) {
            return null;
        }

        $difference = $total->minor - $previous->minor;

        if (abs($difference) * 100 <= self::DEVIATION_PERCENT * $previous->minor) {
            return null;
        }

        // Rounded half up (away from zero) to one decimal: bcdiv alone cuts, and 66.67 would read 66.6.
        $percent = bcdiv(bcmul((string) $difference, '100', 0), (string) $previous->minor, 6);

        return bcadd($percent, $difference < 0 ? '-0.05' : '0.05', 1);
    }
}
