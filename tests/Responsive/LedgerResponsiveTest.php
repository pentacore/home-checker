<?php

declare(strict_types=1);

use App\Households\Contact;
use App\Households\Household;
use App\Ledger\EntryKind;
use App\Ledger\EntryRecorder;
use App\Ledger\LedgerEntry;
use App\Ledger\Party;
use App\Ledger\PartyType;
use App\Ledger\SplitMode;
use App\Models\User;

/*
 * The ledger page on a phone: nothing may push the page wider than the window (the entries table scrolls inside its
 * own box), the dialogs fit, and an entry, a settle-up, an edit and a delete are made through the API from the
 * browser session.
 */

beforeEach(function (): void {
    $this->travelTo('2026-12-17 10:00:00');

    // The browser reaches the app on a random local port; Sanctum treats a request as first party by host and port.
    config()->set('sanctum.stateful', ['127.0.0.1:*']);

    $this->household = Household::factory()->create(['name' => 'Home']);
    $this->sam = User::factory()->inHousehold($this->household)->create(['name' => 'Sam', 'locale' => 'en']);
    $this->alex = User::factory()->inHousehold($this->household)->create(['name' => 'Alex With A Remarkably Long Name That Should Wrap']);
    $this->household->update(['payer_id' => $this->sam->id]);
    $this->mormor = Contact::factory()->for($this->household)->create(['name' => 'Mormor']);

    $this->actingAs($this->sam);
});

/**
 * An entry paid by `$payer`, for the given amounts of the parties, with the description and the currency.
 *
 * @param  list<array{party: Party, amount_minor: int}>  $parts
 */
function responsiveEntry(User $payer, int $total, array $parts, string $description, string $currency = 'SEK', ?string $rate = null): LedgerEntry
{
    return resolve(EntryRecorder::class)->record($payer->householdOrFail(), $payer, [
        'kind' => EntryKind::Expense,
        'occurred_on' => '2026-12-10',
        'description' => $description,
        'payer' => Party::of(PartyType::Member, $payer->id),
        'total_minor' => $total,
        'currency' => $currency,
        'rate' => $rate,
        'split' => SplitMode::Amounts,
        'parts' => $parts,
    ]);
}

/**
 * A gift Alex paid for (Mormor 400, Sam 300, Alex 300) and a dinner in euros at a rate typed by hand.
 */
function responsiveLedger(): void
{
    $sam = User::query()->where('name', 'Sam')->firstOrFail();
    $alex = User::query()->where('name', 'like', 'Alex%')->firstOrFail();
    $mormor = Contact::query()->where('name', 'Mormor')->firstOrFail();

    responsiveEntry($alex, 100000, [
        ['party' => Party::of(PartyType::Contact, $mormor->id), 'amount_minor' => 40000],
        ['party' => Party::of(PartyType::Member, $sam->id), 'amount_minor' => 30000],
        ['party' => Party::of(PartyType::Member, $alex->id), 'amount_minor' => 30000],
    ], 'A present for the whole family with a description that is far too long to fit on one line');
    responsiveEntry($sam, 2000, [
        ['party' => Party::of(PartyType::Member, $sam->id), 'amount_minor' => 1000],
        ['party' => Party::of(PartyType::Member, $alex->id), 'amount_minor' => 1000],
    ], 'Dinner in Paris', 'EUR', '11.5');
}

it('fits the ledger page and its dialogs inside a phone screen', function (): void {
    responsiveLedger();

    $fits = 'document.documentElement.scrollWidth <= window.innerWidth';

    $page = visit('/ledger')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->assertScript('window.innerWidth', 375)->assertScript($fits);

    // The filtered pair, with the effect column.
    $pair = visit("/ledger?party=member:{$this->alex->id}&with=member:{$this->sam->id}")->on()->mobile()->assertNoSmoke();
    $pair->script(pageRenderedScript());
    $pair->assertSee('Effect')->assertScript($fits);

    // The entry dialog in each split mode.
    $page->click('[data-testid="add-expense"]');
    $page->script(waitUntilScript("document.querySelector('#entry-description')"));
    $page->assertScript($fits);

    foreach (['By amount', 'By percentage'] as $label) {
        $page->click('#entry-split');
        $page->script(waitUntilScript("document.querySelectorAll('[role=\"option\"]').length > 0"));
        $page->click("[role=\"option\"]:has-text(\"{$label}\")");
        $page->script(waitUntilScript("document.querySelector('[data-testid=\"shares\"] input')"));
        $page->assertScript($fits);
    }

    // The People dialog.
    $people = visit('/ledger')->on()->mobile()->assertNoSmoke();
    $people->script(pageRenderedScript());
    $people->click('[data-testid="open-people"]');
    $people->script(waitUntilScript("document.querySelector('[data-testid=\"people\"]')"));
    $people->assertScript($fits);
});

