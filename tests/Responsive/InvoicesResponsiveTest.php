<?php

declare(strict_types=1);

use App\Costs\CostGroup;
use App\Costs\CostItem;
use App\Costs\CostItemVersion;
use App\Costs\CostMonth;
use App\Costs\CostMonthLine;
use App\Costs\MonthCloser;
use App\Costs\MonthOpener;
use App\Costs\MonthStatus;
use App\Costs\SplitRule;
use App\Households\Household;
use App\Households\MemberIncome;
use App\Invoices\InvoiceImport;
use App\Invoices\InvoiceImportStatus;
use App\Models\User;
use App\Money\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Tests\Support\FakeInvoiceExtractor;
use Tests\Support\InvoiceFixtures;

/*
 * The invoice pages in a real browser: nothing may push the page wider than the window on a phone (the list is cards,
 * the PDF frame and the form stack), the upload goes through the API from the browser session, and a review is
 * confirmed, with a closed month reopened on request. The extractor is a fake bound in this process, which is also
 * the process serving the browser, so no provider is ever called and no real invoice is read.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');
    Storage::fake('local');

    // The browser reaches the app on a random local port; Sanctum treats a request as first party by host and port.
    config()->set('sanctum.stateful', ['127.0.0.1:*']);

    $this->household = Household::factory()->create(['name' => 'Home', 'transfer_rounding_minor' => 10000]);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex With A Remarkably Long Name That Should Wrap']);
    $this->household->update(['payer_id' => $this->sam->id]);
    MemberIncome::factory()->for($this->sam)->create(['amount' => Money::of(3800000, 'SEK'), 'valid_from' => '2026-08-01']);
    MemberIncome::factory()->for($this->alex)->create(['amount' => Money::of(2100000, 'SEK'), 'valid_from' => '2026-08-01']);

    $this->group = CostGroup::factory()->for($this->household)->create(['name' => 'El och vatten', 'sort_order' => 1]);
    $this->electricity = CostItem::factory()->for($this->household)->for($this->group, 'group')->create(['name' => 'Elbolaget Exempel']);
    CostItemVersion::factory()->for($this->electricity, 'item')->create(['amount_minor' => 100000, 'split_rule' => SplitRule::Equal, 'valid_from' => '2026-08-01']);

    // November is open with the electricity line planned at 1 000 kr; December is the current month.
    $this->november = resolve(MonthOpener::class)->open($this->household, CarbonImmutable::parse('2026-11-01'));
    $this->electricityLine = CostMonthLine::query()->where('cost_month_id', $this->november->id)->where('cost_item_id', $this->electricity->id)->sole();

    $this->actingAs($this->sam);
});

/**
 * An import in the given status with a synthetic PDF on the faked private disk.
 *
 * @param  array<string, mixed>  $attributes
 * @param  array<string, mixed>  $invoice  provider fields that differ from an ordinary electricity invoice
 */
function invoiceImport(string $name, InvoiceImportStatus $status = InvoiceImportStatus::Extracted, array $attributes = [], array $invoice = []): InvoiceImport
{
    $household = Household::query()->where('name', 'Home')->firstOrFail();
    $extracted = in_array($status, [InvoiceImportStatus::Extracted, InvoiceImportStatus::Confirmed], true)
        ? FakeInvoiceExtractor::invoice($invoice)->toArray()
        : null;

    return InvoiceFixtures::import($household, [...['original_name' => $name, 'status' => $status, 'extracted' => $extracted], ...$attributes]);
}

/** The imports the list pages show, one of each state, with names and suppliers far too long for a phone. */
function invoiceImportsOfEveryKind(): void
{
    $long = 'A scanned invoice from the electricity company with a file name that is far too long to fit on one line.pdf';

    invoiceImport($long, invoice: ['supplier' => 'Elbolaget Exempel Aktiebolag With A Supplier Name That Is Far Too Long']);
    invoiceImport('waiting.pdf', InvoiceImportStatus::Queued);
    invoiceImport('broken.pdf', InvoiceImportStatus::Failed, ['error' => 'The AI provider could not read the invoice.']);

    $line = CostMonthLine::query()->firstOrFail();
    invoiceImport('booked.pdf', InvoiceImportStatus::Confirmed, ['cost_month_line_id' => $line->id, 'confirmed_at' => now()]);
}

