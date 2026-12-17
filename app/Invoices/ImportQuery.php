<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Households\Household;
use Illuminate\Contracts\Pagination\CursorPaginator;

/**
 * The reading side of the invoice imports: a household's imports as the API lists them, newest first. The API and the
 * invoices page read through it, so the page can never show a list the API would not.
 */
final class ImportQuery
{
    /** How many imports one page holds. */
    public const int PAGE_SIZE = 50;

    /**
     * One page of the household's imports, newest first. With a `$status` only imports in it; without, every status
     * except `discarded`. `cursor` is read by the paginator itself.
     *
     * @return CursorPaginator<int, InvoiceImport>
     */
    public static function page(Household $household, ?InvoiceImportStatus $status): CursorPaginator
    {
        return $household->invoiceImports()
            ->withDuplicateOf()
            ->when($status instanceof InvoiceImportStatus, fn ($query) => $query->where('status', $status?->value))
            ->when(! $status instanceof InvoiceImportStatus, fn ($query) => $query->where('status', '!=', InvoiceImportStatus::Discarded->value))
            ->latest()
            ->orderByDesc('id')
            ->cursorPaginate(self::PAGE_SIZE)
            ->withQueryString();
    }
}