it('adds an expense and settles up in the browser', function (): void {
    $page = visit('/ledger')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    // Sam pays 100 kr for himself and Alex, who are both ticked from the start.
    $page->click('[data-testid="add-expense"]');
    $page->script(waitUntilScript("document.querySelector('#entry-description')"));
    $page->type('#entry-description', 'Groceries')->type('#entry-total', '100');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"share-check\"][data-status=\"ok\"]')"));
    $page->click('[data-testid="save-entry"]');
    $page->script(waitUntilScript("document.querySelector('[data-entry=\"Groceries\"]')"));

    $entry = LedgerEntry::query()->sole();

    expect($entry->description)->toBe('Groceries')
        ->and($entry->total_minor)->toBe(10000)
        ->and($entry->payer_id)->toBe($this->sam->id)
        ->and($entry->shares()->orderBy('party_id')->pluck('amount_minor')->all())->toBe([5000, 5000]);

    // Alex owes Sam 50 kr; settle up opens a payment from her to him for that amount.
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"balance\"]')?.textContent.includes('owes Sam')"));
    $page->assertSee('50.00');
    $page->click('[data-testid="settle-up"]');
    $page->script(waitUntilScript("document.querySelector('#entry-total')?.value === '50.00'"));
    $page->assertScript("document.querySelector('#entry-description').value", 'Settling up');
    $page->click('[data-testid="save-entry"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"all-settled\"]')"));

    $payment = LedgerEntry::query()->where('kind', 'payment')->sole();

    expect($payment->payer_id)->toBe($this->alex->id)
        ->and($payment->total_minor)->toBe(5000)
        ->and($payment->shares()->sole()->party_id)->toBe($this->sam->id)
        ->and($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
});

it('checks that the shares add up as the amounts are typed', function (): void {
    $page = visit('/ledger')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->click('[data-testid="add-expense"]');
    $page->script(waitUntilScript("document.querySelector('#entry-description')"));
    $page->type('#entry-description', 'Gift')->type('#entry-total', '1000');

    $page->click('#entry-split');
    $page->script(waitUntilScript("document.querySelectorAll('[role=\"option\"]').length > 0"));
    $page->click('[role="option"]:has-text("By amount")');
    $page->script(waitUntilScript("document.querySelectorAll('[data-testid=\"shares\"] input').length === 3"));

    // 300 of 1000 is 700 short, and 1000 with Mormor holding 400 adds up.
    $page->type('[data-share="Sam"] input', '300');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"share-check\"]')?.dataset.status === 'short'"));
    $page->assertSee('700.00 left to place');

    $page->type('[data-share="Mormor"] input', '400')->type('[data-share^="Alex"] input', '300');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"share-check\"]')?.dataset.status === 'ok'"));
    $page->click('[data-testid="save-entry"]');
    $page->script(waitUntilScript("document.querySelector('[data-entry=\"Gift\"]')"));

    $entry = LedgerEntry::query()->sole();

    expect($entry->shares()->pluck('amount_minor')->sort()->values()->all())->toBe([30000, 30000, 40000]);
});

it('edits and deletes an entry in the browser', function (): void {
    responsiveLedger();

    $page = visit('/ledger')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->click('[data-entry="Dinner in Paris"] [data-testid="edit-entry"]');
    $page->script(waitUntilScript("document.querySelector('#entry-description')?.value === 'Dinner in Paris'"));
    // The hand-typed rate is shown again, and the equal split recognised.
    $page->assertScript("document.querySelector('#entry-rate').value", '11.5');
    $page->type('#entry-description', 'Dinner in Paris with friends');
    $page->click('[data-testid="save-entry"]');
    $page->script(waitUntilScript("document.querySelector('[data-entry=\"Dinner in Paris with friends\"]')"));

    $edited = LedgerEntry::query()->where('description', 'Dinner in Paris with friends')->sole();

    expect($edited->total_minor)->toBe(2000)
        ->and($edited->rate)->toBe('11.50000000')
        ->and($edited->rate_overridden)->toBeTrue();

    $page->click('[data-entry="Dinner in Paris with friends"] [data-testid="delete-entry"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirm-delete\"]')"));
    $page->click('[data-testid="confirm-delete"]');
    $page->script(waitUntilScript("!document.querySelector('[data-entry=\"Dinner in Paris with friends\"]')"));

    expect(LedgerEntry::query()->where('description', 'like', 'Dinner%')->count())->toBe(0);
});

it('adds, renames and deletes a contact in the browser', function (): void {
    $page = visit('/ledger')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $page->click('[data-testid="open-people"]');
    $page->script(waitUntilScript("document.querySelector('#contact-name')"));
    $page->type('#contact-name', 'Morfar')->click('[data-testid="add-contact"]');
    $page->script(waitUntilScript("document.querySelector('[data-contact=\"Morfar\"]')"));

    $page->click('[data-contact="Morfar"] [data-testid="rename-contact"]');
    $page->script(waitUntilScript("document.querySelector('[data-contact=\"Morfar\"] input')"));
    $page->type('[data-contact="Morfar"] input', 'Farfar')->click('[data-testid="save-contact"]');
    $page->script(waitUntilScript("document.querySelector('[data-contact=\"Farfar\"]')"));

    $page->click('[data-contact="Farfar"] [data-testid="delete-contact"]');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"confirm-delete-contact\"]')"));
    $page->click('[data-testid="confirm-delete-contact"]');
    $page->script(waitUntilScript("!document.querySelector('[data-contact=\"Farfar\"]')"));

    expect(Contact::query()->where('name', 'like', 'F%rfar')->count())->toBe(0)
        ->and(Contact::query()->where('name', 'Mormor')->exists())->toBeTrue();
});