it('fits the invoice list and review pages inside a phone screen', function (): void {
    invoiceImportsOfEveryKind();

    $fits = 'document.documentElement.scrollWidth <= window.innerWidth';
    $review = InvoiceImport::query()->where('status', InvoiceImportStatus::Extracted)->firstOrFail();
    $failed = InvoiceImport::query()->where('status', InvoiceImportStatus::Failed)->firstOrFail();
    $confirmed = InvoiceImport::query()->where('status', InvoiceImportStatus::Confirmed)->firstOrFail();

    $list = visit('/invoices')->on()->mobile()->assertNoSmoke();
    $list->script(pageRenderedScript());
    $list->assertScript('window.innerWidth', 375)
        ->assertScript($fits)
        ->assertSee('Upload')
        ->assertSee('Booked on 2026-11');
    $list->assertScript("document.querySelectorAll('[data-testid=\"imports\"] > li').length", 4);

    foreach ([$review, $failed, $confirmed] as $import) {
        $page = visit("/invoices/{$import->id}")->on()->mobile()->assertNoSmoke();
        $page->script(pageRenderedScript());
        $page->assertScript($fits);
    }

    // The review with every kind of field the target can need, and, for a closed month, the options to reopen it.
    resolve(MonthCloser::class)->close($this->november, $this->sam);
    $page = visit("/invoices/{$review->id}")->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    foreach (['A new recurring cost', 'A one-off line', 'A line of the month'] as $label) {
        $page->click('#confirm-target');
        $page->script(waitUntilScript("document.querySelectorAll('[role=\"option\"]').length > 0"));
        $page->click("[role=\"option\"]:has-text(\"{$label}\")");
        $page->script(waitUntilScript("!document.querySelector('[role=\"listbox\"]')"));
        $page->assertScript($fits);
    }

    $page->click('[data-testid="reopen"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"close-again\"]')"));
    $page->assertScript($fits);

    // The month page with the PDF link on a line.
    $this->electricityLine->update(['invoice_import_id' => $confirmed->id]);
    $month = visit('/months/2026-11')->on()->mobile()->assertNoSmoke();
    $month->script(pageRenderedScript());
    $month->assertScript($fits)->assertScript("document.querySelector('[data-testid=\"line-invoice\"]') !== null");
});

it('fits the invoice pages on a wide screen with the pdf beside the form', function (): void {
    invoiceImportsOfEveryKind();

    $review = InvoiceImport::query()->where('status', InvoiceImportStatus::Extracted)->firstOrFail();

    $page = visit("/invoices/{$review->id}")->on()->desktop()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth');
    // Side by side: the frame ends before the form begins.
    $page->assertScript("document.querySelector('[data-testid=\"pdf-frame\"]').getBoundingClientRect().right <= document.querySelector('[data-testid=\"confirm-form\"]').getBoundingClientRect().left");
});

