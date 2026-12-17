<?php

declare(strict_types=1);

namespace App\Invoices;

use App\Invoices\Exceptions\ExtractionFailed;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Files\LocalDocument;
use Throwable;

/**
 * Asks the configured laravel/ai provider to read the PDF, as an attachment with a structured-output schema, and
 * normalises the answer. The provider and model come from `config('invoices')` only; with none configured, or one without an API key, it fails
 * rather than fall back to a default provider or send the file unauthenticated, because the invoice is personal data. For the same reason the provider
 * gets a neutral file name, not the one the person uploaded it under.
 */
final class LaravelAiInvoiceExtractor implements InvoiceExtractor
{
    /**
     * The name the provider sees the PDF under.
     */
    public const string PROVIDER_FILE_NAME = 'invoice.pdf';

    /** Drivers of laravel/ai that authenticate without an `ai.providers.<name>.key`. */
    private const array DRIVERS_WITHOUT_KEY = ['ollama', 'bedrock'];

    public function extract(string $absolutePath, string $originalName): ExtractedInvoice
    {
        $provider = config('invoices.provider');
        $model = config('invoices.model');
        $timeout = config('invoices.timeout');

        throw_unless(is_string($provider) && $provider !== '' && $this->hasCredentials($provider), ExtractionFailed::notConfigured());
        throw_unless(is_file($absolutePath) && is_readable($absolutePath), ExtractionFailed::unreadableFile());

        try {
            $response = InvoiceAgent::make()->prompt(
                'Read the attached invoice.',
                [new LocalDocument($absolutePath, 'application/pdf')->as(self::PROVIDER_FILE_NAME)],
                provider: $provider,
                model: is_string($model) && $model !== '' ? $model : null,
                timeout: is_int($timeout) ? $timeout : null,
            );

            return InvoiceNormaliser::fromProvider($response->toArray());
        } catch (Throwable $throwable) {
            // Never the message: a provider's or Guzzle's text can echo key fragments, URLs and parts of the body.
            Log::warning('Invoice extraction failed.', ['exception' => $throwable::class, 'status' => $this->httpStatus($throwable)]);

            throw ExtractionFailed::providerFailed($throwable);
        }
    }

    /**
     * Whether the named provider exists in `config('ai.providers')` and has what it needs to authenticate: an API key,
     * except for a provider that is local (`ollama`) or uses AWS credentials (`bedrock`). Without it the PDF would be
     * sent to the provider unauthenticated, to fail there.
     */
    private function hasCredentials(string $provider): bool
    {
        $config = config('ai.providers.'.$provider);

        if (! is_array($config)) {
            return false;
        }

        if (in_array($config['driver'] ?? null, self::DRIVERS_WITHOUT_KEY, true)) {
            return true;
        }

        return is_string($config['key'] ?? null) && $config['key'] !== '';
    }

    /**
     * The HTTP status of the failed request, when the failure (or what it wraps) is one.
     */
    private function httpStatus(Throwable $throwable): ?int
    {
        for ($e = $throwable; $e instanceof Throwable; $e = $e->getPrevious()) {
            if ($e instanceof RequestException) {
                return $e->response->status();
            }
        }

        return null;
    }
}