it('stays usable while the currency is being typed in the amounts split', function (): void {
    $page = visit('/ledger')->on()->mobile();
    $page->script(pageRenderedScript());

    $page->click('[data-testid="add-expense"]');
    $page->script(waitUntilScript("document.querySelector('#entry-description')"));
    $page->type('#entry-description', 'Trip')->type('#entry-total', '100');
    $page->click('#entry-split');
    $page->script(waitUntilScript("document.querySelectorAll('[role=\"option\"]').length > 0"));
    $page->click('[role="option"]:has-text("By amount")');
    $page->script(waitUntilScript("document.querySelectorAll('[data-testid=\"shares\"] input').length === 3"));
    $page->type('[data-share="Sam"] input', '40');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"share-check\"]')?.dataset.status === 'short'"));

    // Anything that throws while the dialog renders is logged by Vue to the console; collect it.
    $page->script(<<<'JS'
        window.__problems = [];
        window.addEventListener('error', (event) => window.__problems.push(String(event.message)));
        const logged = console.error.bind(console);
        // The test driver itself logs a bare null once per script it evaluates; that is not the page.
        console.error = (...args) => {
            if (!(args.length === 1 && args[0] === null)) { window.__problems.push(args.map(String).join(' ')); }
            logged(...args);
        };
        JS);

    // An empty and a half-typed code: the live check keeps rendering, and Add names the currency.
    foreach (['', 'E', 'EU'] as $partial) {
        $page->type('#entry-currency', $partial);
        // The line under the shares is redrawn for the half-typed code: the amounts cannot be read without a currency.
        $page->script(waitUntilScript("document.querySelector('[data-testid=\"share-check\"]')?.dataset.status === 'invalid'"));
        $page->click('[data-testid="save-entry"]');
        $page->script(waitUntilScript("document.body.innerText.includes('Enter a three-letter currency code.')"));
        $page->assertScript("document.querySelector('[data-testid=\"entry-form\"]') !== null");
    }

    expect(LedgerEntry::query()->count())->toBe(0);

    // A whole code brings the rate field and the check back, and the entry can be added.
    $page->type('#entry-currency', 'EUR');
    $page->script(waitUntilScript("document.querySelector('#entry-rate')"));
    $page->type('#entry-rate', '11,5');
    $page->type('[data-share^="Alex"] input', '60');
    $page->script(waitUntilScript("document.querySelector('[data-testid=\"share-check\"]')?.dataset.status === 'ok'"));
    $page->click('[data-testid="save-entry"]');
    $page->script(waitUntilScript("document.querySelector('[data-entry=\"Trip\"]')"));

    $entry = LedgerEntry::query()->sole();

    expect($entry->currency)->toBe('EUR')
        ->and($entry->total_minor)->toBe(10000)
        ->and($entry->rate_overridden)->toBeTrue();

    // Nothing threw on the way: no console error, no script error.
    expect($page->script('window.__problems'))->toBe([]);
    $page->assertNoSmoke();
});

it('offers a deactivated member for a payment but not for a new expense', function (): void {
    responsiveLedger();
    $this->alex->forceFill(['deactivated_at' => now()])->save();

    $page = visit('/ledger')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());

    $named = "[...document.querySelectorAll('[data-share]')].map((row) => row.dataset.share).join()";

    $page->click('[data-testid="add-expense"]');
    $page->script(waitUntilScript("document.querySelector('[data-share]')"));
    $page->assertScript($named, 'Sam,Mormor');
    $page->click('#entry-kind');
    $page->script(waitUntilScript("document.querySelector('[role=\"option\"]')"));
    $page->script("[...document.querySelectorAll('[role=\"option\"]')].at(-1).focus()");
    $page->keys('[role="option"]:last-child', 'Enter');
    $page->script(waitUntilScript("document.querySelector('#entry-recipient')"));
    $page->click('#entry-recipient');
    $page->script(waitUntilScript("[...document.querySelectorAll('[role=\"option\"]')].some((option) => option.textContent.includes('Alex'))"));

    // The gift names Alex already, so an edit still does.
    $page = visit('/ledger')->on()->mobile()->assertNoSmoke();
    $page->script(pageRenderedScript());
    $page->click('[data-entry^="A present"] [data-testid="edit-entry"]');
    $page->script(waitUntilScript("document.querySelectorAll('[data-share]').length === 3"));
    $page->assertScript("document.querySelector('#entry-payer').textContent.includes('Alex')", true);
});