it('uploads a pdf and confirms it in the browser', function (): void {
    // The extractor is a fake: the upload runs the (sync) job in this process, which never reaches a provider.
    $fake = FakeInvoiceExtractor::bind();
    // The file to choose lives on the faked disk, which is emptied by the next test that fakes it.
    Storage::disk('local')->put('uploads/browser-invoice.pdf', InvoiceFixtures::pdf('browser'));
    $pdf = Storage::disk('local')->path('uploads/browser-invoice.pdf');

    $page = visit('/invoices')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->assertSee('sent to the AI provider');

    $page->attach('[data-testid="file-input"]', $pdf);

    $name = basename($pdf);
    $page->script(waitUntilScript("document.querySelector('[data-import=\"{$name}\"][data-status=\"extracted\"]')"));

    $import = InvoiceImport::query()->sole();

    expect($import->status)->toBe(InvoiceImportStatus::Extracted)
        ->and($import->original_name)->toBe($name)
        ->and($fake->calls)->toHaveCount(1)
        // Nothing but the import has been written yet: the AI saves nothing.
        ->and($this->electricityLine->fresh()->actual_minor)->toBeNull();

    $page->click("[data-import=\"{$name}\"] a:has-text(\"Review\")");
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirm-form\"]')"));

    // The PDF is framed from the file route, and that route serves it inline to this session.
    $page->assertScript("document.querySelector('[data-testid=\"pdf-frame\"]').getAttribute('src')", "/api/v1/invoice-imports/{$import->id}/file");
    $page->assertScript("document.querySelector('[data-testid=\"open-pdf\"]').getAttribute('target')", '_blank');
    $page->assertScript("document.querySelector('[data-testid=\"open-pdf\"]').getAttribute('rel')", 'noopener');

    $served = $page->script("fetch(document.querySelector('[data-testid=\"pdf-frame\"]').src, {credentials: 'include'}).then(r => r.blob().then(b => ({status: r.status, type: r.headers.get('content-type'), csp: r.headers.get('content-security-policy'), size: b.size})))");

    expect($served['status'])->toBe(200)
        ->and($served['type'])->toBe('application/pdf')
        ->and($served['csp'])->toContain("frame-ancestors 'self'")
        ->and($served['size'])->toBeGreaterThan(0);

    // What the AI read is filled in, and the cost it matches is chosen but only as a suggestion.
    $page->assertScript("document.querySelector('#confirm-month').value", '2026-11')
        ->assertScript("document.querySelector('#confirm-amount').value", '1234.50')
        ->assertScript("document.querySelector('#confirm-currency').value", 'SEK')
        ->assertScript("document.querySelector('#confirm-item').textContent.trim()", 'Elbolaget Exempel')
        ->assertScript("document.querySelector('[data-testid=\"suggested\"]') !== null");

    // A person corrects the amount before confirming.
    $page->type('#confirm-amount', '1 200,00');
    $page->click('[data-testid="confirm-import"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirmed-note\"]')"));

    $line = $this->electricityLine->fresh();
    $import->refresh();

    expect($import->status)->toBe(InvoiceImportStatus::Confirmed)
        ->and($line->actual_minor)->toBe(120000)
        ->and($line->invoice_import_id)->toBe($import->id)
        ->and($import->cost_month_line_id)->toBe($line->id);

    $page->assertScript("document.querySelector('[data-testid=\"booking-link\"]').getAttribute('href')", "/months/2026-11#line-{$line->id}");
    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth');

    // The month shows the line with a link to the PDF.
    $month = visit('/months/2026-11')->on()->mobile()->assertNoSmoke();
    $month->script(pageRenderedScript());
    $month->assertScript("document.querySelector('[data-line=\"Elbolaget Exempel\"] [data-testid=\"line-invoice\"]').getAttribute('href')", "/api/v1/invoice-imports/{$import->id}/file");
});

it('says what is wrong with a file before and after it is sent', function (): void {
    FakeInvoiceExtractor::bind();
    Storage::disk('local')->put('uploads/notes.txt', 'not a pdf');
    // Named like a PDF but not one: only the API can tell, and it names the file.
    Storage::disk('local')->put('uploads/disguised.pdf', 'this is plain text');
    $text = Storage::disk('local')->path('uploads/notes.txt');
    $fake = Storage::disk('local')->path('uploads/disguised.pdf');

    $page = visit('/invoices')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->attach('[data-testid="file-input"]', $text);
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"upload-problems\"]')"));
    $page->assertSee('is not a PDF.');

    $page->attach('[data-testid="file-input"]', $fake);
    $page->script(waitUntilScript('document.querySelector(\'[data-testid="upload-problems"]\')?.textContent.includes("'.basename($fake).'")'));
    $page->assertSee('is not a PDF.')->assertScript('document.documentElement.scrollWidth <= window.innerWidth');

    expect(InvoiceImport::query()->count())->toBe(0);
});

it('shows a failed import with its message and discards it', function (): void {
    $failed = invoiceImport('broken.pdf', InvoiceImportStatus::Failed, ['error' => 'The invoice could not be read.']);

    $page = visit("/invoices/{$failed->id}")->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->assertSee('The invoice could not be read.');

    $page->click('[data-testid="discard-import"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirm-delete\"]')"));
    $page->click('[data-testid="confirm-delete"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"discarded-note\"]')"));

    expect($failed->fresh()->status)->toBe(InvoiceImportStatus::Discarded)
        ->and(InvoiceImport::disk()->exists($failed->path))->toBeFalse();
});

