<?php

declare(strict_types=1);

namespace App\Http\Resources;

use App\Invoices\ExtractedInvoice;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use App\Money\Money;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An uploaded invoice PDF and what the AI read from it. Nothing here is a decision: it is what a person reviews.
 *
 * @property InvoiceImport $resource
 */
final class InvoiceImportResource extends JsonResource
{
    /**
     * @return array{id: int, status: InvoiceImportStatus, original_name: string, size_bytes: int, error: string|null, extracted: array{supplier: string|null, document_type: string, invoice_number: string|null, period_start: string|null, period_end: string|null, issue_date: string|null, due_date: string|null, total: MoneyResource|null, vat: MoneyResource|null, kwh: string|null, price_per_kwh_ore: string|null, grid_fee: MoneyResource|null, quantity: string|null, unit: string|null}|null, flags: list<string>, duplicate_of: int|null, created_at: string|null, confirmed_at: string|null, cost_month_line_id: int|null}
     */
    public function toArray(Request $request): array
    {
        $import = $this->resource;
        $invoice = $import->extractedInvoice();

        return [
            'id' => $import->id,
            /** `queued` (waiting for the AI), `extracted` (waiting for a person to review it), `failed` (the AI could not read it), `confirmed` (its amount is on a month line) or `discarded`. */
            'status' => $import->status,
            /** The name the file was uploaded under, cleaned for display. */
            'original_name' => $import->original_name,
            /** The size of the PDF in bytes. */
            'size_bytes' => $import->size_bytes,
            /** Why the AI could not read it, when `status` is `failed`; otherwise null. */
            'error' => $import->error,
            /** What the AI read, with the fields it could not trust left empty (see `flags`); null until it has read the file. Amounts are money (minor units and currency), dates are `Y-m-d`, `kwh`, `price_per_kwh_ore` and `quantity` are decimal strings. */
            'extracted' => $invoice instanceof ExtractedInvoice ? $this->extracted($invoice) : null,
            /** What the AI's answer could not be trusted on: `total_missing`, `currency_unknown`, `date_out_of_range`, `total_not_positive`, `amount_ambiguous`, `period_reversed` or `due_before_issue`. Empty before the file is read. */
            'flags' => $invoice instanceof ExtractedInvoice ? $invoice->flags : [],
            /** The id of the earlier import of the household with exactly the same file (one that is not discarded), or null. */
            'duplicate_of' => $import->duplicateOfId(),
            /** When the file was uploaded, ISO 8601. */
            'created_at' => $import->created_at?->toIso8601String(),
            /** When a person confirmed it, ISO 8601; null until then. */
            'confirmed_at' => $import->confirmed_at?->toIso8601String(),
            /** The month line the amount went to, once confirmed; null if not confirmed or if the line was deleted since. */
            'cost_month_line_id' => $import->cost_month_line_id,
        ];
    }

    /**
     * @return array{supplier: string|null, document_type: string, invoice_number: string|null, period_start: string|null, period_end: string|null, issue_date: string|null, due_date: string|null, total: MoneyResource|null, vat: MoneyResource|null, kwh: string|null, price_per_kwh_ore: string|null, grid_fee: MoneyResource|null, quantity: string|null, unit: string|null}
     */
    private function extracted(ExtractedInvoice $invoice): array
    {
        $money = fn (?Money $amount): ?MoneyResource => $amount instanceof Money ? MoneyResource::make($amount) : null;

        return [
            'supplier' => $invoice->supplier,
            /** `invoice`, `credit_note`, `reminder` or `other`. */
            'document_type' => $invoice->documentType,
            'invoice_number' => $invoice->invoiceNumber,
            /** The first day the invoice covers, `Y-m-d`. */
            'period_start' => $invoice->periodStart?->toDateString(),
            /** The last day the invoice covers, `Y-m-d`. */
            'period_end' => $invoice->periodEnd?->toDateString(),
            'issue_date' => $invoice->issueDate?->toDateString(),
            'due_date' => $invoice->dueDate?->toDateString(),
            /** What is to be paid; for a credit note the amount credited. */
            'total' => $money($invoice->total),
            'vat' => $money($invoice->vat),
            /** Electricity used, in kWh, as a decimal string. */
            'kwh' => $invoice->kwh,
            /** The price per kWh in öre, as a decimal string. */
            'price_per_kwh_ore' => $invoice->pricePerKwhOre,
            /** The grid fee (nätavgift) of an electricity invoice. */
            'grid_fee' => $money($invoice->gridFee),
            /** An amount in `unit`, such as the cubic metres of a water invoice, as a decimal string. */
            'quantity' => $invoice->quantity,
            'unit' => $invoice->unit,
        ];
    }
}
