<?php

declare(strict_types=1);

use App\Households\Household;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use App\Invoices\Jobs\ExtractInvoiceJob;
use App\Models\User;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Support\InvoiceFixtures;

beforeEach(function (): void {
    Storage::fake('local');
    Queue::fake();

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger', 'locale' => 'en']);
});

/**
 * The first message of a validation error key such as `files.0`: the key holds a dot, so it cannot be read by path.
 */
function uploadErrorOf(TestResponse $response, string $key): ?string
{
    $errors = $response->json('errors');

    return is_array($errors) && is_array($errors[$key] ?? null) ? (string) $errors[$key][0] : null;
}

/**
 * @return array{filename: string, content_base64: string}
 */
function uploadedJsonFile(string $name, string $content): array
{
    return ['filename' => $name, 'content_base64' => base64_encode($content)];
}

it('stores a pdf and queues the extraction', function (): void {
    $pdf = InvoiceFixtures::pdf('elbolaget');

    $response = $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create'))
        ->post('/api/v1/invoice-imports', ['files' => [UploadedFile::fake()->createWithContent('Elbolaget november.pdf', $pdf)]], ['Accept' => 'application/json'])
        ->assertStatus(202)
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.status', 'queued')
        ->assertJsonPath('data.0.original_name', 'Elbolaget november.pdf')
        ->assertJsonPath('data.0.size_bytes', strlen($pdf))
        ->assertJsonPath('data.0.extracted', null)
        ->assertJsonPath('data.0.duplicate_of', null);

    $import = InvoiceImport::query()->sole();

    expect($import->id)->toBe($response->json('data.0.id'))
        ->and($import->household_id)->toBe($this->household->id)
        ->and($import->status)->toBe(InvoiceImportStatus::Queued)
        ->and($import->sha256)->toBe(hash('sha256', $pdf))
        ->and($import->size_bytes)->toBe(strlen($pdf))
        ->and($import->created_by)->toBe($this->sam->id)
        ->and($import->path)->toMatch('#^invoices/'.$this->household->id.'/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.pdf$#D')
        ->and(Storage::disk('local')->get($import->path))->toBe($pdf);

    Queue::assertPushed(ExtractInvoiceJob::class, fn (ExtractInvoiceJob $job): bool => $job->importId === $import->id);
    Queue::assertPushedOn('default', ExtractInvoiceJob::class);
});

it('accepts a base64 file through json', function (): void {
    $pdf = InvoiceFixtures::pdf('json');

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create'))
        ->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile('Vatten.pdf', $pdf), uploadedJsonFile('Fiber.pdf', InvoiceFixtures::pdf('two'))]])
        ->assertStatus(202)
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.original_name', 'Vatten.pdf')
        ->assertJsonPath('data.1.original_name', 'Fiber.pdf');

    $first = InvoiceImport::query()->orderBy('id')->firstOrFail();

    expect(InvoiceImport::query()->count())->toBe(2)
        ->and(Storage::disk('local')->get($first->path))->toBe($pdf)
        ->and($first->sha256)->toBe(hash('sha256', $pdf));

    Queue::assertPushed(ExtractInvoiceJob::class, 2);
});

it('refuses a non pdf, an empty and an oversized file with 422 naming the file', function (): void {
    config(['invoices.max_file_kb' => 1]);
    $headers = InvoiceFixtures::bearer($this->sam, 'create');

    $refused = [
        ['notes.txt', 'just some text', 'is not a PDF'],
        ['disguised.pdf', "<html><script>alert(1)</script></html>\n", 'is not a PDF'],
        ['almost.pdf', '%PDF', 'is not a PDF'],
        ['empty.pdf', '', 'is empty'],
        ['big.pdf', InvoiceFixtures::pdf().str_repeat('x', 1100), 'is larger than 1 KB'],
    ];

    foreach ($refused as [$name, $content, $reason]) {
        $uploaded = $this->withHeaders($headers)
            ->post('/api/v1/invoice-imports', ['files' => [UploadedFile::fake()->createWithContent($name, $content)]], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        expect(uploadErrorOf($uploaded, 'files.0'))->toBe("\"{$name}\" {$reason}.", $name);

        $json = $this->withHeaders($headers)
            ->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile($name, $content)]])
            ->assertUnprocessable();

        expect(uploadErrorOf($json, 'files.0'))->toBe("\"{$name}\" {$reason}.", $name);
    }

    $bad = $this->withHeaders($headers)
        ->postJson('/api/v1/invoice-imports', ['files' => [['filename' => 'bad.pdf', 'content_base64' => 'not base64 !!']]])
        ->assertUnprocessable();

    expect(uploadErrorOf($bad, 'files.0'))->toBe('"bad.pdf" is not valid base64.');

    expect(InvoiceImport::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);

    Queue::assertNothingPushed();
});

