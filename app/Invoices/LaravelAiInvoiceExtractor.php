<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Invoices\Exceptions\ExtractionFailed;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\Files\LocalDocument;
use Throwable;

/**
 * Asks the configured laravel/ai provider to read the PDF, as an attachment with a structured-output schema, and
 * normalises the answer. The provider and model come from `config('invoices')` only; with none configured it fails
 * rather than fall back to a default provider, because the invoice is personal data.
 */
final class LaravelAiInvoiceExtractor implements InvoiceExtractor
{
    public function extract(string $absolutePath, string $originalName): ExtractedInvoice
    {
        $provider = config('invoices.provider');
        $model = config('invoices.model');
        $timeout = config('invoices.timeout');

        throw_unless(is_string($provider) && $provider !== '', ExtractionFailed::notConfigured());
        throw_unless(is_file($absolutePath) && is_readable($absolutePath), ExtractionFailed::unreadableFile());

        try {
            $response = InvoiceAgent::make()->prompt(
                'Read the attached invoice.',
                [new LocalDocument($absolutePath, 'application/pdf')->as($originalName)],
                provider: $provider,
                model: is_string($model) && $model !== '' ? $model : null,
                timeout: is_int($timeout) ? $timeout : null,
            );

            return InvoiceNormaliser::fromProvider($response->toArray());
        } catch (Throwable $throwable) {
            // The class and a short reason, never the response or the document.
            Log::warning('Invoice extraction failed.', ['exception' => $throwable::class, 'reason' => Str::limit($throwable->getMessage(), 200)]);

            throw ExtractionFailed::providerFailed($throwable);
        }
    }
}
