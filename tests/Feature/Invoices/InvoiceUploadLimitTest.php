<?php

declare(strict_types=1);

use App\Households\Household;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use App\Invoices\Jobs\ExtractInvoiceJob;
use App\Models\User;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\InvoiceFixtures;

beforeEach(function (): void {
    Storage::fake('local');
    Queue::fake();
    Date::setTestNow('2026-12-17 12:00:00');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['locale' => 'sv']);
    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
});

/**
 * Uploads `$count` synthetic PDFs as JSON with a fresh token of the user.
 */
function uploadInvoices(User $user, int $count = 1, string $marker = 'x'): TestResponse
{
    $files = [];

    for ($n = 0; $n < $count; $n++) {
        $files[] = ['filename' => "Invoice {$n}.pdf", 'content_base64' => base64_encode(InvoiceFixtures::pdf($marker.$n.random_int(1, PHP_INT_MAX)))];
    }

    return test()->withHeaders(InvoiceFixtures::bearer($user, 'create'))->postJson('/api/v1/invoice-imports', ['files' => $files]);
}

/**
 * Imports the household already made, `$hoursAgo` hours before now.
 */
function importsMadeAgo(Household $household, int $count, int $hoursAgo): void
{
    for ($n = 0; $n < $count; $n++) {
        $import = InvoiceImport::factory()->for($household)->create(['status' => InvoiceImportStatus::Discarded]);
        $import->forceFill(['created_at' => Date::now()->subHours($hoursAgo)])->saveQuietly();
    }
}

function storedInvoiceFiles(): int
{
    return count(Storage::disk('local')->allFiles('invoices'));
}

it('limits the upload requests of a member per minute, across tokens, with a 429 that stores and queues nothing', function (): void {
    config(['invoices.uploads_per_minute' => 2]);

    uploadInvoices($this->sam)->assertAccepted();
    uploadInvoices($this->sam)->assertAccepted();

    uploadInvoices($this->sam)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After')
        ->assertExactJson(['message' => 'Too many invoice uploads. Wait a moment and try again.']);

    expect(InvoiceImport::query()->count())->toBe(2)
        ->and(storedInvoiceFiles())->toBe(2);
    Queue::assertPushed(ExtractInvoiceJob::class, 2);

    // The other member has a count of their own, and is answered in their language once it is used.
    uploadInvoices($this->alex)->assertAccepted();
    uploadInvoices($this->alex)->assertAccepted();
    uploadInvoices($this->alex)->assertTooManyRequests()
        ->assertExactJson(['message' => 'För många uppladdningar av fakturor. Vänta en stund och försök igen.']);
});

it('limits the upload tool of the mcp server with the same count', function (): void {
    config(['invoices.uploads_per_minute' => 1]);

    uploadInvoices($this->sam)->assertAccepted();

    resolve('auth')->forgetGuards();
    $response = $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create'))->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_invoice_imports_upload', 'arguments' => ['body' => ['files' => [
            ['filename' => 'Mcp.pdf', 'content_base64' => base64_encode(InvoiceFixtures::pdf('mcp'))],
        ]]]],
    ])->assertOk();

    expect($response->json('result.isError'))->toBeTrue()
        ->and(json_decode((string) $response->json('result.content.0.text'), true))->toMatchArray(['status' => 429])
        // The API's Retry-After is passed on, as seconds, and nothing else of the response.
        ->and(json_decode((string) $response->json('result.content.0.text'), true)['retry_after'] ?? null)->toBeInt()->toBeGreaterThan(0)->toBeLessThanOrEqual(60)
        ->and(array_keys(json_decode((string) $response->json('result.content.0.text'), true)))->toBe(['status', 'message', 'retry_after'])
        ->and(InvoiceImport::query()->count())->toBe(1)
        ->and(storedInvoiceFiles())->toBe(1);
    Queue::assertPushed(ExtractInvoiceJob::class, 1);
});

it('takes files up to the daily cap of the household and refuses the one beyond it', function (): void {
    config(['invoices.max_files_per_day' => 5]);
    importsMadeAgo($this->household, 3, 2);

    uploadInvoices($this->sam, 2)->assertAccepted();

    $refused = uploadInvoices($this->alex)
        ->assertTooManyRequests()
        ->assertExactJson(['message' => 'Hushållet kan läsa in högst 5 fakturor per 24 timmar. Försök igen senare.']);

    // The oldest import of the window was made 2 hours ago, so a file can be taken 22 hours from now.
    expect((int) $refused->headers->get('Retry-After'))->toBe(22 * 3600)
        ->and(InvoiceImport::query()->count())->toBe(5)
        ->and(storedInvoiceFiles())->toBe(2);
    Queue::assertPushed(ExtractInvoiceJob::class, 2);
});

it('refuses a whole upload that would go past the daily cap, storing and queueing none of its files', function (): void {
    config(['invoices.max_files_per_day' => 5]);
    importsMadeAgo($this->household, 4, 1);

    uploadInvoices($this->sam, 2)
        ->assertTooManyRequests()
        ->assertExactJson(['message' => 'The household can read at most 5 invoices in 24 hours. Try again later.']);

    expect(InvoiceImport::query()->count())->toBe(4)
        ->and(storedInvoiceFiles())->toBe(0);
    Queue::assertNothingPushed();
});

it('counts only the imports of the household made in the last 24 hours', function (): void {
    config(['invoices.max_files_per_day' => 2]);
    importsMadeAgo($this->household, 5, 25);
    importsMadeAgo($this->otherHousehold, 5, 1);

    uploadInvoices($this->sam, 2)->assertAccepted();
    uploadInvoices($this->sam)->assertTooManyRequests();
});
