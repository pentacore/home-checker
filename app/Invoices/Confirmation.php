<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Costs\MonthLineView;
use Carbon\CarbonImmutable;

/**
 * The result of confirming an invoice: the import as it is now, the month it was booked in (its first day) and the line
 * that holds the amount, as that month shows it.
 */
final readonly class Confirmation
{
    public function __construct(
        public InvoiceImport $import,
        public CarbonImmutable $month,
        public MonthLineView $line,
    ) {}
}
