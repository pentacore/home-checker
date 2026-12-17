<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Households\Household;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use App\Invoices\Jobs\ExtractInvoiceJob;
use App\Mcp\ToolManifest;
use App\Mcp\ToolMap;
use App\Models\User;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeInvoiceExtractor;
use Tests\Support\InvoiceFixtures;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    Storage::fake('local');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'en']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger', 'locale' => 'en']);
});

it('lists and shows imports of the household only', function (): void {
    $first = InvoiceFixtures::import($this->household, ['original_name' => 'first.pdf']);
    $second = InvoiceFixtures::import($this->household, ['original_name' => 'second.pdf', 'status' => InvoiceImportStatus::Failed, 'error' => 'No AI provider is configured for reading invoices.']);
    $foreign = InvoiceFixtures::import($this->otherHousehold, ['original_name' => 'foreign.pdf']);
    $headers = InvoiceFixtures::bearer($this->sam, 'read');

    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $second->id)
        ->assertJsonPath('data.0.error', 'No AI provider is configured for reading invoices.')
        ->assertJsonPath('data.1.id', $first->id);

    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports/'.$first->id)->assertOk()->assertJsonPath('data.original_name', 'first.pdf');
    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports/'.$foreign->id)->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    $this->withHeaders(InvoiceFixtures::bearer($this->stranger, 'read'))->getJson('/api/v1/invoice-imports/'.$first->id)->assertNotFound();
    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports/file')->assertNotFound();
    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports/0')->assertNotFound();
    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports/99999999999999999999')->assertNotFound();
});

it('shows an import with its extracted fields as money', function (): void {
    $import = InvoiceFixtures::import($this->household, [
        'original_name' => 'el.pdf',
        'status' => InvoiceImportStatus::Extracted,
        'extracted' => FakeInvoiceExtractor::invoice(['total' => '1 234,50 ', 'kwh' => '1.234,5'])->toArray(),
    ]);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))
        ->getJson('/api/v1/invoice-imports/'.$import->id)
        ->assertOk()
        ->assertExactJson(['data' => [
            'id' => $import->id,
            'status' => 'extracted',
            'original_name' => 'el.pdf',
            'size_bytes' => $import->size_bytes,
            'error' => null,
            'extracted' => [
                'supplier' => 'Elbolaget Exempel AB',
                'document_type' => 'invoice',
                'invoice_number' => 'F-1001',
                'period_start' => '2026-11-01',
                'period_end' => '2026-11-30',
                'issue_date' => '2026-12-03',
                'due_date' => '2026-12-28',
                'total' => ['minor' => 123450, 'currency' => 'SEK'],
                'vat' => ['minor' => 24690, 'currency' => 'SEK'],
                'kwh' => '1234.5',
                'price_per_kwh_ore' => '98.5',
                'grid_fee' => ['minor' => 31000, 'currency' => 'SEK'],
                'quantity' => null,
                'unit' => null,
            ],
            'flags' => [],
            'duplicate_of' => null,
            'created_at' => now()->toIso8601String(),
            'confirmed_at' => null,
            'cost_month_line_id' => null,
            'review' => [
                'suggested_item_id' => null,
                'month' => '2026-11',
                'duplicate_of_import' => null,
                'duplicate_line' => null,
                'previous_amount' => null,
                'deviation_percent' => null,
                'month_status' => 'planned',
            ],
        ]]);
});

it('shows the flags of an import whose fields could not be trusted', function (): void {
    $import = InvoiceFixtures::import($this->household, [
        'status' => InvoiceImportStatus::Extracted,
        'extracted' => FakeInvoiceExtractor::invoice(['total' => null, 'currency' => 'XYZ'])->toArray(),
    ]);

    $response = $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))->getJson('/api/v1/invoice-imports/'.$import->id)->assertOk();

    expect($response->json('data.flags'))->toContain('currency_unknown')
        ->and($response->json('data.extracted.total'))->toBeNull()
        ->and($response->json('data'))->not->toHaveKey('raw');
});

