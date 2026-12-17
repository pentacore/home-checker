<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Households\Household;
use App\Invoices\ExtractedInvoice;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<InvoiceImport>
 */
class InvoiceImportFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * A queued import of a small PDF that is not on any disk: the row alone. Give it a file with `withPdf()`, and its
     * household with `for($household)`.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $content = "%PDF-1.4\n%synthetic ".fake()->unique()->numberBetween(1, 1_000_000_000)."\n";

        return [
            'household_id' => Household::factory(),
            'status' => InvoiceImportStatus::Queued,
            'original_name' => 'Invoice '.fake()->unique()->numberBetween(1, 1_000_000).'.pdf',
            'path' => fn (array $attributes): string => 'invoices/'.$attributes['household_id'].'/'.Str::uuid().'.pdf',
            'sha256' => hash('sha256', $content),
            'size_bytes' => strlen($content),
            'extracted' => null,
            'error' => null,
            'created_by' => null,
            'confirmed_by' => null,
            'confirmed_at' => null,
            'cost_month_line_id' => null,
        ];
    }

    /**
     * With this PDF on the private disk, and its size and hash on the row.
     */
    public function withPdf(string $content): static
    {
        return $this->state(['sha256' => hash('sha256', $content), 'size_bytes' => strlen($content)])
            ->afterCreating(fn (InvoiceImport $import) => InvoiceImport::disk()->put($import->path, $content));
    }

    /**
     * Read by the AI: extracted fields and the matching status.
     */
    public function extracted(ExtractedInvoice $invoice): static
    {
        return $this->state(fn (): array => [
            'status' => InvoiceImportStatus::Extracted,
            'extracted' => $invoice->toArray(),
        ]);
    }

    /**
     * That the AI could not read.
     */
    public function failed(string $error = 'The AI provider could not read the invoice.'): static
    {
        return $this->state(['status' => InvoiceImportStatus::Failed, 'error' => $error]);
    }
}