it('checks the size of a base64 file before decoding it', function (): void {
    config(['invoices.max_file_kb' => 1]);

    // 4 MB of base64 text: far beyond the limit, and refused without being decoded.
    $response = $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create'))
        ->postJson('/api/v1/invoice-imports', ['files' => [['filename' => 'huge.pdf', 'content_base64' => str_repeat('QUFB', 1_000_000)]]])
        ->assertUnprocessable();

    expect(uploadErrorOf($response, 'files.0'))->toBe('"huge.pdf" is larger than 1 KB.')
        ->and(InvoiceImport::query()->count())->toBe(0);
});

it('stores nothing when one file of several is refused', function (): void {
    $response = $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create'))
        ->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile('good.pdf', InvoiceFixtures::pdf()), uploadedJsonFile('bad.txt', 'plain text')]])
        ->assertUnprocessable();

    expect(uploadErrorOf($response, 'files.1'))->toBe('"bad.txt" is not a PDF.')
        ->and(uploadErrorOf($response, 'files.0'))->toBeNull()
        ->and(InvoiceImport::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);

    Queue::assertNothingPushed();
});

it('refuses more than max_files and no files at all', function (): void {
    config(['invoices.max_files' => 2]);
    $headers = InvoiceFixtures::bearer($this->sam, 'create');

    $this->withHeaders($headers)
        ->postJson('/api/v1/invoice-imports', ['files' => [
            uploadedJsonFile('a.pdf', InvoiceFixtures::pdf('a')),
            uploadedJsonFile('b.pdf', InvoiceFixtures::pdf('b')),
            uploadedJsonFile('c.pdf', InvoiceFixtures::pdf('c')),
        ]])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['files']);

    $this->withHeaders($headers)->postJson('/api/v1/invoice-imports', ['files' => []])->assertUnprocessable()->assertJsonValidationErrors(['files']);
    $this->withHeaders($headers)->postJson('/api/v1/invoice-imports', [])->assertUnprocessable()->assertJsonValidationErrors(['files']);

    expect(InvoiceImport::query()->count())->toBe(0);
});

it('refuses a malformed files field instead of failing', function (): void {
    $headers = InvoiceFixtures::bearer($this->sam, 'create');

    $bodies = [
        ['files' => 'a.pdf'],
        ['files' => ['a.pdf']],
        ['files' => [['filename' => 'a.pdf']]],
        ['files' => [['content_base64' => base64_encode(InvoiceFixtures::pdf())]]],
        ['files' => [['filename' => ['x'], 'content_base64' => base64_encode(InvoiceFixtures::pdf())]]],
        ['files' => [['filename' => 'a.pdf', 'content_base64' => 123]]],
        ['files' => [['filename' => str_repeat('a', 256).'.pdf', 'content_base64' => base64_encode(InvoiceFixtures::pdf())]]],
        ['files' => [['filename' => 'a.pdf', 'content_base64' => base64_encode(InvoiceFixtures::pdf()), 'extra' => 1]]],
        ['files' => ['k' => uploadedJsonFile('a.pdf', InvoiceFixtures::pdf())]],
        ['files' => [null]],
    ];

    foreach ($bodies as $index => $body) {
        $this->withHeaders($headers)->postJson('/api/v1/invoice-imports', $body)->assertUnprocessable();
        expect(InvoiceImport::query()->count())->toBe(0, 'body '.$index);
    }
});

it('flags a byte identical upload as a duplicate', function (): void {
    $headers = InvoiceFixtures::bearer($this->sam, 'create', 'read');
    $pdf = InvoiceFixtures::pdf('same');

    $first = $this->withHeaders($headers)->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile('one.pdf', $pdf)]])->assertStatus(202);
    $second = $this->withHeaders($headers)->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile('copy of one.pdf', $pdf)]])->assertStatus(202);
    $other = $this->withHeaders($headers)->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile('two.pdf', InvoiceFixtures::pdf('different'))]])->assertStatus(202);

    $firstId = $first->json('data.0.id');

    // The second is a duplicate of the earlier one and is kept, not dropped; the earlier one is not a duplicate of anything.
    expect($first->json('data.0.duplicate_of'))->toBeNull()
        ->and($second->json('data.0.duplicate_of'))->toBe($firstId)
        ->and($other->json('data.0.duplicate_of'))->toBeNull()
        ->and(InvoiceImport::query()->count())->toBe(3)
        ->and(InvoiceImport::query()->whereKey($firstId)->sole()->path)->not->toBe(InvoiceImport::query()->whereKey($second->json('data.0.id'))->sole()->path);

    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports/'.$firstId)->assertOk()->assertJsonPath('data.duplicate_of', null);
    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports/'.$second->json('data.0.id'))->assertOk()->assertJsonPath('data.duplicate_of', $firstId);
});