it('survives a stored extraction of an odd shape', function (): void {
    $import = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Extracted, 'extracted' => ['total' => 'x', 'period_start' => '2026-02-31', 'flags' => 'nope']]);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))
        ->getJson('/api/v1/invoice-imports/'.$import->id)
        ->assertOk()
        ->assertJsonPath('data.extracted.total', null)
        ->assertJsonPath('data.extracted.period_start', null)
        ->assertJsonPath('data.flags', []);
});

it('filters the list by status and leaves discarded imports out of the default list', function (): void {
    $queued = InvoiceFixtures::import($this->household);
    $extracted = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Extracted]);
    $discarded = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Discarded]);
    $headers = InvoiceFixtures::bearer($this->sam, 'read');

    $ids = fn (string $query): array => array_column($this->withHeaders($headers)->getJson('/api/v1/invoice-imports'.$query)->assertOk()->json('data'), 'id');

    expect($ids(''))->toBe([$extracted->id, $queued->id])
        ->and($ids('?status=extracted'))->toBe([$extracted->id])
        ->and($ids('?status=queued'))->toBe([$queued->id])
        ->and($ids('?status=discarded'))->toBe([$discarded->id])
        ->and($ids('?status=confirmed'))->toBe([]);

    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports?status=bogus')->assertUnprocessable()->assertJsonValidationErrors(['status']);
    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports?status[]=queued')->assertUnprocessable();
});

it('pages the list by cursor, newest first', function (): void {
    InvoiceImport::factory()->for($this->household)->count(55)->create();
    $headers = InvoiceFixtures::bearer($this->sam, 'read');

    $page = $this->withHeaders($headers)->getJson('/api/v1/invoice-imports')->assertOk()->assertJsonCount(50, 'data');
    $cursor = $page->json('meta.next_cursor');
    $next = $this->withHeaders($headers)->getJson('/api/v1/invoice-imports?cursor='.urlencode((string) $cursor))->assertOk()->assertJsonCount(5, 'data');

    $ids = [...array_column($page->json('data'), 'id'), ...array_column($next->json('data'), 'id')];

    expect($cursor)->toBeString()
        ->and($next->json('meta.next_cursor'))->toBeNull()
        ->and(array_unique($ids))->toHaveCount(55)
        ->and($ids)->toBe(collect($ids)->sortDesc()->values()->all());
});

it('refuses a crafted cursor and other odd list input', function (): void {
    $headers = InvoiceFixtures::bearer($this->sam, 'read');
    $crafted = [
        'not a cursor',
        base64_encode('{"created_at":"0000-00-00 00:00:00","id":1,"_pointsToNextItems":true}'),
        base64_encode('{"id":"x","created_at":"2026-01-01 00:00:00","_pointsToNextItems":true}'),
        base64_encode('{"id":9223372036854775808,"created_at":"2026-01-01 00:00:00","_pointsToNextItems":true}'),
        base64_encode('[]'),
        str_repeat('A', 3000),
    ];

    foreach ($crafted as $cursor) {
        $this->withHeaders($headers)->getJson('/api/v1/invoice-imports?cursor='.urlencode($cursor))->assertUnprocessable()->assertJsonValidationErrors(['cursor']);
    }

    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports?status=queued%00x')->assertUnprocessable();
    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports?cursor[]=1')->assertUnprocessable();
});

it('clears what the AI read and the name when an import is discarded', function (): void {
    $import = InvoiceFixtures::import($this->household, [
        'status' => InvoiceImportStatus::Extracted,
        'original_name' => 'Anna Svensson el.pdf',
        'extracted' => FakeInvoiceExtractor::invoice()->toArray(),
        'error' => 'Something the AI said.',
    ]);
    $headers = InvoiceFixtures::bearer($this->sam, 'read', 'delete');

    $this->withHeaders($headers)->deleteJson('/api/v1/invoice-imports/'.$import->id)
        ->assertOk()
        ->assertJsonPath('data.status', 'discarded')
        ->assertJsonPath('data.extracted', null)
        ->assertJsonPath('data.error', null)
        ->assertJsonPath('data.flags', [])
        ->assertJsonPath('data.original_name', 'invoice.pdf');

    $row = $import->fresh();
    $list = $this->withHeaders($headers)->getJson('/api/v1/invoice-imports?status=discarded')->assertOk();

    // The row stays for the audit trail, without anything personal that was on it.
    expect($row?->extracted)->toBeNull()
        ->and($row?->error)->toBeNull()
        ->and($row?->original_name)->toBe('invoice.pdf')
        ->and($row?->sha256)->toBe($import->sha256)
        ->and($list->json('data.0.extracted'))->toBeNull()
        ->and($list->json('data.0.original_name'))->toBe('invoice.pdf')
        ->and($list->getContent())->not->toContain('Anna Svensson')->not->toContain('Elbolaget');
});