it('keeps asking while an invoice is being read and shows it when it is ready', function (): void {
    $waiting = invoiceImport('slow.pdf', InvoiceImportStatus::Queued);

    $page = visit('/invoices')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->assertScript("document.querySelector('[data-import=\"slow.pdf\"]').dataset.status", 'queued');

    // The queue worker finishes: the page is not reloaded by hand, it asks again by itself.
    $waiting->update(['status' => InvoiceImportStatus::Extracted, 'extracted' => FakeInvoiceExtractor::invoice()->toArray()]);
    $page->script(<<<'JS'
        (async () => {
            for (let attempt = 0; attempt < 400; attempt++) {
                if (document.querySelector('[data-import="slow.pdf"]')?.dataset.status === 'extracted') {
                    return true;
                }
                await new Promise((resolve) => setTimeout(resolve, 50));
            }
            throw new Error('The list never showed the invoice as read.');
        })()
        JS);

    $page->assertScript("document.querySelector('[data-import=\"slow.pdf\"]').textContent.includes('Elbolaget Exempel AB')");
});

it('asks before a closed month is reopened and reopens it only when told to', function (): void {
    resolve(MonthCloser::class)->close($this->november, $this->sam);
    $import = invoiceImport('closed.pdf');

    expect($this->november->fresh()->status)->toBe(MonthStatus::Closed);

    $page = visit("/invoices/{$import->id}")->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"closed-month\"]')"));

    // Not ticked: the API refuses with its own message, shown in the form, and nothing changes.
    $page->click('[data-testid="confirm-import"]');
    // The API's own message, in the form's alert (the notice about the closed month is another element and says it differently).
    $page->script(waitUntilScript("[...document.querySelectorAll('[data-testid=\"api-action-alert\"]')].some((alert) => alert.textContent.includes('Confirm with reopen set to reopen it for this invoice.'))"));
    $page->script(waitUntilScript("!document.querySelector('[data-testid=\"confirm-import\"]').disabled"));
    // The reopen options are still there after the refusal.
    $page->assertScript("document.querySelector('[data-testid=\"reopen\"]') !== null");

    expect($import->fresh()->status)->toBe(InvoiceImportStatus::Extracted)
        ->and($this->november->fresh()->status)->toBe(MonthStatus::Closed);

    $page->click('[data-testid="reopen"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"close-again\"]')"));
    $page->click('[data-testid="close-again"]');
    $page->click('[data-testid="confirm-import"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirmed-note\"]')"));

    // Reopened for the invoice and closed again, as asked.
    expect($import->fresh()->status)->toBe(InvoiceImportStatus::Confirmed)
        ->and($this->november->fresh()->status)->toBe(MonthStatus::Closed)
        ->and($this->electricityLine->fresh()->actual_minor)->toBe(123450);
});

it('cannot confirm an invoice for a month that has not begun', function (): void {
    $import = invoiceImport('future.pdf', invoice: ['period_start' => '2027-02-01', 'period_end' => '2027-02-28']);

    $page = visit("/invoices/{$import->id}")->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"future-month\"]')"));

    $page->assertScript("document.querySelector('[data-testid=\"confirm-import\"]').disabled", true);

    // Moving the invoice to a month that has begun lifts it.
    $page->type('#confirm-month', '2026-11');
    $page->script(waitUntilScript("!document.querySelector('[data-testid=\"future-month\"]')"));
    $page->assertScript("document.querySelector('[data-testid=\"confirm-import\"]').disabled", false);
});

it('puts a one-off line on the month when no cost matches', function (): void {
    $import = invoiceImport('present.pdf', invoice: ['supplier' => 'Presentbutiken']);

    $page = visit("/invoices/{$import->id}")->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->click('#confirm-target');
    $page->script(waitUntilScript("document.querySelectorAll('[role=\"option\"]').length > 0"));
    $page->click('[role="option"]:has-text("A one-off line")');
    $page->script(waitUntilScript("document.querySelector('#confirm-name')"));
    $page->assertScript("document.querySelector('#confirm-name').value", 'Presentbutiken');
    $page->click('[data-testid="confirm-import"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirmed-note\"]')"));

    $line = CostMonthLine::query()->where('item_name', 'Presentbutiken')->sole();

    expect($line->actual_minor)->toBe(123450)
        ->and($line->invoice_import_id)->toBe($import->id)
        ->and($line->cost_item_id)->toBeNull()
        ->and(CostMonth::query()->count())->toBe(1);
});