it('does not count a discarded or foreign import as the original', function (): void {
    $pdf = InvoiceFixtures::pdf('shared');
    $discarded = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Discarded], $pdf);
    InvoiceFixtures::import($this->otherHousehold, [], $pdf);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create'))
        ->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile('again.pdf', $pdf)]])
        ->assertStatus(202)
        ->assertJsonPath('data.0.duplicate_of', null);

    expect($discarded->fresh()?->status)->toBe(InvoiceImportStatus::Discarded);
});

it('keeps the file on the private disk only', function (): void {
    Storage::fake('public');

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create'))
        ->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile('secret.pdf', InvoiceFixtures::pdf('private'))]])
        ->assertStatus(202);

    $import = InvoiceImport::query()->sole();

    Storage::disk('local')->assertExists($import->path);

    expect(Storage::disk('public')->allFiles())->toBe([])
        ->and($import->toArray())->not->toHaveKey('path')
        ->and(config('filesystems.disks.local.visibility'))->not->toBe('public')
        ->and(config('filesystems.disks.local.root'))->toBe(storage_path('app/private'));

    // The local disk has no `/storage` route at all (`serve` is off): the file is served only by the import's own route.
    $this->get('/storage/'.$import->path)->assertNotFound();
    $this->getJson('/storage/'.$import->path)->assertNotFound();
});

it('never uses the name of the client in the path', function (): void {
    $headers = InvoiceFixtures::bearer($this->sam, 'create');

    $this->withHeaders($headers)->postJson('/api/v1/invoice-imports', ['files' => [
        uploadedJsonFile('../../etc/passwd.pdf', InvoiceFixtures::pdf('1')),
        uploadedJsonFile('C:\\temp\\räkning\\"quoted"'."\r\n".'name.pdf', InvoiceFixtures::pdf('2')),
        uploadedJsonFile("\u{202E}rtl\u{200B}.pdf", InvoiceFixtures::pdf('3')),
        uploadedJsonFile('Åke Ö ✓ 😀.pdf', InvoiceFixtures::pdf('4')),
        uploadedJsonFile(str_repeat('é', 255), InvoiceFixtures::pdf('5')),
        uploadedJsonFile('///', InvoiceFixtures::pdf('6')),
    ]])->assertStatus(202);

    $imports = InvoiceImport::query()->orderBy('id')->get();

    expect($imports->pluck('original_name')->all())->toBe([
        'passwd.pdf',
        '"quoted"name.pdf',
        'rtl.pdf',
        'Åke Ö ✓ 😀.pdf',
        str_repeat('é', 255),
        'invoice.pdf',
    ]);

    foreach ($imports as $import) {
        expect($import->path)->toMatch('#^invoices/'.$this->household->id.'/[0-9a-f-]{36}\.pdf$#D');
    }
});

it('names the file of a refused upload safely', function (): void {
    $response = $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create'))
        ->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile("notes\n\u{202E}.txt", 'plain text')]])
        ->assertUnprocessable();

    expect(uploadErrorOf($response, 'files.0'))->toBe('"notes.txt" is not a PDF.');
});

it('survives a queue that is down: the import is kept and marked failed', function (): void {
    $this->mock(Dispatcher::class)->shouldReceive('dispatch')->andThrow(new RuntimeException('redis down, password sk-secret'));

    $response = $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create'))
        ->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile('a.pdf', InvoiceFixtures::pdf('down'))]])
        ->assertStatus(202)
        ->assertJsonPath('data.0.status', 'failed');

    $import = InvoiceImport::query()->sole();

    expect($import->status)->toBe(InvoiceImportStatus::Failed)
        ->and($import->error)->toBe('The invoice was stored but could not be queued for reading. Discard it and upload it again.')
        ->and($import->error)->not->toContain('sk-secret')
        ->and($response->json('data.0.error'))->toBe($import->error);

    // The file stays, so that the person can see the import and discard it.
    Storage::disk('local')->assertExists($import->path);
});

it('reads no file of a request that has too many, so no payload is decoded for it', function (): void {
    config(['invoices.max_files' => 2]);

    $response = $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create'))
        ->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile('a.txt', 'x'), uploadedJsonFile('b.txt', 'y'), uploadedJsonFile('c.txt', 'z')]])
        ->assertUnprocessable();

    // Not one file is judged (a text file would be "not a PDF"); the list is refused as a whole. With the count capped and each
    // base64 string measured before it is decoded, the whole request is bounded by max_files x max_file_kb.
    expect(array_keys($response->json('errors')))->toBe(['files']);
});

it('takes as many files at the size limit as max_files allows', function (): void {
    config(['invoices.max_files' => 2, 'invoices.max_file_kb' => 1]);
    $filler = fn (string $marker): string => str_pad(InvoiceFixtures::pdf($marker), 1024, 'x');

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'create'))
        ->postJson('/api/v1/invoice-imports', ['files' => [uploadedJsonFile('a.pdf', $filler('a')), uploadedJsonFile('b.pdf', $filler('b'))]])
        ->assertStatus(202)
        ->assertJsonCount(2, 'data');
});