it('discards an import and deletes its file', function (): void {
    $import = InvoiceFixtures::import($this->household);
    $path = $import->path;

    Storage::disk('local')->assertExists($path);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/invoice-imports/'.$import->id)
        ->assertOk()
        ->assertJsonPath('data.status', 'discarded');

    Storage::disk('local')->assertMissing($path);

    // The row stays, as history; discarding again changes nothing.
    expect($import->fresh()?->status)->toBe(InvoiceImportStatus::Discarded)
        ->and(InvoiceImport::query()->count())->toBe(1);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'delete'))->deleteJson('/api/v1/invoice-imports/'.$import->id)->assertOk()->assertJsonPath('data.status', 'discarded');
    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))->get('/api/v1/invoice-imports/'.$import->id.'/file')->assertNotFound();
});

it('discards a failed or extracted import and not one of another household', function (): void {
    $failed = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Failed, 'error' => 'x']);
    $extracted = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Extracted]);
    $foreign = InvoiceFixtures::import($this->otherHousehold);
    $headers = InvoiceFixtures::bearer($this->sam, 'delete');

    $this->withHeaders($headers)->deleteJson('/api/v1/invoice-imports/'.$failed->id)->assertOk();
    $this->withHeaders($headers)->deleteJson('/api/v1/invoice-imports/'.$extracted->id)->assertOk();
    $this->withHeaders($headers)->deleteJson('/api/v1/invoice-imports/'.$foreign->id)->assertNotFound();

    expect($foreign->fresh()?->status)->toBe(InvoiceImportStatus::Queued);
    Storage::disk('local')->assertExists($foreign->path);
});

it('refuses to discard a confirmed import', function (): void {
    $import = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Confirmed, 'confirmed_by' => $this->sam->id, 'confirmed_at' => now()]);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'delete'))
        ->deleteJson('/api/v1/invoice-imports/'.$import->id)
        ->assertConflict()
        ->assertJsonStructure(['message']);

    expect($import->fresh()?->status)->toBe(InvoiceImportStatus::Confirmed);
    Storage::disk('local')->assertExists($import->path);
});

it('does not let a late extraction replace a discard', function (): void {
    $import = InvoiceFixtures::import($this->household);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'delete'))->deleteJson('/api/v1/invoice-imports/'.$import->id)->assertOk();

    FakeInvoiceExtractor::bind();
    dispatch_sync(new ExtractInvoiceJob($import->id));

    expect($import->fresh()?->status)->toBe(InvoiceImportStatus::Discarded)
        ->and($import->fresh()?->extracted)->toBeNull();
});

it('refuses to return a large pdf as json and still streams it', function (): void {
    $pdf = "%PDF-1.4\n".str_repeat('x', 1024 * 1024);
    $import = InvoiceFixtures::import($this->household, [], $pdf);
    $headers = InvoiceFixtures::bearer($this->sam, 'read');

    $streamed = $this->withHeaders($headers)->get('/api/v1/invoice-imports/'.$import->id.'/file')->assertOk()->streamedContent();
    $refused = $this->withHeaders([...$headers, 'Accept' => 'application/json'])->get('/api/v1/invoice-imports/'.$import->id.'/file')
        ->assertStatus(413)
        ->assertJsonStructure(['message']);

    expect($refused->json('message'))->toContain('1 MiB')
        ->and($streamed)->toBe($pdf);

    $tool = $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => 'homechecker_invoice_imports_file', 'arguments' => ['import' => $import->id]],
    ], InvoiceFixtures::bearer($this->sam, 'read'))->assertOk();

    expect($tool->json('result.isError'))->toBeTrue()
        ->and(json_decode((string) $tool->json('result.content.0.text'), true)['status'])->toBe(413)
        ->and((string) $tool->json('result.content.0.text'))->not->toContain('JVBER');
});

