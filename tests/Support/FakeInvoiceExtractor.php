<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Invoices\Exceptions\ExtractionFailed;
use App\Invoices\ExtractedInvoice;
use App\Invoices\InvoiceExtractor;
use App\Invoices\InvoiceNormaliser;
use Closure;

/**
 * An invoice extractor that never reaches a provider: it answers what it was given, or throws what it was given, and
 * remembers the files it was asked to read. Bind it with `FakeInvoiceExtractor::bind()`.
 */
final class FakeInvoiceExtractor implements InvoiceExtractor
{
    /** @var list<array{path: string, name: string}> */
    public array $calls = [];

    /**
     * @param  ExtractedInvoice|ExtractionFailed|Closure(string, string): ExtractedInvoice|null  $answer
     */
    public function __construct(private readonly ExtractedInvoice|ExtractionFailed|Closure|null $answer = null) {}

    /**
     * Bind a fake that answers every call with the given answer (by default an ordinary invoice), and return it.
     *
     * @param  ExtractedInvoice|ExtractionFailed|Closure(string, string): ExtractedInvoice|null  $answer
     */
    public static function bind(ExtractedInvoice|ExtractionFailed|Closure|null $answer = null): self
    {
        $fake = new self($answer);

        app()->instance(InvoiceExtractor::class, $fake);

        return $fake;
    }

    /**
     * An ordinary electricity invoice, as the normaliser makes it from a provider's answer.
     *
     * @param  array<string, mixed>  $overrides  provider fields (`total` in kronor, `currency`, ...)
     */
    public static function invoice(array $overrides = []): ExtractedInvoice
    {
        return InvoiceNormaliser::fromProvider(array_merge([
            'supplier' => 'Elbolaget Exempel AB',
            'document_type' => 'invoice',
            'invoice_number' => 'F-1001',
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'issue_date' => '2026-12-03',
            'due_date' => '2026-12-28',
            'currency' => 'SEK',
            'total' => '1234,50',
            'vat' => '246,90',
            'kwh' => '812,5',
            'price_per_kwh' => '98,5',
            'price_per_kwh_unit' => 'ore',
            'grid_fee' => '310,00',
            'quantity' => null,
            'unit' => null,
        ], $overrides));
    }

    public function extract(string $absolutePath, string $originalName): ExtractedInvoice
    {
        $this->calls[] = ['path' => $absolutePath, 'name' => $originalName];

        if ($this->answer instanceof ExtractionFailed) {
            throw $this->answer;
        }

        if ($this->answer instanceof Closure) {
            return ($this->answer)($absolutePath, $originalName);
        }

        return $this->answer ?? self::invoice();
    }
}
