<?php

declare(strict_types=1);

namespace App\Invoices\Exceptions;

use RuntimeException;
use Throwable;

/**
 * The invoice could not be read. The message is worded for the person (translated) and never carries the provider's
 * own error text, which can echo keys or content; the provider's exception is kept as the previous one for the log.
 */
final class ExtractionFailed extends RuntimeException
{
    public static function notConfigured(): self
    {
        return new self(__('No AI provider is configured for reading invoices.'));
    }

    public static function unreadableFile(): self
    {
        return new self(__('The invoice file could not be read.'));
    }

    public static function providerFailed(Throwable $previous): self
    {
        return new self(__('The AI provider could not read the invoice.'), previous: $previous);
    }
}
