<?php

declare(strict_types=1);

namespace App\Invoices;

/**
 * Where an uploaded invoice is in its way from a PDF to a line of a month.
 */
enum InvoiceImportStatus: string
{
    /** Uploaded and waiting for, or being read by, the extraction job. */
    case Queued = 'queued';

    /** Read by the AI and waiting for a person to review and confirm it. */
    case Extracted = 'extracted';

    /** The AI could not read it; `error` says why. */
    case Failed = 'failed';

    /** A person confirmed it and its amount is on a line of a month. */
    case Confirmed = 'confirmed';

    /** A person threw it away; its PDF is deleted and the row stays as history. */
    case Discarded = 'discarded';
}