it('words the refusal of a large pdf in the callers language', function (): void {
    $this->sam->forceFill(['locale' => 'sv'])->save();
    $import = InvoiceFixtures::import($this->household, [], "%PDF-1.4\n".str_repeat('x', 1024 * 1024));

    $refused = $this->withHeaders([...InvoiceFixtures::bearer($this->sam, 'read'), 'Accept' => 'application/json'])
        ->get('/api/v1/invoice-imports/'.$import->id.'/file')
        ->assertStatus(413);

    expect($refused->json('message'))->toContain('större än 1 MiB');
});

it('streams the pdf and returns json with base64 on request', function (): void {
    $pdf = InvoiceFixtures::pdf('stream');
    $import = InvoiceFixtures::import($this->household, ['original_name' => 'Räkning mars.pdf'], $pdf);
    $headers = InvoiceFixtures::bearer($this->sam, 'read');

    $streamed = $this->withHeaders($headers)->get('/api/v1/invoice-imports/'.$import->id.'/file')->assertOk();

    expect($streamed->streamedContent())->toBe($pdf)
        ->and($streamed->headers->get('Content-Type'))->toBe('application/pdf')
        ->and($streamed->headers->get('X-Content-Type-Options'))->toBe('nosniff')
        ->and($streamed->headers->get('Content-Disposition'))->toStartWith('inline;')
        ->and($streamed->headers->get('Content-Disposition'))->toContain("filename*=utf-8''R%C3%A4kning%20mars.pdf")
        ->and($streamed->headers->get('Cache-Control'))->toContain('private')
        ->and($streamed->headers->get('Content-Security-Policy'))->toBe("frame-ancestors 'self'");

    $json = $this->withHeaders([...$headers, 'Accept' => 'application/json'])->get('/api/v1/invoice-imports/'.$import->id.'/file')->assertOk();

    expect($json->json())->toBe(['filename' => 'Räkning mars.pdf', 'content_base64' => base64_encode($pdf)])
        ->and($json->headers->get('X-Content-Type-Options'))->toBe('nosniff');
});

it('builds the content disposition safely from a hostile name', function (): void {
    $import = InvoiceFixtures::import($this->household);
    // Written straight to the row: whatever the upload let through, the header must still be a single safe line.
    InvoiceImport::query()->whereKey($import->id)->toBase()->update(['original_name' => "evil\"; filename=\"x.exe\r\nSet-Cookie: a=b\0\u{202E}/..\\"]);

    $response = $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'read'))->get('/api/v1/invoice-imports/'.$import->id.'/file')->assertOk();
    $disposition = (string) $response->headers->get('Content-Disposition');

    expect($disposition)->toStartWith('inline;')
        ->and($disposition)->not->toContain("\r")
        ->and($disposition)->not->toContain("\n")
        ->and($disposition)->not->toContain("\0")
        ->and($disposition)->not->toContain('Set-Cookie: a=b"')
        ->and($response->headers->get('Set-Cookie'))->toBeNull()
        ->and($response->headers->get('Content-Type'))->toBe('application/pdf');
});

it('answers 404 for the file of a foreign import or of a missing file', function (): void {
    $foreign = InvoiceFixtures::import($this->otherHousehold);
    $mine = InvoiceFixtures::import($this->household);
    Storage::disk('local')->delete($mine->path);
    $headers = InvoiceFixtures::bearer($this->sam, 'read');

    $this->withHeaders($headers)->get('/api/v1/invoice-imports/'.$foreign->id.'/file')->assertNotFound();
    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports/'.$foreign->id.'/file')->assertNotFound();
    $this->withHeaders($headers)->getJson('/api/v1/invoice-imports/'.$mine->id.'/file')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
});

