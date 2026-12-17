<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Invoices\InvoiceImportStatus;
use App\Models\User;
use App\Money\Money;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\FakeInvoiceExtractor;
use Tests\Support\InvoiceFixtures;

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    Storage::fake('local');

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    User::factory()->inHousehold($this->household)->create(['name' => 'Alex', 'locale' => 'sv']);
    $this->household->update(['payer_id' => $this->sam->id]);

    $this->group = CostGroup::factory()->for($this->household)->create(['name' => 'El & vatten', 'sort_order' => 1]);
    $this->electricity = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Elbolaget Exempel']);
    CostItemVersion::factory()->for($this->electricity, 'item')->create(['amount_minor' => 100000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    $this->otherHousehold = Household::factory()->create(['name' => 'Other']);
    $this->stranger = User::factory()->inHousehold($this->otherHousehold)->create(['name' => 'Stranger']);
    $foreignGroup = CostGroup::factory()->for($this->otherHousehold)->create(['name' => 'Secret group']);
    CostItem::factory()->for($this->otherHousehold)->for($foreignGroup, 'group')->create(['name' => 'Secret item']);
    $this->foreignImport = InvoiceFixtures::import($this->otherHousehold, ['original_name' => 'secret.pdf']);
});

it('lists the households imports', function (): void {
    $waiting = InvoiceFixtures::import($this->household, ['original_name' => 'waiting.pdf']);
    $extracted = InvoiceFixtures::import($this->household, ['original_name' => 'ready.pdf', 'status' => InvoiceImportStatus::Extracted, 'extracted' => FakeInvoiceExtractor::invoice()->toArray()]);
    InvoiceFixtures::import($this->household, ['original_name' => 'broken.pdf', 'status' => InvoiceImportStatus::Failed, 'error' => 'The AI provider could not read the invoice.']);
    InvoiceFixtures::import($this->household, ['original_name' => 'thrown.pdf', 'status' => InvoiceImportStatus::Discarded]);

    $this->actingAs($this->sam)
        ->get('/invoices')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('invoices/Index')
            // Newest first, the discarded one and the other household's left out.
            ->has('imports.data', 3)
            ->where('imports.data.0.original_name', 'broken.pdf')
            ->where('imports.data.0.status', 'failed')
            ->where('imports.data.0.error', 'The AI provider could not read the invoice.')
            ->where('imports.data.1.id', $extracted->id)
            ->where('imports.data.1.extracted.supplier', 'Elbolaget Exempel AB')
            ->where('imports.data.1.extracted.total', ['minor' => 123450, 'currency' => 'SEK'])
            ->where('imports.data.2.id', $waiting->id)
            ->where('imports.data.2.status', 'queued')
            ->where('imports.meta.next_cursor', null)
            ->where('filters', ['status' => null])
            ->where('bookings', [])
            ->where('limits', ['maxFiles' => 10, 'maxFileKb' => 10240]));
});

it('filters the list by status and drops a status that is not one', function (): void {
    InvoiceFixtures::import($this->household, ['original_name' => 'waiting.pdf']);
    InvoiceFixtures::import($this->household, ['original_name' => 'thrown.pdf', 'status' => InvoiceImportStatus::Discarded]);

    $this->actingAs($this->sam)
        ->get('/invoices?status=discarded')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->has('imports.data', 1)
            ->where('imports.data.0.original_name', 'thrown.pdf')
            ->where('filters', ['status' => 'discarded']));

    $this->actingAs($this->sam)->get('/invoices?status=nonsense')->assertRedirect('/invoices');
});

