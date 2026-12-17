<?php

declare(strict_types=1);

namespace App\Invoices\Jobs;

use App\Http\Middleware\SetLocale;
use App\Invoices\Exceptions\ExtractionFailed;
use App\Invoices\InvoiceExtractor;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Has the AI read an uploaded invoice and records the answer on the import: `extracted` with the fields, or `failed` with
 * the reason. This is all it does. It writes to `invoice_imports` and nowhere else, so nothing the AI read can reach a
 * month, a line or a cost before a person has confirmed it.
 *
 * It runs once (`tries` 1): a second attempt would spend a second provider call on an answer that may be no better, and
 * a person can upload the file again. An import that is gone, discarded or no longer waiting is left alone, so a job that
 * outlives its import ends quietly instead of looping on an error. The reason is written in the language of the person who
 * uploaded.
 */
#[FailOnTimeout]
#[Timeout(120)]
#[Tries(1)]
final class ExtractInvoiceJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public function __construct(public readonly int $importId)
    {
        $this->onQueue('default');
    }

    public function handle(InvoiceExtractor $extractor): void
    {
        $import = InvoiceImport::query()->with('creator')->find($this->importId);

        if (! $import instanceof InvoiceImport || $import->status !== InvoiceImportStatus::Queued) {
            return;
        }

        $this->inLanguageOf($import, function () use ($import, $extractor): void {
            if (! file_exists($import->absolutePath())) {
                $this->record($import, InvoiceImportStatus::Failed, error: ExtractionFailed::unreadableFile()->getMessage());

                return;
            }

            try {
                $extracted = $extractor->extract($import->absolutePath(), $import->original_name);
            } catch (ExtractionFailed $extractionFailed) {
                $this->record($import, InvoiceImportStatus::Failed, error: $extractionFailed->getMessage());

                return;
            }

            $this->record($import, InvoiceImportStatus::Extracted, extracted: $extracted->toArray());
        });
    }

    /**
     * An error the job did not expect, or a timeout: the import ends failed with a fixed message, never the exception's
     * own text, which may hold a provider's words.
     */
    public function failed(Throwable $exception): void
    {
        $import = InvoiceImport::query()->with('creator')->find($this->importId);

        if (! $import instanceof InvoiceImport) {
            return;
        }

        $this->inLanguageOf($import, fn () => $this->record($import, InvoiceImportStatus::Failed, error: __('The invoice could not be read.')));
    }

    /**
     * Writes the outcome, unless the import is no longer waiting for it (a person discarded it while it was being read).
     *
     * @param  array<string, mixed>|null  $extracted
     */
    private function record(InvoiceImport $import, InvoiceImportStatus $status, ?array $extracted = null, ?string $error = null): void
    {
        DB::transaction(function () use ($import, $status, $extracted, $error): void {
            $locked = InvoiceImport::query()->lockForUpdate()->find($import->id);

            if ($locked instanceof InvoiceImport && $locked->status === InvoiceImportStatus::Queued) {
                $locked->update(['status' => $status, 'extracted' => $extracted, 'error' => $error]);
            }
        });
    }

    /**
     * Runs the work with the application in the language of the person who uploaded the file, and puts it back.
     *
     * @param  callable(): mixed  $work
     */
    private function inLanguageOf(InvoiceImport $import, callable $work): void
    {
        $locale = $import->creator?->locale;
        $previous = App::getLocale();

        App::setLocale(is_string($locale) && in_array($locale, SetLocale::SUPPORTED, true) ? $locale : config()->string('app.default_locale'));

        try {
            $work();
        } finally {
            App::setLocale($previous);
        }
    }
}