it('requires the matching ability', function (): void {
    $import = InvoiceFixtures::import($this->household);
    $pdf = ['files' => [['filename' => 'a.pdf', 'content_base64' => base64_encode(InvoiceFixtures::pdf())]]];

    $routes = [
        ['getJson', '/api/v1/invoice-imports', [], 'read'],
        ['getJson', '/api/v1/invoice-imports/'.$import->id, [], 'read'],
        ['getJson', '/api/v1/invoice-imports/'.$import->id.'/file', [], 'read'],
        ['postJson', '/api/v1/invoice-imports', $pdf, 'create'],
        ['deleteJson', '/api/v1/invoice-imports/'.$import->id, [], 'delete'],
    ];

    foreach ($routes as [$method, $url, $body, $ability]) {
        $others = array_values(array_diff(['read', 'create', 'update', 'delete'], [$ability]));

        $this->withHeaders(InvoiceFixtures::bearer($this->sam, ...$others))->{$method}($url, $body)->assertForbidden();
        $this->withHeaders(InvoiceFixtures::bearer($this->sam, '*'))->{$method}($url, $body)->assertForbidden();

        // The headers of the last call stay on the test until they are flushed.
        $this->flushHeaders();
        resolve('auth')->forgetGuards();
        $this->{$method}($url, $body)->assertUnauthorized();
    }

    expect($import->fresh()?->status)->toBe(InvoiceImportStatus::Queued)
        ->and(InvoiceImport::query()->count())->toBe(1);
});

it('is audited', function (): void {
    Queue::fake();
    $headers = InvoiceFixtures::bearer($this->sam, 'create', 'delete');

    $id = $this->withHeaders($headers)
        ->postJson('/api/v1/invoice-imports', ['files' => [['filename' => 'a.pdf', 'content_base64' => base64_encode(InvoiceFixtures::pdf('audit'))]]])
        ->assertStatus(202)
        ->json('data.0.id');

    $this->withHeaders($headers)->deleteJson('/api/v1/invoice-imports/'.$id)->assertOk();

    $audits = Audit::query()->where('auditable_type', 'invoice_import')->where('auditable_id', $id)->orderBy('id')->get();

    expect($audits->pluck('event')->all())->toBe(['created', 'updated'])
        ->and($audits[0]->household_id)->toBe($this->household->id)
        ->and($audits[0]->user_id)->toBe($this->sam->id)
        ->and($audits[0]->channel)->toBe('api')
        ->and($audits[0]->token_id)->not->toBeNull()
        ->and($audits[0]->new_values)->toHaveKeys(['status', 'original_name', 'sha256', 'size_bytes'])
        ->and($audits[0]->new_values)->not->toHaveKey('path')
        ->and($audits[1]->old_values)->toHaveKey('status', 'queued')
        ->and($audits[1]->new_values)->toHaveKey('status', 'discarded')
        ->and($audits[1]->new_values)->not->toHaveKey('extracted');
});

it('audits the extraction as the console and keeps the path out', function (): void {
    $import = InvoiceFixtures::import($this->household);
    FakeInvoiceExtractor::bind();

    dispatch_sync(new ExtractInvoiceJob($import->id));

    $updated = Audit::query()->where('auditable_type', 'invoice_import')->where('auditable_id', $import->id)->where('event', 'updated')->sole();

    expect($updated->channel)->toBe('cli')
        ->and($updated->old_values)->toBe(['status' => 'queued'])
        ->and($updated->new_values['status'])->toBe('extracted')
        ->and(json_encode($updated->new_values))->not->toContain($import->path);
});