it('confirms once however many times Confirm is pressed', function (): void {
    $import = invoiceImport('twice.pdf');

    $page = visit("/invoices/{$import->id}")->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirm-import\"]')"));

    // Two clicks and an Enter in the same moment, before the page could disable the button.
    $page->script(<<<'JS'
        (() => {
            const button = document.querySelector('[data-testid="confirm-import"]');
            button.click();
            button.click();
            document.querySelector('[data-testid="confirm-form"]').requestSubmit();
        })()
        JS);
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirmed-note\"]')"));

    // One request went to the confirm route, not three, and nobody was told it was "already confirmed".
    $page->assertScript("performance.getEntriesByType('resource').filter((entry) => entry.name.includes('/confirm')).length", 1);
    $page->assertScript("document.body.innerText.includes('already been confirmed')", false);

    $line = $this->electricityLine->fresh();

    expect($import->fresh()->status)->toBe(InvoiceImportStatus::Confirmed)
        ->and(InvoiceImport::query()->where('status', InvoiceImportStatus::Confirmed)->count())->toBe(1)
        ->and($line->actual_minor)->toBe(123450)
        // The note is appended once.
        ->and($line->note)->toBe('Invoice F-1001');
});

it('warns about a duplicate and books it only when allowed', function (): void {
    // The same supplier, number and period were confirmed before.
    invoiceImport('first.pdf', InvoiceImportStatus::Confirmed, ['cost_month_line_id' => $this->electricityLine->id, 'confirmed_at' => now()]);
    $second = invoiceImport('again.pdf');

    $page = visit("/invoices/{$second->id}")->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"duplicate-warning\"]')"));
    $page->assertScript('document.documentElement.scrollWidth <= window.innerWidth');

    // Not allowed: the API refuses with its own message, shown in the form.
    $page->click('[data-testid="confirm-import"]');
    $page->script(waitUntilScript("[...document.querySelectorAll('[data-testid=\"api-action-alert\"]')].some((alert) => alert.textContent.includes('Confirm with allow_duplicate set to book it anyway.'))"));

    expect($second->fresh()->status)->toBe(InvoiceImportStatus::Extracted)
        ->and($this->electricityLine->fresh()->actual_minor)->toBeNull();

    $page->script(waitUntilScript("!document.querySelector('[data-testid=\"confirm-import\"]').disabled"));
    $page->click('[data-testid="allow-duplicate"]');
    $page->click('[data-testid="confirm-import"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirmed-note\"]')"));

    expect($second->fresh()->status)->toBe(InvoiceImportStatus::Confirmed)
        ->and($this->electricityLine->fresh()->actual_minor)->toBe(123450);
});

it('needs the amount to be typed when the AI read no total', function (): void {
    $import = invoiceImport('no total.pdf', invoice: ['total' => null, 'vat' => null, 'grid_fee' => null]);

    $page = visit("/invoices/{$import->id}")->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"no-total-hint\"]')"));
    $page->assertScript("document.querySelector('#confirm-amount').value", '');

    // Nothing typed: refused in the form, before any request.
    $page->click('[data-testid="confirm-import"]');
    $page->script(waitUntilScript("document.body.innerText.includes('Enter an amount like 1 234,50')"));
    $page->assertScript("performance.getEntriesByType('resource').filter((entry) => entry.name.includes('/confirm')).length", 0);

    expect($import->fresh()->status)->toBe(InvoiceImportStatus::Extracted);

    // An unknown currency is called unknown, not blamed on the decimals.
    $page->type('#confirm-amount', '500')->type('#confirm-currency', 'ZZZ');
    $page->click('[data-testid="confirm-import"]');
    $page->script(waitUntilScript("document.body.innerText.includes('is not a currency code.')"));
    $page->assertScript("document.body.innerText.includes('Enter an amount like 1 234,50')", false);

    $page->type('#confirm-currency', 'SEK');
    $page->click('[data-testid="confirm-import"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirmed-note\"]')"));

    expect($import->fresh()->status)->toBe(InvoiceImportStatus::Confirmed)
        ->and($this->electricityLine->fresh()->actual_minor)->toBe(50000);
});