it('tells a confirmed import which month line it went to', function (): void {
    $month = CostMonth::factory()->for($this->household)->create(['month' => '2026-11-01']);
    $line = CostMonthLine::factory()->for($month, 'month')->forItem($this->electricity)->create(['planned_minor' => 100000, 'base_minor' => 100000]);
    $import = InvoiceFixtures::import($this->household, [
        'status' => InvoiceImportStatus::Confirmed,
        'extracted' => FakeInvoiceExtractor::invoice()->toArray(),
        'cost_month_line_id' => $line->id,
        'confirmed_at' => now(),
    ]);

    $this->actingAs($this->sam)
        ->get('/invoices')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('bookings', [['import_id' => $import->id, 'line_id' => $line->id, 'month' => '2026-11']]));

    $this->actingAs($this->sam)
        ->get("/invoices/{$import->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('import.data.status', 'confirmed')
            ->where('import.data.review', null)
            ->where('booking', ['import_id' => $import->id, 'line_id' => $line->id, 'month' => '2026-11']));
});

it('renders the review with the suggestion and flags', function (): void {
    $import = InvoiceFixtures::import($this->household, [
        'original_name' => 'el november.pdf',
        'status' => InvoiceImportStatus::Extracted,
        'extracted' => FakeInvoiceExtractor::invoice()->toArray(),
    ]);
    // Another item that is not the match, and a closed month the invoice is for.
    $other = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Bredband']);
    CostItemVersion::factory()->for($other, 'item')->create(['amount_minor' => 40000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);
    CostMonth::factory()->for($this->household)->closed()->create(['month' => '2026-11-01']);

    $this->actingAs($this->sam)
        ->get("/invoices/{$import->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->component('invoices/Review')
            ->where('import.data.id', $import->id)
            ->where('import.data.status', 'extracted')
            ->where('import.data.original_name', 'el november.pdf')
            ->where('import.data.extracted.total', ['minor' => 123450, 'currency' => 'SEK'])
            ->where('import.data.extracted.invoice_number', 'F-1001')
            ->where('import.data.review.suggested_item_id', $this->electricity->id)
            ->where('import.data.review.month', '2026-11')
            ->where('import.data.review.month_status', 'closed')
            ->where('import.data.review.duplicate_of_import', null)
            ->where('groups', [['id' => $this->group->id, 'name' => 'El & vatten']])
            ->has('items', 2)
            ->where('items.0', ['id' => $other->id, 'name' => 'Bredband', 'group' => 'El & vatten'])
            ->where('items.1', ['id' => $this->electricity->id, 'name' => 'Elbolaget Exempel', 'group' => 'El & vatten'])
            ->where('currentMonth', '2026-12')
            ->where('booking', null));
});

it('shows a failed import with its fixed message', function (): void {
    $import = InvoiceFixtures::import($this->household, ['status' => InvoiceImportStatus::Failed, 'error' => 'The invoice could not be read.']);

    $this->actingAs($this->sam)
        ->get("/invoices/{$import->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('import.data.status', 'failed')
            ->where('import.data.error', 'The invoice could not be read.')
            ->where('import.data.extracted', null));
});

it('404s an import of another household', function (): void {
    $this->actingAs($this->sam)->get("/invoices/{$this->foreignImport->id}")->assertNotFound();
    $this->actingAs($this->sam)->get('/invoices/999999')->assertNotFound();
    $this->actingAs($this->sam)->get('/invoices/abc')->assertNotFound();
});

it('requires authentication', function (): void {
    $this->get('/invoices')->assertRedirect('/login');
    $this->get('/invoices/1')->assertRedirect('/login');
});

it('gives the month page the invoice of a line', function (): void {
    foreach ($this->household->members as $member) {
        MemberIncome::factory()->for($member)->create(['amount' => Money::of(3000000, 'SEK'), 'valid_from' => '2026-08-01']);
    }

    $month = CostMonth::factory()->for($this->household)->create(['month' => '2026-11-01']);
    $import = InvoiceFixtures::import($this->household, ['original_name' => 'el.pdf', 'status' => InvoiceImportStatus::Confirmed]);
    $line = CostMonthLine::factory()->for($month, 'month')->forItem($this->electricity)->create(['planned_minor' => 100000, 'base_minor' => 100000, 'invoice_import_id' => $import->id]);

    $this->actingAs($this->sam)
        ->get('/months/2026-11')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('month.data.lines.0.id', $line->id)
            ->where('month.data.lines.0.invoice', ['id' => $import->id, 'original_name' => 'el.pdf']));
});
