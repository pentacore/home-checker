<?php

declare(strict_types=1);

use App\Invoices\Exceptions\ExtractionFailed;
use App\Invoices\InvoiceAgent;
use App\Invoices\InvoiceExtractor;
use App\Invoices\LaravelAiInvoiceExtractor;
use App\Money\Money;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Laravel\Ai\Files\Document;
use Laravel\Ai\Prompts\AgentPrompt;
use Tests\Support\FakeInvoiceExtractor;

/**
 * A synthetic PDF: the extractor only hands the bytes on, so a header is all it needs.
 */
function syntheticPdf(): string
{
    $path = tempnam(sys_get_temp_dir(), 'invoice');
    file_put_contents($path, "%PDF-1.4\n%synthetic\n");

    return $path;
}

beforeEach(function (): void {
    config([
        'invoices.provider' => 'anthropic',
        'invoices.model' => 'a-test-model',
        'ai.providers.anthropic.key' => 'sk-test-key',
    ]);
});

it('maps a provider answer through the normaliser', function (): void {
    InvoiceAgent::fake([[
        'supplier' => ' Vattenbolaget AB ',
        'document_type' => 'invoice',
        'invoice_number' => 'V-77',
        'period_start' => '2026-10-01',
        'period_end' => '2026-10-31',
        'issue_date' => '2026-11-05',
        'due_date' => '2026-11-30',
        'currency' => 'sek',
        'total' => '1 234,50',
        'vat' => null,
        'kwh' => null,
        'price_per_kwh' => null,
        'price_per_kwh_unit' => null,
        'grid_fee' => null,
        'quantity' => '14,2',
        'unit' => 'm3',
    ]]);
    $path = syntheticPdf();

    $invoice = resolve(InvoiceExtractor::class)->extract($path, 'Anna Svensson vatten 2026.pdf');

    expect($invoice->supplier)->toBe('Vattenbolaget AB')
        ->and($invoice->total?->equals(Money::of(123450, 'SEK')))->toBeTrue()
        ->and($invoice->quantity)->toBe('14.2')
        ->and($invoice->unit)->toBe('m3')
        ->and($invoice->flags)->toBe([])
        ->and($invoice->raw)->toContain('V-77');

    InvoiceAgent::assertPrompted(function (AgentPrompt $prompt) use ($path): bool {
        $document = $prompt->attachments->first();

        return $prompt->provider->name() === 'anthropic'
            && $prompt->model === 'a-test-model'
            && $prompt->attachments->count() === 1
            && $document instanceof Document
            && $document->content() === file_get_contents($path)
            && $document->mimeType() === 'application/pdf'
            && $document->name() === 'invoice.pdf'
            && str_contains($prompt->agent->instructions(), 'Never invent');
    });

    File::delete($path);
});

it('keeps what the provider got wrong as a flag instead of failing', function (): void {
    InvoiceAgent::fake([['supplier' => 'X', 'document_type' => 'invoice', 'currency' => 'SEK', 'total' => null]]);
    $path = syntheticPdf();

    $invoice = resolve(InvoiceExtractor::class)->extract($path, 'x.pdf');

    expect($invoice->total)->toBeNull()->and($invoice->flags)->toBe(['total_missing']);

    File::delete($path);
});

it('fails with a clear message when no provider is configured', function (): void {
    config(['invoices.provider' => '', 'invoices.model' => null]);
    InvoiceAgent::fake()->preventStrayPrompts();
    $path = syntheticPdf();

    expect(fn () => resolve(InvoiceExtractor::class)->extract($path, 'x.pdf'))
        ->toThrow(ExtractionFailed::class, 'No AI provider is configured for reading invoices.');

    InvoiceAgent::assertNeverPrompted();

    File::delete($path);
});

it('sends nothing when the provider has no api key or does not exist', function (string $provider, array $config): void {
    config(['invoices.provider' => $provider, ...$config]);
    InvoiceAgent::fake()->preventStrayPrompts();
    $path = syntheticPdf();

    expect(fn () => resolve(InvoiceExtractor::class)->extract($path, 'x.pdf'))
        ->toThrow(ExtractionFailed::class, 'No AI provider is configured for reading invoices.');

    InvoiceAgent::assertNeverPrompted();

    File::delete($path);
})->with([
    'key unset' => ['anthropic', ['ai.providers.anthropic.key' => null]],
    'key empty' => ['anthropic', ['ai.providers.anthropic.key' => '']],
    'no such provider' => ['nonesuch', []],
]);

