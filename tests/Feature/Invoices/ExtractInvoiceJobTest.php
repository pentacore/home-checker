<?php

declare(strict_types=1);

use App\Audit\Audit;
use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Households\Household;
use App\Invoices\Exceptions\ExtractionFailed;
use App\Invoices\ExtractedInvoice;
use App\Invoices\InvoiceExtractor;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use App\Invoices\Jobs\ExtractInvoiceJob;
use App\Ledger\LedgerEntry;
use App\Models\User;
use Illuminate\Foundation\Bus\PendingDispatch;
use Illuminate\Queue\Attributes\FailOnTimeout;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\FakeInvoiceExtractor;
use Tests\Support\InvoiceFixtures;

beforeEach(function (): void {
    Storage::fake('local');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->import = InvoiceFixtures::import($this->household, ['created_by' => $this->sam->id]);
});

it('stores the extracted fields', function (): void {
    $fake = FakeInvoiceExtractor::bind();

    dispatch_sync(new ExtractInvoiceJob($this->import->id));

    $import = $this->import->fresh();

    expect($import?->status)->toBe(InvoiceImportStatus::Extracted)
        ->and($import->error)->toBeNull()
        ->and($import->extracted)->toEqual(FakeInvoiceExtractor::invoice()->toArray())
        ->and($import->extracted['supplier'])->toBe('Elbolaget Exempel AB')
        ->and($import->extracted['total'])->toBe(['minor' => 123450, 'currency' => 'SEK'])
        ->and($fake->calls)->toHaveCount(1)
        ->and($fake->calls[0]['path'])->toBe(Storage::disk('local')->path($import->path))
        ->and($fake->calls[0]['name'])->toBe($import->original_name);
});

it('marks the import failed with the reason', function (): void {
    FakeInvoiceExtractor::bind(ExtractionFailed::notConfigured());

    dispatch_sync(new ExtractInvoiceJob($this->import->id));

    $import = $this->import->fresh();

    expect($import?->status)->toBe(InvoiceImportStatus::Failed)
        ->and($import->error)->toBe('No AI provider is configured for reading invoices.')
        ->and($import->extracted)->toBeNull();
});

it('writes the reason in the language of the person who uploaded', function (): void {
    $this->sam->update(['locale' => 'sv']);
    FakeInvoiceExtractor::bind(fn (): never => throw ExtractionFailed::notConfigured());

    dispatch_sync(new ExtractInvoiceJob($this->import->id));

    expect($this->import->fresh()?->error)->toBe('Ingen AI-leverantör är inställd för att läsa fakturor.')
        ->and(app()->getLocale())->toBe('en');
});

it('marks the import failed on an unexpected error without leaking its text', function (): void {
    FakeInvoiceExtractor::bind(fn (): never => throw new RuntimeException('sk-secret-key leaked in a provider message'));

    expect(fn (): PendingDispatch => dispatch(new ExtractInvoiceJob($this->import->id)))->toThrow(RuntimeException::class);

    $import = $this->import->fresh();

    expect($import?->status)->toBe(InvoiceImportStatus::Failed)
        ->and($import->error)->toBe('The invoice could not be read.')
        ->and($import->extracted)->toBeNull();
});

it('marks the import failed when its file is gone', function (): void {
    $fake = FakeInvoiceExtractor::bind();
    Storage::disk('local')->delete($this->import->path);

    dispatch_sync(new ExtractInvoiceJob($this->import->id));

    expect($this->import->fresh()?->status)->toBe(InvoiceImportStatus::Failed)
        ->and($this->import->fresh()?->error)->toBe('The invoice file could not be read.')
        ->and($fake->calls)->toBe([]);
});

it('leaves a missing, discarded or confirmed import alone', function (): void {
    $fake = FakeInvoiceExtractor::bind();
    $discarded = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Discarded]);
    $confirmed = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Confirmed]);
    $extracted = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Extracted, 'extracted' => ['supplier' => 'Earlier']]);
    $gone = InvoiceFixtures::import($this->household);
    $goneId = $gone->id;
    $gone->delete();
    $auditsBefore = Audit::query()->count();

    foreach ([$goneId, $discarded->id, $confirmed->id, $extracted->id, 999_999_999] as $id) {
        dispatch_sync(new ExtractInvoiceJob($id));
    }

    expect($fake->calls)->toBe([])
        ->and($discarded->fresh()?->status)->toBe(InvoiceImportStatus::Discarded)
        ->and($confirmed->fresh()?->status)->toBe(InvoiceImportStatus::Confirmed)
        ->and($extracted->fresh()?->extracted)->toBe(['supplier' => 'Earlier'])
        ->and(Audit::query()->count())->toBe($auditsBefore);
});

