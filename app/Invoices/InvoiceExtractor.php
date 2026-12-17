<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Invoices\Exceptions\ExtractionFailed;

/**
 * Reads the fields of an invoice PDF. It only reads: nothing it returns is saved anywhere by the extractor, and what
 * comes back has been through the normaliser, so a field it could not trust is empty and flagged.
 */
interface InvoiceExtractor
{
    /**
     * @param  string  $absolutePath  the PDF on disk
     * @param  string  $originalName  the name the person uploaded it under; it can hold personal data, so it is not sent on
     *
     * @throws ExtractionFailed with a message in the language of the request, also when no provider is configured
     */
    public function extract(string $absolutePath, string $originalName): ExtractedInvoice;
}