it('is exposed as mcp tools', function (): void {
    $manifest = resolve(ToolManifest::class);

    foreach (['list', 'show', 'upload', 'discard', 'file'] as $verb) {
        expect($manifest->tool('homechecker_invoice_imports_'.$verb))->not->toBeNull($verb);
    }

    expect(ToolMap::NAMES['invoice-imports.store'])->toBe('homechecker_invoice_imports_upload')
        ->and($manifest->tool('homechecker_invoice_imports_upload')['annotations']['openWorldHint'] ?? null)->toBeTrue()
        ->and($manifest->tool('homechecker_invoice_imports_list')['annotations']['openWorldHint'] ?? null)->toBeFalse()
        ->and($manifest->tool('homechecker_invoice_imports_file')['annotations']['readOnlyHint'] ?? null)->toBeTrue()
        // Confirming overwrites a line's actual amount and can reopen and close a month.
        ->and($manifest->tool('homechecker_invoice_imports_confirm')['annotations']['destructiveHint'] ?? null)->toBeTrue()
        ->and($manifest->tool('homechecker_invoice_imports_upload')['annotations']['destructiveHint'] ?? null)->toBeFalse();

    Queue::fake();
    $call = fn (string $tool, array|stdClass $arguments, string ...$abilities) => $this->postJson('/mcp', [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'tools/call',
        'params' => ['name' => $tool, 'arguments' => $arguments],
    ], InvoiceFixtures::bearer($this->sam, ...$abilities))->assertOk();
    $text = fn ($response): array => json_decode((string) $response->json('result.content.0.text'), true);

    $pdf = InvoiceFixtures::pdf('mcp');
    $uploaded = $call('homechecker_invoice_imports_upload', ['body' => ['files' => [['filename' => 'via mcp.pdf', 'content_base64' => base64_encode($pdf)]]]], 'create');
    $id = $text($uploaded)['data'][0]['id'];
    $shown = $call('homechecker_invoice_imports_show', ['import' => $id], 'read');
    $file = $call('homechecker_invoice_imports_file', ['import' => $id], 'read');
    $list = $call('homechecker_invoice_imports_list', ['status' => 'queued'], 'read');
    $refused = $call('homechecker_invoice_imports_upload', ['body' => ['files' => [['filename' => 'x.txt', 'content_base64' => base64_encode('text')]]]], 'create');
    $forbidden = $call('homechecker_invoice_imports_discard', ['import' => $id], 'read');
    $discarded = $call('homechecker_invoice_imports_discard', ['import' => $id], 'delete');

    expect($uploaded->json('result.isError'))->toBeFalse()
        ->and($shown->json('result.isError'))->toBeFalse()
        ->and($text($shown)['data']['original_name'])->toBe('via mcp.pdf')
        ->and($text($file))->toBe(['filename' => 'via mcp.pdf', 'content_base64' => base64_encode($pdf)])
        ->and($text($list)['data'])->toHaveCount(1)
        ->and($refused->json('result.isError'))->toBeTrue()
        ->and($text($refused)['status'])->toBe(422)
        ->and($forbidden->json('result.isError'))->toBeTrue()
        ->and($text($forbidden)['status'])->toBe(403)
        ->and($text($discarded)['data']['status'])->toBe('discarded')
        ->and(Audit::query()->where('auditable_type', 'invoice_import')->where('auditable_id', $id)->where('event', 'created')->sole()->tool)->toBe('homechecker_invoice_imports_upload');
});

it('lists with a constant number of queries', function (): void {
    $queries = function (): int {
        resolve('auth')->forgetGuards();
        $headers = InvoiceFixtures::bearer($this->sam, 'read');

        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->withHeaders($headers)->getJson('/api/v1/invoice-imports')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Extracted, 'extracted' => FakeInvoiceExtractor::invoice()->toArray()]);
    $withOne = $queries();

    InvoiceImport::factory()->for($this->household)->count(19)->create(['status' => InvoiceImportStatus::Extracted, 'extracted' => FakeInvoiceExtractor::invoice()->toArray()]);

    expect(InvoiceImport::query()->count())->toBe(20)
        ->and($queries())->toBe($withOne);
});

it('deletes the file only after the discard is committed', function (): void {
    $import = InvoiceFixtures::import($this->household);
    $seen = [];
    $disk = Mockery::mock(Filesystem::class);
    $disk->shouldReceive('delete')->once()->andReturnUsing(function (string $path) use ($import, &$seen): bool {
        // The test's own transaction is level 1: a higher level would mean the discard is not committed yet.
        $seen = ['level' => DB::transactionLevel(), 'status' => DB::table('invoice_imports')->where('id', $import->id)->value('status'), 'path' => $path];

        return true;
    });
    Storage::set('local', $disk);

    $this->withHeaders(InvoiceFixtures::bearer($this->sam, 'delete'))->deleteJson('/api/v1/invoice-imports/'.$import->id)->assertOk();

    expect($seen)->toBe(['level' => 1, 'status' => 'discarded', 'path' => $import->path]);
});