it('lets a provider that needs no api key read invoices', function (string $provider, array $config): void {
    config(['invoices.provider' => $provider, ...$config]);
    InvoiceAgent::fake([['supplier' => 'X', 'document_type' => 'invoice', 'currency' => 'SEK', 'total' => '10']]);
    $path = syntheticPdf();

    expect(resolve(InvoiceExtractor::class)->extract($path, 'x.pdf')->supplier)->toBe('X');

    File::delete($path);
})->with([
    'ollama (local)' => ['ollama', ['ai.providers.ollama.key' => '']],
    'bedrock (aws credentials)' => ['bedrock', ['ai.providers.bedrock.key' => null]],
]);

it('tells the model what an invoice number is not, what to read as the total and which unit the price is in', function (): void {
    $agent = new InvoiceAgent;
    $instructions = $agent->instructions();
    $schema = $agent->schema(new JsonSchemaTypeFactory);
    $unit = $schema['price_per_kwh_unit']->toArray();

    expect($instructions)
        ->toContain('fakturanummer')
        ->toContain('OCR')
        ->toContain('betalningsreferens')
        ->toContain('Att betala')
        ->toContain('öresavrundning')
        ->toContain('förfallodatum')
        ->toContain('kreditfaktura')
        ->toContain('nätavgift')
        ->toContain('Never invent')
        ->and(array_keys($schema))->toContain('price_per_kwh', 'price_per_kwh_unit')
        ->and(array_keys($schema))->not->toContain('price_per_kwh_ore')
        ->and($unit['enum'])->toBe(['ore', 'kr', null])
        ->and($unit['type'])->toBe(['string', 'null']);
});

it('fails with a clear message when the file cannot be read', function (): void {
    InvoiceAgent::fake()->preventStrayPrompts();

    expect(fn () => resolve(InvoiceExtractor::class)->extract('/nonexistent/invoice.pdf', 'x.pdf'))
        ->toThrow(ExtractionFailed::class, 'The invoice file could not be read.');
});

it('turns a provider error into ExtractionFailed and logs no message', function (): void {
    Log::spy();
    InvoiceAgent::fake(fn (): never => throw new RuntimeException('401 invalid x-api-key sk-secret at https://api.example.test/v1?key=sk-secret'));
    $path = syntheticPdf();

    try {
        resolve(InvoiceExtractor::class)->extract($path, 'x.pdf');
        $this->fail('Expected an ExtractionFailed.');
    } catch (ExtractionFailed $extractionFailed) {
        expect($extractionFailed->getMessage())->toBe('The AI provider could not read the invoice.')
            ->and($extractionFailed->getMessage())->not->toContain('sk-secret')
            ->and($extractionFailed->getPrevious())->toBeInstanceOf(RuntimeException::class);
    }

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['exception' => RuntimeException::class, 'status' => null]
        && ! str_contains($message.json_encode($context), 'sk-secret'));

    File::delete($path);
});

it('logs the http status of a failed request, still without the message', function (): void {
    Log::spy();
    $failure = new RequestException(new Response(new Psr7Response(429, [], 'key sk-secret')));
    InvoiceAgent::fake(fn (): never => throw new RuntimeException('provider failed', previous: $failure));
    $path = syntheticPdf();

    expect(fn () => resolve(InvoiceExtractor::class)->extract($path, 'x.pdf'))->toThrow(ExtractionFailed::class);

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === ['exception' => RuntimeException::class, 'status' => 429]);

    File::delete($path);
});

it('is bound to the laravel ai extractor and a test can swap it', function (): void {
    expect(resolve(InvoiceExtractor::class))->toBeInstanceOf(LaravelAiInvoiceExtractor::class);

    $fake = FakeInvoiceExtractor::bind();

    expect(resolve(InvoiceExtractor::class))->toBe($fake)
        ->and($fake->extract('/some/where.pdf', 'where.pdf')->supplier)->toBe('Elbolaget Exempel AB')
        ->and($fake->calls)->toBe([['path' => '/some/where.pdf', 'name' => 'where.pdf']]);
});