it('does not bring back an import that was discarded while it was being read', function (): void {
    $importId = $this->import->id;
    FakeInvoiceExtractor::bind(function () use ($importId): ExtractedInvoice {
        InvoiceImport::query()->whereKey($importId)->firstOrFail()->update(['status' => InvoiceImportStatus::Discarded]);

        return FakeInvoiceExtractor::invoice();
    });

    dispatch_sync(new ExtractInvoiceJob($importId));

    $import = $this->import->fresh();

    expect($import?->status)->toBe(InvoiceImportStatus::Discarded)
        ->and($import->extracted)->toBeNull();
});

it('runs once on the default queue with a timeout above the provider timeout', function (): void {
    $attribute = fn (string $class): object => new ReflectionClass(ExtractInvoiceJob::class)->getAttributes($class)[0]->newInstance();
    $job = new ExtractInvoiceJob(1);

    expect($attribute(Tries::class)->tries)->toBe(1)
        ->and($attribute(Timeout::class)->timeout)->toBe(120)
        ->and($attribute(Timeout::class)->timeout)->toBeGreaterThan((int) config('invoices.timeout'))
        ->and(new ReflectionClass(ExtractInvoiceJob::class)->getAttributes(FailOnTimeout::class))->toHaveCount(1)
        ->and($job->queue)->toBe('default');
});

it('keeps the job timeout inside the retry window of every queue connection', function (): void {
    $timeout = new ReflectionClass(ExtractInvoiceJob::class)->getAttributes(Timeout::class)[0]->newInstance()->timeout;
    $windows = collect(config('queue.connections'))->filter(fn (mixed $connection): bool => is_array($connection) && isset($connection['retry_after']));

    // A job reserved for longer than `retry_after` is handed to a second worker, which with one try fails it while the
    // first is still working: a correct, slow extraction would be thrown away. So retry_after > job timeout > provider timeout.
    expect($windows->keys()->all())->toContain('redis', 'database')
        ->and($timeout)->toBeGreaterThan((int) config('invoices.timeout'));

    foreach ($windows as $name => $connection) {
        expect($connection['retry_after'])->toBeGreaterThan($timeout, "retry_after of the {$name} queue connection");
    }
});

it('runs the Sail queue worker with the job timeout', function (): void {
    $timeout = new ReflectionClass(ExtractInvoiceJob::class)->getAttributes(Timeout::class)[0]->newInstance()->timeout;
    $compose = Yaml::parseFile(base_path('compose.yaml'));
    $command = implode(' ', $compose['services']['queue']['command']);

    // The worker's own `--timeout` (60 s by default) would kill an extraction the job still allows to run.
    expect($command)->toContain('queue:work')
        ->and($command)->toContain("--timeout={$timeout}");
});

it('does not touch any month, line or item', function (): void {
    $this->household->update(['payer_id' => $this->sam->id]);
    User::factory()->inHousehold($this->household)->create(['name' => 'Alex']);
    $group = CostGroup::factory()->for($this->household)->create();
    $item = CostItem::factory()->for($this->household)->for($group, 'group')->create();
    $month = CostMonth::factory()->for($this->household)->create();
    CostMonthLine::factory()->for($month, 'month')->forItem($item)->create();
    LedgerEntry::factory()->for($this->household)->create();

    $tables = ['cost_groups', 'cost_items', 'cost_item_versions', 'cost_months', 'cost_month_lines', 'utility_readings', 'ledger_entries', 'ledger_shares', 'households', 'users'];
    $snapshot = fn (): array => array_map(fn (string $table): array => DB::table($table)->orderBy('id')->get()->all(), $tables);
    $before = $snapshot();
    $auditsBefore = Audit::query()->where('auditable_type', '!=', 'invoice_import')->count();

    FakeInvoiceExtractor::bind();
    dispatch_sync(new ExtractInvoiceJob($this->import->id));

    $audits = Audit::query()->where('auditable_type', 'invoice_import')->where('auditable_id', $this->import->id)->where('event', 'updated')->get();

    expect($this->import->fresh()?->status)->toBe(InvoiceImportStatus::Extracted)
        ->and($snapshot())->toEqual($before)
        ->and(Audit::query()->where('auditable_type', '!=', 'invoice_import')->count())->toBe($auditsBefore)
        ->and($audits)->toHaveCount(1)
        ->and($audits->first()?->channel)->toBe('cli');
});

it('resolves its extractor from the container', function (): void {
    $fake = FakeInvoiceExtractor::bind();

    expect(resolve(InvoiceExtractor::class))->toBe($fake);
});
