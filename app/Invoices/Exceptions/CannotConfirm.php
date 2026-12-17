<?php

declare(strict_types=1);

namespace App\Invoices\Exceptions;

use App\Costs\MonthKey;
use App\Invoices\InvoiceImportStatus;
use Carbon\CarbonInterface;
use RuntimeException;

/**
 * An invoice cannot be confirmed as asked: it is not waiting for review, its month is closed, it repeats one that was
 * confirmed, or the line it was meant for already has an invoice. Nothing was changed. The message is in the language
 * of the caller and is what the API answers with, as a 409 (`$status`) or, when the request is not acceptable as it
 * stands, a 422 with `errors`.
 */
final class CannotConfirm extends RuntimeException
{
    /**
     * @param  array<string, list<string>>  $errors  Messages by field, for a 422.
     */
    private function __construct(string $message, public readonly int $status = 409, public readonly array $errors = [])
    {
        parent::__construct($message);
    }

    /**
     * Only an extracted import is waiting for a person.
     */
    public static function notWaiting(InvoiceImportStatus $status): self
    {
        return new self($status === InvoiceImportStatus::Confirmed
            ? __('This invoice has already been confirmed.')
            : __('Only an invoice that is waiting for review can be confirmed.'));
    }

    public static function monthClosed(CarbonInterface $month): self
    {
        return new self(__('The month :month is closed. Confirm with reopen set to reopen it for this invoice.', ['month' => MonthKey::format($month)]));
    }

    public static function duplicate(int $importId): self
    {
        return new self(__('This invoice looks like one that is already confirmed (import :id): the same supplier, invoice number and period. Confirm with allow_duplicate set to book it anyway.', ['id' => $importId]));
    }

    public static function lineHasInvoice(int $importId): self
    {
        return new self(__('That line already has an invoice (import :id). Choose another line, or add this invoice as a one-off line.', ['id' => $importId]));
    }

    /**
     * The request names something that is not so: a 422 on the field.
     */
    public static function invalid(string $field, string $message): self
    {
        return new self($message, 422, [$field => [$message]]);
    }
}
